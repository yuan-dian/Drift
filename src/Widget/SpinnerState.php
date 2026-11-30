<?php
declare(strict_types=1);

namespace Drift\Widget;

/**
 * `Spinner` 的动画相位（纯 UI 态）。
 *
 * ★ 相位只自增、取模在绘制时做 ⇒ 渲染盒是 (直径, 相位, 颜色) 的纯函数，
 *   同输入必然同墨。
 * ★ 没有 `build()`：`Spinner` 走叶子路径直接产盒，`build()` 永不被调用。
 *
 * @internal
 */
final class SpinnerState extends State
{
    private int $step = 0;

    /** 前进一步（`tickFrame()` 由帧时钟驱动；测试也可直接调） */
    public function tick(): void
    {
        $this->setState(function (): void {
            $this->step++;
        });
    }

    /**
     * 帧时钟驱动：每帧推进一步，并声明"我还要下一帧"。
     *
     * ★ 卸载后没人再调它（走树遍历）⇒ 帧时钟自动停摆，无需在 `dispose()` 注销。
     */
    #[\Override]
    public function tickFrame(float $timestampMs): bool
    {
        $this->tick();

        return true;
    }

    public function step(): int
    {
        return $this->step;
    }
}
