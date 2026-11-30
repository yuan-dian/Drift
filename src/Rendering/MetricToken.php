<?php
declare(strict_types=1);

namespace Drift\Rendering;

/**
 * 语义度量角色。
 *
 * ★ 语义角色的字号也在这里（FontSizeTitle / Heading）：`Text->title()` 取这张表，
 *   换肤只改表，调用点不必逐个改字号。
 * ★ 单位是逻辑像素（96 dpi 基准），与明暗无关 ⇒ 只有一张表；
 *   到物理像素的换算由 `Scale` 负责（唯一量化点）。
 *
 * @api
 */
enum MetricToken
{
    case Padding;
    case Gap;
    case Radius;
    case BorderWidth;
    case FontSize;
    case FontSizeSmall;
    case FontSizeTitle;
    case FontSizeHeading;
    case RowHeight;
    case HeaderHeight;

    public function baselineValue(): float
    {
        return match ($this) {
            self::Padding         => 12.0,
            self::Gap             => 8.0,
            self::Radius          => 6.0,
            self::BorderWidth     => 1.0,
            self::FontSize        => 14.0,
            self::FontSizeSmall   => 12.0,
            self::FontSizeTitle   => 18.0,
            self::FontSizeHeading => 15.0,
            // 44 / 40 取自接线前的写死值，保证默认外观不变；变的是"换肤能改它了"。
            self::RowHeight       => 44.0,
            self::HeaderHeight    => 40.0,
        };
    }
}
