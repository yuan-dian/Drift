<?php
declare(strict_types=1);

namespace Drift\Input;

/**
 * 手势识别器：无状态判定函数 + arena 成员资格，不是每控件一份定时器。
 *
 * `claims()` 只看位移与按住时长；胜负、让位与到期裁决归 `GestureArena`。
 *
 * @internal 实现细节；消费方是 `GestureArena` / `InputRouter`。
 */
final class GestureRecognizer
{
    private function __construct(
        private \Closure $claims,
        private \Closure $onWin,
        private ?float $holdMs = null,
    ) {
    }

    /** 点击：`up` 时若无人 claim ⇒ arena 默认让它胜 */
    public static function tap(\Closure $onWin): self
    {
        return new self(
            static fn (float $x, float $y, float $dx, float $dy, float $elapsedMs): bool => false,
            $onWin,
        );
    }

    /** 拖动：位移平方超过阈值平方 ⇒ 主动 claim（逻辑像素，平方比较免开方） */
    public static function drag(float $thresholdPx, \Closure $onWin): self
    {
        $sq = $thresholdPx * $thresholdPx;

        return new self(
            static fn (float $x, float $y, float $dx, float $dy, float $elapsedMs): bool
                => $dx * $dx + $dy * $dy > $sq,
            $onWin,
        );
    }

    /** 长按：按住 `$holdMs` 且位移仍在拖动阈值内 ⇒ 主动 claim */
    public static function longPress(float $holdMs, \Closure $onWin): self
    {
        $sq = GestureArena::DRAG_THRESHOLD_PX * GestureArena::DRAG_THRESHOLD_PX;

        return new self(
            static fn (float $x, float $y, float $dx, float $dy, float $elapsedMs): bool
                => $elapsedMs >= $holdMs && $dx * $dx + $dy * $dy <= $sq,
            $onWin,
            $holdMs,
        );
    }

    /** @internal arena 调：当前位移 / 时长下是否主动抢占 */
    public function claims(float $x, float $y, float $dx, float $dy, float $elapsedMs): bool
    {
        return ($this->claims)($x, $y, $dx, $dy, $elapsedMs);
    }

    /** 最早到点时刻（相对 down）；`null` = 不依赖时间裁决 */
    public function holdMs(): ?float
    {
        return $this->holdMs;
    }

    /** @internal arena 调：胜出（带回触发时坐标） */
    public function win(float $x, float $y): void
    {
        ($this->onWin)($x, $y);
    }
}
