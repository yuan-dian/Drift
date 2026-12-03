<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\Async\Future;

/**
 * 后台执行端口 —— 把"别占 UI 线程"收进一个可替换的端口。
 *
 * 两条不变量：后端不直接交付结算（一律把 `Completion` 入队，由 `drain()` 取）；
 * `drain()` 只在 UI 线程帧内调用（`Application::frame()` 第一段）。
 *
 * @api
 */
interface TaskHost
{
    /**
     * 提交一个后台任务，拿到它的 `Future`。
     *
     * `then()` / `catch()` 一定在 UI 线程帧内、且不在 submit() 调用栈上 ⇒ 回调里可安全改 Store。
     * `Job::run()` 可能在 submit() 调用栈上跑完（同步后端）⇒ 提交耗时取决于后端。
     * ★ 结算前必须挂 `catch()`：否则走 Errors::report() 的 Fatal 序列（界面永远转圈）；
     *   提交与挂回调在同一同步块里，天然满足。
     */
    public function submit(Job $job): Future;

    /**
     * `cancel()` 在这个后端能停到多深 —— 能力声明，不是实现细节。
     *
     * 三个后端差异极大（进程池能撤排队 / 线程池只能不交付 / 同步后端没活在跑），
     * 应用据此决定要不要给用户看取消按钮。新增后端必须回答（编译期强制），否则
     * "取消"的边界只能靠读实现才知道。
     *
     * @see CancelSupport
     */
    public function cancelSupport(): CancelSupport;

    /**
     * 还有多少条任务没回贴（在途 + 排队）。
     * 返回 0 ⇒ 平台可无限期阻塞（不空转）；>0 ⇒ 帧时钟按帧节奏跳。
     * 这就是"自适应"的全部机制：有活才跳，没活就睡。
     */
    public function pending(): int;

    /**
     * 后端是否必须靠每帧轮询才能拿到结果。
     * ★ 这是"能不能真的睡着"的唯一开关：needsPolling()===false ⇒ 有活在途也无限期阻塞，
     *   等后端自己叫醒；说 false 却叫不醒 = 挂死。所以"我能不能叫醒你"是后端的能力声明。
     */
    public function needsPolling(): bool;

    /**
     * 把已完成的结果逐个交给 `$onEach`（仅 UI 线程，每帧调一次）。
     * swap 语义：取走调用瞬间的快照，drain() 期间新入队的留队列、下一帧处理
     *   ⇒ 回调里再 submit() 不会让本帧无限循环。
     * `$budgetMs` = 这一帧最多花多少毫秒在交付回调上，超了收手、剩余留后端下帧继续。
     *
     * @param callable(Completion): void $onEach 处理单个完成事件（UI 线程执行）
     * @param int|null $budgetMs 本帧交付回调的时间上限（毫秒）；
     *                           `null` = 不限，一次取空（框架路径永远传正数）
     */
    public function drain(callable $onEach, ?int $budgetMs = null): void;

    /**
     * 释放后端资源（进程池 / 线程池 / 唤醒窗）。**幂等**，收尾后不应再提交任务。
     *
     * 调用点只有一处：`AppScope::dispose()` ← `WindowSet::run()` 的 finally —— 那里是
     * "所有窗口关完"的唯一明确时刻。`dispose()` 之后 `AppScope::taskHost()` 返回 null，
     * 正常路径不会再走到 `submit()`。
     * ★ 语义是**立即停**：不等在途任务跑完。要"跑完再退"的业务，自己在 `WindowSet`
     *   的 `release` 闭包里 await 关键 `Future`，再让框架收尾（N8）。
     * ★ 不调也能跑完，但那是隐式的第三种语义：worker 跑长任务时不读 stdin，
     *   UI 退出后它跑完才退 ⇒ 关窗后 CPU 还在烧、任务管理器留孤儿进程。
     *
     * @api
     */
    public function shutdown(): void;
}
