<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Table;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Text\TextAlign;
use Drift\Widget\Element;
use Drift\Widget\Table\Table;
use Drift\Widget\Table\TableColumn;
use Drift\Widget\Table\TableColumnWidth;
use Drift\Widget\Text;

/**
 * `cell()` 返回共享控件时，`TableBuilder` 只修饰自己的副本，不能就地改原实例。
 *
 * ★ 判据：原实例不封存、无修饰；每格宽度与内边距独立；重建一次不叠壳。
 */
final class CellShellTest extends SmokeTestCase
{
    public function testSharedCellTextIsNotMutatedInPlace(): void
    {
        $shared = Text::make('共享');
        $table = Table::make([
            TableColumn::make('a', 'A')
                ->cell(static fn(mixed $row): Text => $shared)
                ->width(TableColumnWidth::fixed(80.0)),
            TableColumn::make('b', 'B')
                ->cell(static fn(mixed $row): Text => $shared)
                ->width(TableColumnWidth::fixed(120.0))
                ->cellPaddingX(6.0)
                ->align(TextAlign::End),
        ], Fixtures::rows(2))->keyField('id')->rowHeight(40.0)->headerHeight(32.0);

        $root = Fixtures::mount($table);
        $first = self::cellTexts($root);
        Fixtures::pump($root);
        $second = self::cellTexts($root);

        check(
            'Table · cell() 返回共享 Text：原实例不被修饰、不封存',
            $shared->mods()->isDefault() && !$shared->isSealed(),
            \sprintf('isDefault=%s sealed=%s', $shared->mods()->isDefault() ? 'yes' : 'no', $shared->isSealed() ? 'yes' : 'no'),
        );

        $expected = [
            ['width' => 80.0, 'pad' => 8.0],
            ['width' => 80.0, 'pad' => 8.0],
            ['width' => 120.0, 'pad' => 6.0],
            ['width' => 120.0, 'pad' => 6.0],
        ];
        check(
            'Table · 共享 Text 逐格独立：两列宽度 80/120、内边距 8/6，不串列',
            $first === $expected,
            \json_encode($first),
        );
        check(
            'Table · 共享 Text 重建后不叠壳（宽度与内边距不变）',
            $second === $expected,
            \json_encode($second),
        );

        $this->flushChecks();
    }

    /**
     * 树里内容为「共享」的 `Text`：逐个取盒宽与左内边距，按宽度、内边距排序。
     *
     * @return list<array{width: float, pad: float}>
     */
    private static function cellTexts(Element $root): array
    {
        $out = [];
        $stack = [$root];
        while ($stack !== []) {
            $el = \array_pop($stack);
            $widget = $el->widget();
            if ($widget instanceof Text && $widget->content() === '共享') {
                $size = $el->effectiveBox()?->size();
                $out[] = [
                    'width' => $size?->width ?? -1.0,
                    'pad' => $widget->mods()->insets()->left,
                ];
            }
            $el->visitChildren(static function (Element $child) use (&$stack): void {
                $stack[] = $child;
            });
        }

        \usort($out, static fn(array $x, array $y): int => [$x['width'], $x['pad']] <=> [$y['width'], $y['pad']]);

        return $out;
    }
}
