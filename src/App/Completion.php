<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\Async\Future;
use Drift\Core\Pipeline;

/**
 * 一个后台任务的完成事件 —— 队列里流动的就是它。
 *
 * ★ 不用闭包：后端与 UI 之间要传值、异常、哪个 Future 该结算三件事；塞进数组
 *   就是"用位置记语义"，加第四个字段那天必错。类还能被 `@internal` 收进框架。
 *
 * ★ 值/异常二选一（`error === null` ⇔ 成功），不引入第三态。
 *
 * ★ 这里只留信封（谁、成没成、值是什么）：回调统一走 `Future` 的 `then()` /
 *   `catch()`，两套通道会让"谁先跑"变成读实现才能回答的问题。
 *
 * @internal 后端实现（`SyncTaskHost` / `ProcessTaskHost`）与 `PumpHost` 之间的事件
 *   载体；应用侧不该 new 它。
 */
final class Completion
{
    /**
     * @param mixed $value 成功时的返回值（`Job::run()` 的产物）
     * @param ?\Throwable $error 失败时的异常（`Job::run()` 抛出来的那个）
     * @param Future $future 要结算的 Future（`submit()` 返回的那个）
     * @param null|Pipeline $owner **发起它的窗口**（A185）：结果队列是进程一份、帧是
     *        一窗一份 ⇒ 不记归属，窗口 A 的 `then()` / `setState` 会跑在窗口 B 的
     *        settle 段里。`null` = 提交时没有活跃帧（脚本 / 单测），任何窗都可结算。
     */
    public function __construct(
        public readonly mixed $value,
        public readonly ?\Throwable $error,
        public readonly Future $future,
        public readonly ?Pipeline $owner = null,
    ) {
    }
}
