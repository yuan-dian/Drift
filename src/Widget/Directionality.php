<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Geometry\TextDirection;

/**
 * 书写方向语境值（沿树下行、可嵌套覆盖）。
 *
 * ```php
 * // 整棵子树切 RTL
 * Directionality::scope(TextDirection::Rtl, $page);
 * // 等价于 EnvironmentScope::make(EnvironmentValues::of(Directionality::rtl()), $page)
 * ```
 *
 * 默认 `TextDirection::Ltr`；控件通过 `$context->textDirection()`（或 `Directionality::of()`）读。
 *
 * @api
 */
final readonly class Directionality
{
    public function __construct(public TextDirection $direction)
    {
    }

    public static function ltr(): self
    {
        return new self(TextDirection::Ltr);
    }

    public static function rtl(): self
    {
        return new self(TextDirection::Rtl);
    }

    public static function of(BuildContext $context): TextDirection
    {
        return $context->textDirection();
    }

    /** 子树覆盖方向的薄封装（走 `EnvironmentScope`，按键合并不丢其它语境值） */
    public static function scope(TextDirection $direction, Widget $child): EnvironmentScope
    {
        return EnvironmentScope::make(EnvironmentValues::of(new self($direction)), $child);
    }
}
