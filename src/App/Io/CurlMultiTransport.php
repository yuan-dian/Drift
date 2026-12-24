<?php
declare(strict_types=1);

namespace Drift\App\Io;

use Drift\Async\Future;
use Drift\Core\Pipeline;
use Drift\Diagnostics;
use Drift\Errors;

/**
 * 帧内 curl_multi 传输后端 —— UI 主线程零改动，请求在帧里推进。
 *
 * 每条请求经 `Http::prepare()` 配置成 CurlHandle，add 进一个 long-lived multi 句柄；
 * `pump()` 每帧 `exec + select(0)`，完成的用 `Http::finish()` 结算。
 * 语义（校验 / TLS / 头 / 错误分类）全在 Http，本类只做调度 —— 两条路径零分叉。
 *
 * ★ by-ref：`curl_multi_exec($mh, $running)` 的 `$running` 用**局部变量** ——
 *   属性/数组元素的 by-ref 传递 tpc 未验。每次 exec 自行重算 running。
 * ★ 不调 `curl_close()`：PHP 8 起它已是空操作；AOT 下"从对象属性取出的 CurlHandle
 *   传进 curl_close"会在帧内结算时原生崩溃（进程直接失联，界面永久 loading）。
 *   `curl_multi_remove_handle()` + 对象回收就够了。
 * ★ 结算在 UI 帧内：pump() 由 PumpHost 在 settle 之前调，`Future::resolve()` 与
 *   TaskHost 回调同级；回调里 setState 同帧生效。
 * ★ **结算归提交它的那个窗口**：`exec` 是进程一份（multi 句柄共享），但一条请求的
 *   回调属于发起它的帧。别的窗泵到别人窗口的完成项时只入队列并唤醒归属窗 ——
 *   否则用户回调会跑在"别人的 settle 段"里，"同帧生效"当场失真。
 *   归属窗已关闭的请求在**关窗那一刻**摘 handle 丢掉（`Pipeline::onClose()`）：它永远
 *   等不到那个帧，留给"存活窗下一次 pump"在最后一窗关掉后就没人做了。
 * ★ 取消：Future 的 onCancel remove handle + 关 multipart，迟到结果不再结算。
 *
 * @api
 */
final class CurlMultiTransport implements HttpTransport
{
    /** long-lived multi 句柄（惰性建：构造不碰 curl 扩展） */
    private mixed $multi = null;

    /** @var array<int, array{prepared: PreparedRequest, future: Future, owner: ?Pipeline}> id → 在途项 */
    private array $inflight = [];

    /**
     * 已算完、等**归属窗**的帧来结算的项（别的窗泵到了别人窗口的完成）。
     * 进程一份（`AppScope::settles()`）—— 与后台任务完成共用同一套归属。
     */
    private SettleQueue $due;

    private int $next = 1;

    public function __construct(?SettleQueue $due = null)
    {
        $this->due = $due ?? new SettleQueue();
    }

    public function submit(string $method, string $url, array $opts): Future
    {
        $prepared = Http::prepare($method, $url, $opts);

        if ($this->multi === null) {
            $this->multi = \curl_multi_init();
        }

        $id = $this->next;
        $this->next = $this->next + 1;

        $future = Future::pending(function () use ($id): void {
            $this->drop($id);
        });

        // add 失败不能登记：否则 Future 永不结算、inFlight 恒 > 0 ⇒ 帧时钟永久空转。
        $added = \curl_multi_add_handle($this->multi, $prepared->handle);
        if ($added !== CURLM_OK) {
            $prepared->close();
            $future->reject(new \RuntimeException('curl_multi_add_handle 失败（code ' . $added . '）：' . $url));

            return $future;
        }

        $owner = Pipeline::active();
        $this->inflight[$id] = ['prepared' => $prepared, 'future' => $future, 'owner' => $owner];

        // 归属窗关闭时就地摘 handle；已关闭时**当场**跑 —— 这条请求没人会结算。
        $owner?->onClose($this, [$this, 'releaseOwner']);

        if ($owner === null) {
            // 没有归属窗就没有可唤醒的帧：不造默认管线（同 `IoPoller::watch()` 的判据）。
            Diagnostics::degraded(
                'http/submit-without-owner',
                '在窗口作用域外提交了帧内 HTTP 请求：不会自动唤醒帧（空闲时请求永不推进）。'
                . '请在事件回调 / attach 内提交，或先让窗口跑一帧。',
            );

            return $future;
        }

        // 注册即要帧：只有 submit 那一帧没人再举手 ⇒ 帧时钟睡死，结果永远不结算。
        // 唤醒**提交它的窗**（与 IoPoller 同一条归属规则）。
        $owner->scheduleNextFrame();

        return $future;
    }

    public function pump(): void
    {
        $current = Pipeline::active();
        $this->due->drain($current);

        if ($this->multi === null || $this->inflight === []) {
            return;
        }

        $running = 0;
        do {
            $status = \curl_multi_exec($this->multi, $running);
        } while ($status === CURLM_CALL_MULTI_PERFORM);

        \curl_multi_select($this->multi, 0);

        while (($info = \curl_multi_info_read($this->multi)) !== false) {
            if (!\is_array($info) || $info['msg'] !== CURLMSG_DONE) {
                continue;
            }
            // 逐条隔离：一个完成项的用户回调抛异常不打断同批其余完成项的结算
            //   （`RECOVERABLE`：debug 中止、release 留痕继续）。
            try {
                $this->settleOne($info['handle'], (int) $info['result'], $current);
            } catch (\Throwable $e) {
                Errors::report(\sprintf(
                    '帧循环：异步 HTTP 结算回调未捕获异常 —— %s',
                    Errors::describe($e),
                ), Errors::RECOVERABLE);
            }
        }
    }

    public function inFlight(): int
    {
        // 等归属窗结算的那些也算在途：少算的话，归属窗的帧时钟会在结算前睡死。
        return \count($this->inflight) + $this->due->count();
    }

    /**
     * @param mixed $handle 完成的 CurlHandle（用身份比较反查 id，handle 数 < 10）
     * @param int $result curl_multi_info_read 给的传输结果码（0 = 成功）
     * @param null|Pipeline $current 本轮泵所在的窗口（`null` = 帧外，少见）
     */
    private function settleOne(mixed $handle, int $result, ?Pipeline $current): void
    {
        $id = 0;
        foreach ($this->inflight as $key => $item) {
            if ($item['prepared']->handle === $handle) {
                $id = $key;
                break;
            }
        }
        if ($id === 0) {
            return; // 已被 cancel() 摘掉的迟到完成
        }

        $item = $this->inflight[$id];
        $prepared = $item['prepared'];

        // 先读完 curl 能回答的，再摘 handle（摘掉后 getinfo 是未定义行为）。
        // 自己收 body 的路径（maxBytes / sink）：体在收集器里；否则走 RETURNTRANSFER。
        $raw = $prepared->body !== null ? $prepared->body->body() : \curl_multi_getcontent($handle);
        $errno = $result !== 0 ? $result : (int) \curl_errno($handle);
        $error = (string) \curl_error($handle);
        $status = (int) \curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $effective = (string) \curl_getinfo($handle, CURLINFO_EFFECTIVE_URL);
        $timing = Http::readTiming($handle);

        // 读完再摘：此刻 resolve 还没跑，回调里若再 submit()，inflight 是干净的。
        $this->drop($id);

        // 纯计算（不含 UI）：先算完，再看这一帧该不该结算。
        $value = null;
        $failure = null;
        try {
            $value = Http::finish($prepared, $raw, $errno, $error, $status, $effective, $timing);
        } catch (\Throwable $e) {
            $failure = $e;
        }

        $owner = $item['owner'];
        if ($owner === null || $owner === $current) {
            $this->apply($item['future'], $value, $failure);

            return;
        }

        $this->due->push($owner, function () use ($item, $value, $failure): void {
            $this->apply($item['future'], $value, $failure);
        }, $id);
        $owner->scheduleNextFrame();
    }

    /**
     * 归属窗已关闭 ⇒ 摘掉它在途的请求（见 `Pipeline::onClose()`）。
     *
     * 不 `reject`：窗口已关时那条 Future 通常没人再接失败，reject 会撞"未接的失败
     * 即 Fatal"；Win32 的做法也是丢弃给死窗口的消息，不是往窗口里塞一条错误。
     * 多条也只报一次（`Diagnostics` 按 key 去重）。
     *
     * @internal 由 `Pipeline::onClose()` 回调，不直接调
     */
    public function releaseOwner(Pipeline $owner): void
    {
        foreach ($this->inflight as $id => $item) {
            if ($item['owner'] !== $owner) {
                continue;
            }

            // 与队列那条同族，但语义不同：这条**还没算完**，是整个请求被放弃。
            Diagnostics::degraded(
                'http/abandoned-inflight',
                '归属窗口已关闭，一条在途请求被摘掉：不回传结果、也不 reject。'
            );
            $this->drop($id);
        }
    }

    /** 结算一条（成功 / 失败） */
    private function apply(Future $future, mixed $value, ?\Throwable $error): void
    {
        if ($error !== null) {
            $future->reject($error);

            return;
        }
        $future->resolve($value);
    }

    /** 从 multi 与在途表摘掉一条，并关 multipart 文件句柄；取消钩子也走这里 */
    private function drop(int $id): void
    {
        if (isset($this->inflight[$id])) {
            $prepared = $this->inflight[$id]['prepared'];
            \curl_multi_remove_handle($this->multi, $prepared->handle);
            $prepared->close();
            unset($this->inflight[$id]);
        }

        // 已算完、等归属窗的那条也要摘：`resolve()` 对 cancelled 是空操作，但留着
        //   会让 `inFlight()` 一直 > 0 ⇒ 帧时钟空转。
        $this->due->forget($id);
    }
}
