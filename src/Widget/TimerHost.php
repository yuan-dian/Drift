<?php
declare(strict_types=1);

namespace Drift\Widget;

/**
 * `State::after()` 的定时器宿主：每窗 `PumpHost` 实现，经 `Pipeline` 绑定。
 *
 * ★ 走管线槽位而非 State 注入：State 拿不到 AppShell，而管线是"每窗一份、
 *   浮层共用"的现成归属点（同 `focusHost` / `imageSource`）。
 * ★ 不公开：只给 `State::after()` 消费，第三方拿不到也不该实现。
 *
 * @internal
 */
interface TimerHost
{
    /**
     * 排一个延时回调。`$owner` 只进异常诊断（归属到发起者），不参与生命周期。
     *
     * @param \Closure(): void $callback
     * @return int 定时器 id
     */
    public function afterOwned(int $milliseconds, \Closure $callback, ?string $owner = null): int;

    /** 撤销一个延时回调（幂等） */
    public function cancelAfter(int $id): void;
}
