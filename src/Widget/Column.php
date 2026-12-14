<?php
declare(strict_types=1);

namespace Drift\Widget;

/**
 * 竖向弹性容器（§13.1）。
 *
 * ```php
 * Column::make(children: [$title, $body], spacing: 12.0)->paddingAll(16.0);
 * Column::make([$title, $body], 12.0);           // 位置写法，等价
 * Column::make()->children([$a])->spacing(8.0);  // 链式写法，条件追加时用它
 * ```
 *
 * ★ 构造只收**骨架**（子 + 主轴间距）。`children` 放第一位是为了让缩进恢复成层级 ——
 *   它原来压在链尾，读的人得扫完所有修饰才知道里面有几个孩子。
 *
 * @api
 */
final class Column extends Flex
{
    /** @param list<Widget> $children */
    public static function make(array $children = [], float $spacing = 0.0): self
    {
        return (new self())->configure($children, $spacing);
    }

    protected function isVertical(): bool
    {
        return true;
    }
}
