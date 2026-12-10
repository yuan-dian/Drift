<?php
declare(strict_types=1);

namespace Drift\App\Io;

use Drift\Core\Pipeline;
use Drift\Diagnostics;

/**
 * 已算完、但还没到**归属窗**的结算队列。
 *
 * 为什么需要它：`curl_multi` 的句柄与后台任务的结果队列都是**进程一份**，哪个窗口的
 * 帧先泵到就算谁的 —— 而一条请求的回调（`then()` 里的 `setState`）属于**发起它的那一帧**。
 * 没有这个队列，窗口 A 的请求会在窗口 B 的 settle 段里落地："回调里 setState 同帧生效"
 * 当场失真。这是 Win32 的老办法：完成事件 PostMessage 给"发起它的那个窗口"，而不是就地派发。
 *
 * ★ 一个进程**一份**（`AppScope::settles()`）：它编码的是"帧归属"这条进程级规则，
 *   而消费者有两个 —— 帧内 curl（`CurlMultiTransport`）与后台任务（`PumpHost`）。
 *   各持一份就是两条路各一套归属，其中一条迟早会漏。
 * ★ 归属用 `===` 比（窗口数是个位数），不引入 id：`Pipeline` 没有稳定 id，
 *   而对象身份就是最准的那把钥匙。
 * ★ 归属窗**一关就清**（`push()` 把 `releaseOwner()` 挂到 `Pipeline::onClose()`）：
 *   不靠"存活窗下一帧顺带扫" —— 最后一窗关掉后没有下一帧，条目连同它钉住的整棵树
 *   留到进程退出。死窗的项**丢弃而不 reject**：那是给死窗口 PostMessage，消息该被丢；
 *   reject 不行 —— 没人接的失败会走 Fatal 序列，而窗口已关时应用通常不会再挂 `catch`。
 *
 * @internal 只被 `CurlMultiTransport` 与 `PumpHost` 用
 */
final class SettleQueue
{
    /** @var list<array{id: ?int, owner: Pipeline, run: \Closure}> */
    private array $items = [];

    /**
     * 排一条结算；`$run` 只会在**归属窗**的帧里被调一次。
     *
     * @param null|int $id 可按条目摘的键（传输层用：取消时 `forget()` 摘掉）。
     *        `null` = 不可按条目摘 —— 后台任务的完成事件没有"撤回"语义，
     *        取消后的 `resolve()` 本来就空转。
     */
    public function push(Pipeline $owner, \Closure $run, ?int $id = null): void
    {
        $this->items[] = ['id' => $id, 'owner' => $owner, 'run' => $run];

        // 归属窗关闭时就地清掉本窗的全部条目（`onClose()` 已关闭时**当场**跑：
        //   那时刚排进来的这条随即被丢，不会等一个再也不存在的帧）。
        $owner->onClose($this, [$this, 'releaseOwner']);
    }

    /**
     * 跑掉归属**本窗**的项；别的窗的留着。
     *
     * `$current === null` ⇒ 什么也不跑：帧外没有 settle 段，"现在结算"就是回到
     * 那个失真状态。
     */
    public function drain(?Pipeline $current): void
    {
        if ($current === null || $this->items === []) {
            return;
        }

        // 先摘再跑：回调里可能再 submit()（同窗直接结算，不经过队），
        //   遍历中改数组会漏掉项。
        $pending = $this->items;
        $this->items = [];
        $keep = [];
        $done = 0;
        try {
            while ($done < \count($pending)) {
                $item = $pending[$done];
                // 先计已处理：抛出的那条不重跑（重跑只会下一帧再抛一次）。
                $done = $done + 1;
                // 死窗的项直接丢（见类注释）：正常情况下 `close()` 已经清过，这条兜的是
                //   "本轮开跑后归属窗才关" —— 那时条目已摘到 `$pending`，`releaseOwner()`
                //   看不见它们，只有这里会再见到。
                if ($item['owner']->isClosed()) {
                    self::reportAbandoned();

                    continue;
                }
                if ($item['owner'] === $current) {
                    ($item['run'])();

                    continue;
                }
                $keep[] = $item;
            }
        } finally {
            // ★ `finally`：跑的过程中若抛（链上的框架 bug），**没跑到的项不能跟着丢** ——
            //   队列的全部价值就是"不丢"。顺序：留下的在前，没跑到的其次，回调里新排的在最后。
            $this->items = \array_merge($keep, \array_slice($pending, $done), $this->items);
        }
    }

    /**
     * 丢掉归 `$owner` 的全部条目 —— 它已关闭，永远等不到那一帧。
     *
     * 关闭钩子与"登记晚于关闭"的当场调用共用这一条：**丢弃 + 留痕只写一份**。
     * 多条也只报一次（`Diagnostics` 按 key 去重）。
     *
     * @internal 由 `Pipeline::onClose()` 回调，不直接调
     */
    public function releaseOwner(Pipeline $owner): void
    {
        $keep = [];
        foreach ($this->items as $item) {
            if ($item['owner'] !== $owner) {
                $keep[] = $item;
            }
        }

        if (\count($keep) === \count($this->items)) {
            return;
        }

        $this->items = $keep;
        self::reportAbandoned();
    }

    /**
     * 归属窗已关闭 ⇒ 一条完成事件被丢弃。
     *
     * 两条路各调一次：队列出队（本类）与后台任务入队前（`PumpHost::complete()`）。
     * 文案只写这一份 —— 抄两处就会漂成两条看起来不同的规则。
     */
    public static function reportAbandoned(): void
    {
        Diagnostics::degraded(
            'settle/abandoned-owner',
            '归属窗口已关闭，一条完成事件被丢弃：对应 Future 不会结算。'
            . '跨窗口要复用就复用结果（State/Store），不要复用 Future。'
        );
    }

    /** 丢掉某一条（取消 / 已摘 handle 的迟到完成）；`null` 键的项不受影响 */
    public function forget(int $id): void
    {
        $keep = [];
        foreach ($this->items as $item) {
            if ($item['id'] !== $id) {
                $keep[] = $item;
            }
        }
        $this->items = $keep;
    }

    /** 在途计数的一部分：队列里还有没结算的 ⇒ 帧时钟不能睡 */
    public function count(): int
    {
        return \count($this->items);
    }
}
