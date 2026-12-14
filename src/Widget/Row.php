<?php
declare(strict_types=1);

namespace Drift\Widget;

/**
 * 横向弹性容器（§13.1）。
 *
 * ```php
 * Row::make(children: [$icon, $label], spacing: 8.0);
 * Row::make([$icon, $label], 8.0);           // 位置写法，等价
 * Row::make()->children([$a])->spacing(8.0); // 链式写法，条件追加时用它
 * ```
 *
 * @api
 */
final class Row extends Flex
{
    /** @param list<Widget> $children */
    public static function make(array $children = [], float $spacing = 0.0): self
    {
        return (new self())->configure($children, $spacing);
    }

    protected function isVertical(): bool
    {
        return false;
    }
}
