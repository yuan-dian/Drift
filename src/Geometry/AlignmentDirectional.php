<?php
declare(strict_types=1);

namespace Drift\Geometry;

/**
 * 方向化对齐锚点：水平分量是 `start`（-1..1，相对书写方向起点），垂直分量同 `Alignment`。
 *
 * ★ 解析规则：LTR 时 `x = start`；RTL 时 `x = -start`（起点在右）。
 *
 * @api
 */
final readonly class AlignmentDirectional
{
    public const float EPSILON = 1.0E-9;

    public function __construct(public float $start = 0.0, public float $y = 0.0)
    {
    }

    public static function topStart(): self
    {
        return new self(-1.0, -1.0);
    }

    public static function topCenter(): self
    {
        return new self(0.0, -1.0);
    }

    public static function topEnd(): self
    {
        return new self(1.0, -1.0);
    }

    public static function centerStart(): self
    {
        return new self(-1.0, 0.0);
    }

    public static function center(): self
    {
        return new self(0.0, 0.0);
    }

    public static function centerEnd(): self
    {
        return new self(1.0, 0.0);
    }

    public static function bottomStart(): self
    {
        return new self(-1.0, 1.0);
    }

    public static function bottomCenter(): self
    {
        return new self(0.0, 1.0);
    }

    public static function bottomEnd(): self
    {
        return new self(1.0, 1.0);
    }

    public function resolve(TextDirection $direction): Alignment
    {
        return new Alignment(
            $direction === TextDirection::Rtl ? -$this->start : $this->start,
            $this->y,
        );
    }

    public function equals(self $other): bool
    {
        return \abs($this->start - $other->start) < self::EPSILON
            && \abs($this->y - $other->y) < self::EPSILON;
    }
}
