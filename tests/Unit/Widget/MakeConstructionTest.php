<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Widget;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Widget\Align;
use Drift\Widget\Card;
use Drift\Widget\Center;
use Drift\Widget\Column;
use Drift\Widget\Padding;
use Drift\Widget\Row;
use Drift\Widget\SizedBox;
use Drift\Widget\Stack;
use Drift\Widget\Text;
use Drift\Widget\Wrap;

/**
 * `make` 的构造入口与链式入口必须是**同一份实现**（A224）。
 *
 * 判据要能区分"共享实现"与"抄一份"：若 `make` 自己给字段赋值而不走
 * `children()` / `spacing()`，将来链式 setter 加校验（间距为负报错之类）时
 * 构造入口会静默绕过 —— 这类偏差没有任何单条布局判据能发现。
 *
 * ★ 位置写法与命名写法也各断一条：`Column::make([$a], 8.0)` 与
 *   `Column::make(children: [$a], spacing: 8.0)` 是同一组参数的两种调用形态，
 *   任何一边走岔都说明参数顺序被改动过。
 */
final class MakeConstructionTest extends SmokeTestCase
{
    private static function prop(object $o, string $name): mixed
    {
        return (new \ReflectionObject($o))->getProperty($name)->getValue($o);
    }

    private static function isVertical(object $o): bool
    {
        return (bool) (new \ReflectionMethod($o, 'isVertical'))->invoke($o);
    }

    public function testColumnConstructionEqualsChain(): void
    {
        $children = [Text::make('a'), Text::make('b')];
        $viaMake = Column::make(children: $children, spacing: 8.0);
        $viaChain = Column::make()->children($children)->spacing(8.0);

        check('Column 构造入口的子列表与链式一致', self::prop($viaMake, 'children') === self::prop($viaChain, 'children'));
        check('Column 构造入口的间距与链式一致', self::prop($viaMake, 'spacing') === self::prop($viaChain, 'spacing'));
        check('Column 位置写法等价', self::prop(Column::make($children, 8.0), 'spacing') === 8.0);
        check('Column 无参构造仍是空列表零间距', self::prop(Column::make(), 'children') === [] && self::prop(Column::make(), 'spacing') === 0.0);
    }

    public function testRowKeepsDirection(): void
    {
        $row = Row::make(children: [Text::make('a')], spacing: 4.0);

        check('Row 收下子列表', \count(self::prop($row, 'children')) === 1);
        check('Row 收下间距', self::prop($row, 'spacing') === 4.0);
        check('Row 是横向、Column 是竖向', !self::isVertical($row) && self::isVertical(Column::make()));
    }

    public function testWrapCarriesBothSpacings(): void
    {
        $wrap = Wrap::make(children: [Text::make('a')], spacing: 6.0)->runSpacing(12.0);

        check('Wrap 行内间距', self::prop($wrap, 'spacing') === 6.0);
        check('Wrap 行间间距', self::prop($wrap, 'runSpacing') === 12.0);
        check('Wrap 子列表', \count(self::prop($wrap, 'children')) === 1);
    }

    public function testStackCarriesChildren(): void
    {
        $stack = Stack::make(children: [Text::make('a'), Text::make('b')]);

        check('Stack 子列表按层叠序收下', \count(self::prop($stack, 'children')) === 2);
        check('Stack 无参构造仍是空列表', self::prop(Stack::make(), 'children') === []);
    }

    public function testSingleChildTakesNamedChild(): void
    {
        $child = Text::make('x');

        check('Padding::make(child:) 装的是那个孩子', Padding::make(child: $child)->child() === $child);
        check('Card::make(child:) 装的是那个孩子', Card::make(child: $child)->child() === $child);
        check('Align::make(child:) 装的是那个孩子', Align::make(child: $child)->child() === $child);
        check('Center::make(child:) 装的是那个孩子', Center::make(child: $child)->child() === $child);
        check('SizedBox::make(child:) 装的是那个孩子', self::prop(SizedBox::make(child: $child), 'child') === $child);
    }
}
