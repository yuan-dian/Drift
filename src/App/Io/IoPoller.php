<?php
declare(strict_types=1);

namespace Drift\App\Io;

use Drift\Core\Pipeline;
use Drift\Diagnostics;
use Drift\Errors;

/**
 * 非阻塞 I/O 的每帧轮询器 —— 把"等待"从线程里拿出来。
 *
 * ★ 形态由实测结论定：Swoole 协程阻塞（单帧 57ms、hook 全局替换）、PHP `Fiber`
 *   不让出阻塞 IO ⇒ IO 先非阻塞 + 每帧 `select(0)`，零线程、零扩展。
 * ★ 分工：`TaskHost` 管"在别处跑"、本类管"就绪没"、`AsyncScope` 管"下一步"。
 * ★ `poll()` 在 UI 线程帧内（`settle()` 之前）跑 ⇒ 回调里可做任何 UI 事。
 * ★ **归属**：watcher 记注册时那一帧的窗口（`Pipeline::active()`），`poll()` 只派发本窗的
 *   监听。轮询器是进程一份（`AppScope::io()`），而帧是一窗一份 —— 不按归属切片，
 *   同一个可读事件会被每个窗口各派发一次，且回调落在**别人的帧**里。
 *   注册在首帧之前（`active()` 为 null）的监听由**第一个轮询它的窗**认领；
 *   归属窗关闭时就地摘掉（`Pipeline::onClose()`）—— 它永远等不到那个帧，而"存活窗
 *   下一次 poll"在最后一窗关掉后不会发生。
 * ★ 只问"IO 就绪没"，不管粘包（那是协议层的事）。
 *
 * @api
 */
final class IoPoller
{
    /**
     * 已注册的流。
     *
     * @var array<int, array{stream: mixed, forRead: bool, callback: \Closure, owner: ?Pipeline}>
     */
    private array $watchers = [];

    /** token 自增（`0` 保留给"无效"） */
    private int $next = 1;

    /**
     * 监听一个流。
     *
     * ★ 调用方**必须**先把流设成非阻塞（`stream_set_blocking($s, false)`）——
     *   否则 `fread` 在回调里仍会卡住整个线程（`poll()` 只保证"问一下就走"，
     *   保证不了你自己读的时候不阻塞）。
     *
     * @param mixed $stream `stream` 资源（`stream_socket_client` / `stream_socket_pair` / 管道）
     * @param bool $forRead true = 等可读，false = 等可写
     * @param callable(mixed): void $callback 就绪回调（收那个流；在 UI 线程的帧内执行）
     *
     * @return int token（交给 `unwatch()`）
     *
     * @api
     */
    public function watch(mixed $stream, bool $forRead, callable $callback): int
    {
        $token = $this->next;
        $this->next = $this->next + 1;

        // 归属 = 注册时正在执行的窗口作用域（没有活跃应用 ⇒ null，任何窗的帧都可以派发它）。
        $owner = Pipeline::active();

        $this->watchers[$token] = [
            'stream' => $stream,
            'forRead' => $forRead,
            'callback' => \Closure::fromCallable($callback),
            'owner' => $owner,
        ];

        // 归属窗关闭时就地摘掉；已关闭时**当场**跑 —— 这条监听不会有人问。
        $owner?->onClose($this, [$this, 'releaseOwner']);

        if ($owner === null) {
            // 没有归属窗就没有可唤醒的帧：不造一条没人驱动的默认管线（那样只是假装成功）。
            // 首帧之前 / 窗口作用域外的监听仍会被第一个轮询它的窗认领，但应用此刻若空闲
            // （没有任何帧请求），它不会自己醒 —— 留一条诊断，别静默死等。
            Diagnostics::degraded(
                'io/watch-without-owner',
                '在窗口作用域外注册了 IO 监听：不会自动唤醒帧（空闲时回调永不触发）。'
                . '请在事件回调 / attach 内注册，或先让窗口跑一帧。',
            );

            return $token;
        }

        // 注册即要帧：`poll()` 只在帧里跑，注册后若应用空闲就没人要帧 ⇒
        // 这个流永远不会被问（死锁）。按帧节奏举手，不立刻；只唤醒**归属窗**。
        $owner->scheduleNextFrame();

        return $token;
    }

    /**
     * 摘掉归 `$owner` 的全部监听 —— 它已关闭，永远不会再被轮询。
     *
     * @internal 由 `Pipeline::onClose()` 回调，不直接调
     */
    public function releaseOwner(Pipeline $owner): void
    {
        foreach ($this->watchers as $token => $watcher) {
            if ($watcher['owner'] === $owner) {
                unset($this->watchers[$token]);
            }
        }
    }

    /**
     * 取消监听。
     *
     * ★ 幂等：token 不存在（重复取消 / 流已关）⇒ 什么也不做。回调里取消自己也是安全的
     *   （`poll()` 遍历的是快照）。
     *
     * @api
     */
    public function unwatch(int $token): void
    {
        unset($this->watchers[$token]);
    }

    /** 当前监听数（测试与 devtools 用） */
    public function watchCount(): int
    {
        return count($this->watchers);
    }

    /**
     * 问一轮"谁就绪了"（**不阻塞**）。
     *
     * ★ `stream_select(..., 0)`：超时 0 ⇒ 立即返回，这是与 Swoole 阻塞派发的根本差别。
     * ★ 只看本窗的 watcher（见类注释的"归属"）：别的窗的流留给它自己的帧问。
     * ★ **逐条隔离**：一个 watcher 的回调抛异常不饿死同批后面的 watcher ——
     *   否则一个每帧都炸的坏监听排在前面，后面所有监听永远收不到（`RECOVERABLE`：
     *   debug 中止、release 留痕继续）。
     */
    public function poll(): void
    {
        $owner = Pipeline::active();
        $mine = [];
        foreach ($this->watchers as $token => $watcher) {
            // 注册在首帧之前 ⇒ `active()` 还是 null。**第一次被轮询时认领**：
            //   不认领它就永远是"任何窗都派发"，正是本类要消灭的重复派发。
            if ($watcher['owner'] === null && $owner !== null) {
                $this->watchers[$token]['owner'] = $owner;
                $watcher['owner'] = $owner;
                // ★ 认领即补登记关窗清理：与有主 `watch()`（见上）同一条 onClose。
                //   漏了它，纯靠认领的窗关闭时 `releaseOwner()` 不会触发，这条 watcher
                //   滞留在进程级表里、owner 指向死管线 ⇒ `watchCount()` 恒 > 0 ⇒
                //   `hasPolledAsync()` 恒真 ⇒ 帧时钟永不休息（且该条永不被派发）。
                //   `onClose()` 按 $source 去重，重复认领/已有主 watcher 时登记仍只一次。
                $owner->onClose($this, [$this, 'releaseOwner']);
            }
            if ($watcher['owner'] === null || $watcher['owner'] === $owner) {
                $mine[] = $watcher;
            }
        }
        if ($mine === []) {
            return; // 本窗没有监听：`stream_select` 空集合在 PHP 8 是 ValueError
        }

        $read = [];
        $write = [];
        foreach ($mine as $watcher) {
            if ($watcher['forRead']) {
                $read[] = $watcher['stream'];
            } else {
                $write[] = $watcher['stream'];
            }
        }

        $except = [];

        // `@`：对端关流时 stream_select 会 warning；返回 false 跳过这帧，
        // 真正的错误由回调里的 `fread` / `feof` 决定。
        // 返回后 `$read` / `$write` 已被就地收窄成"就绪的那些"。
        $ready = @stream_select($read, $write, $except, 0);
        if ($ready === false || $ready === 0) {
            return;
        }

        // 按 watcher 派发（不是按流）：同一个流可以既等读又等写，也可能是两个 token。
        // 原来的"按流反查 + break"只会给第一个 watcher，另一个永远收不到。
        foreach ($mine as $watcher) {
            $readySet = $watcher['forRead'] ? $read : $write;
            foreach ($readySet as $stream) {
                // 用 `===` 比较（resource 是身份）：`(int) $stream` 在 PHP 8 有 deprecated，
                // 且 tpc 没验过 resource 转 int。
                if ($watcher['stream'] === $stream) {
                    try {
                        ($watcher['callback'])($stream);
                    } catch (\Throwable $e) {
                        Errors::report(\sprintf(
                            '帧循环：IO 就绪回调未捕获异常 —— %s',
                            Errors::describe($e),
                        ), Errors::RECOVERABLE);
                    }

                    break; // 一个 watcher 一轮只回调一次
                }
            }
        }
    }
}
