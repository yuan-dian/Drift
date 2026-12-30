<?php
declare(strict_types=1);

namespace Drift\Routing;

/**
 * 切页转场的合成效果（淡入淡出之外叠加的变换）。
 *
 * ★ 转场只改"哪几页可见、各自多透明 / 什么变换"（A232 / A304）：页面结构不变、
 *   Stack 常驻、旧页 inert；效果是进度 `alpha` 的纯函数，两页互补仍由中心对称
 *   曲线保证（和恒为 1）。
 * ★ 默认 `fade()`（不叠加变换）；`scale()` 在淡化时从 `$from` 缩放到 1；
 *   `slide()` 按导航方向平移（`Push`/`Forward` 从右、`Pop` 从左，无方向来源退化 fade）。
 *
 * @api
 */
final readonly class PageTransition
{
    private const int FADE = 0;
    private const int SCALE = 1;
    private const int SLIDE = 2;

    private function __construct(
        private int $kind,
        private float $scaleFrom,
        private float $slideFraction,
    ) {
    }

    /** 仅交叉淡化（默认） */
    public static function fade(): self
    {
        return new self(self::FADE, 1.0, 0.0);
    }

    /**
     * 淡化 + 缩放：`$from` 是入场起点 / 出场终点的缩放比（`0 < $from < 1`，默认 0.96）。
     */
    public static function scale(float $from = 0.96): self
    {
        if ($from <= 0.0 || $from >= 1.0) {
            throw new \InvalidArgumentException('PageTransition::scale() 的起点须在 (0, 1) 内');
        }

        return new self(self::SCALE, $from, 0.0);
    }

    /**
     * 淡化 + 平移：方向取 `Router::lastAction()`（Push/Forward 从右进、Pop 从左进；
     * 无方向来源或 Replace/Reset 退化为 fade）。`$fraction` 是位移占窗口宽的比例
     * （`0 < $fraction ≤ 1`，默认 0.25）。
     */
    public static function slide(float $fraction = 0.25): self
    {
        if ($fraction <= 0.0 || $fraction > 1.0) {
            throw new \InvalidArgumentException('PageTransition::slide() 的位移比例须在 (0, 1] 内');
        }

        return new self(self::SLIDE, 1.0, $fraction);
    }

    /** 是否叠加缩放 */
    public function isScale(): bool
    {
        return $this->kind === self::SCALE;
    }

    /** 是否叠加平移 */
    public function isSlide(): bool
    {
        return $this->kind === self::SLIDE;
    }

    /** 缩放起点（非 scale 恒为 1.0） */
    public function scaleFrom(): float
    {
        return $this->scaleFrom;
    }

    /** 平移量占窗口宽的比例（非 slide 恒为 0.0） */
    public function slideFraction(): float
    {
        return $this->slideFraction;
    }

    public function equals(self $other): bool
    {
        return $this->kind === $other->kind
            && $this->scaleFrom === $other->scaleFrom
            && $this->slideFraction === $other->slideFraction;
    }
}
