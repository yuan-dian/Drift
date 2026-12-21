<?php
declare(strict_types=1);

namespace Drift\Platform;

/**
 * 原生模态对话框的阻塞时间账本：调用包一层计时，`consumeModalBlockedMs()` 读后即清。
 *
 * ★ 记在对话框上而不是 `Platform`：谁跑的模态谁记账，平台侧只做汇总。
 * ★ 读后即清是契约的一部分：不清零会把同一段模态时间反复从帧间隔剔除。
 *
 * @internal 平台实现；应用只认 `Dialog` 与 `Platform::consumeModalBlockedMs()`。
 */
trait ModalTiming
{
    private float $blockedMs = 0.0;

    /** @internal 只归所属平台的 `consumeModalBlockedMs()` 汇总 */
    public function consumeModalBlockedMs(): float
    {
        $blocked = $this->blockedMs;
        $this->blockedMs = 0.0;

        return $blocked;
    }

    /** 把一次原生模态调用包进计时（`hrtime` 纳秒差） */
    private function modal(callable $call): mixed
    {
        $startedNs = \hrtime(true);
        try {
            return $call();
        } finally {
            $this->blockedMs += (float) (\hrtime(true) - $startedNs) / 1e6;
        }
    }
}
