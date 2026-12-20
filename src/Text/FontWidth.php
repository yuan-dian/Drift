<?php
declare(strict_types=1);

namespace Drift\Text;

/**
 * 字宽（OpenType OS/2 `usWidthClass` 1–9，与 CSS `font-stretch` 同域）。
 *
 * @api
 */
enum FontWidth: int
{
    case UltraCondensed = 1;
    case ExtraCondensed = 2;
    case Condensed = 3;
    case SemiCondensed = 4;
    case Normal = 5;
    case SemiExpanded = 6;
    case Expanded = 7;
    case ExtraExpanded = 8;
    case UltraExpanded = 9;

    /** 与目标字宽的"距离"，回退链按它挑最接近的可用 face */
    public function distanceTo(self $other): int
    {
        return \abs($this->value - $other->value);
    }

    /** CSS `wdth` 轴百分比（Normal = 100） */
    public function percent(): float
    {
        return match ($this) {
            self::UltraCondensed => 50.0,
            self::ExtraCondensed => 62.5,
            self::Condensed => 75.0,
            self::SemiCondensed => 87.5,
            self::Normal => 100.0,
            self::SemiExpanded => 112.5,
            self::Expanded => 125.0,
            self::ExtraExpanded => 150.0,
            self::UltraExpanded => 200.0,
        };
    }
}
