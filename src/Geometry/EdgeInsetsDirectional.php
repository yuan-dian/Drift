<?php
declare(strict_types=1);

namespace Drift\Geometry;

/**
 * 方向化四边距：`start` / `end` 按书写方向解析成物理左右。
 *
 * ★ 不与 `EdgeInsets` 合并成四字段：两套互斥真相源会在布局期判错镜像。
 *   方向化声明只在 `Element::syncBox()` / 控件建盒时解析一次（{@see self::resolve()}）。
 *
 * @api
 */
final readonly class EdgeInsetsDirectional
{
    public function __construct(
        public float $start = 0.0,
        public float $top = 0.0,
        public float $end = 0.0,
        public float $bottom = 0.0,
    ) {
    }

    public static function zero(): self
    {
        return new self();
    }

    public static function all(float $value): self
    {
        return new self($value, $value, $value, $value);
    }

    public static function symmetric(float $horizontal = 0.0, float $vertical = 0.0): self
    {
        return new self($horizontal, $vertical, $horizontal, $vertical);
    }

    public static function only(
        float $start = 0.0,
        float $top = 0.0,
        float $end = 0.0,
        float $bottom = 0.0,
    ): self {
        return new self($start, $top, $end, $bottom);
    }

    /** LTR：start = 左、end = 右；RTL：start = 右、end = 左 */
    public function resolve(TextDirection $direction): EdgeInsets
    {
        if ($direction === TextDirection::Rtl) {
            return new EdgeInsets($this->end, $this->top, $this->start, $this->bottom);
        }

        return new EdgeInsets($this->start, $this->top, $this->end, $this->bottom);
    }

    public function equals(self $other): bool
    {
        return $this->start === $other->start
            && $this->top === $other->top
            && $this->end === $other->end
            && $this->bottom === $other->bottom;
    }
}
