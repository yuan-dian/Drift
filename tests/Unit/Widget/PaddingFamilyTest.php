<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Widget;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\EdgeInsets;
use Drift\Geometry\Size;
use Drift\Layout\RenderBox;
use Drift\Widget\Column;
use Drift\Widget\LazyColumn;
use Drift\Widget\PopupPanel;
use Drift\Widget\SizedBox;
use Drift\Widget\Text;
use Drift\Widget\Widget;

/**
 * 内距三入口同口径：`padding()` / `paddingAll()` / `paddingOnly()` 都收敛到虚方法 `padding()`。
 *
 * 守的是"覆写一处全家族生效"：`Flex` / `LazyList` / `LazyGrid` / `PopupPanel` 把内距交给
 * 自己的排布数学（主轴长度 / 行让开 / 面板留白）—— `paddingAll()` / `paddingOnly()`
 * 若直写 `$mods`，会绕过覆写、与 `padding()` 落进两个字段（双份内距或内距不进排布）。
 *
 * | # | 判据 | 漏了会怎样 |
 * |---|---|---|
 * | 1 | `paddingOnly()` 没给的边 = 0（不累加上一次） | 与 `EdgeInsets::only()` / `Padding::only()` 同词两义 |
 * | 2 | `Column` 上 `paddingAll()` / `paddingOnly()` 与 `padding(EdgeInsets::…)` 尺寸一致、且不写 `$mods` | 内距绕过 Flex 排布 / 与自身字段叠加 |
 * | 3 | `LazyColumn::paddingAll()` 写进 `insets()` | 视口内距退化成盒修饰（不随内容滚动） |
 * | 4 | `PopupPanel::paddingAll()` 覆盖默认内距而不是叠在它上面 | 默认 4 + 8 双份内距 |
 */
final class PaddingFamilyTest extends SmokeTestCase
{
    private static function laidOut(Widget $widget): ?RenderBox
    {
        $el = $widget->createElement();
        $el->mount(null, smokeContext());
        $box = $el->effectiveBox();
        $box?->layout(BoxConstraints::loose(new Size(200.0, 200.0)));

        return $box;
    }

    public function testPaddingOnlyZeroesUnspecifiedEdges(): void
    {
        $plain = Text::make('x')->paddingAll(8.0)->paddingOnly(right: 2.0);
        $mods = $plain->mods();
        check(
            'Widget · paddingOnly 没给的边 = 0（不保留上一次的 8）',
            $mods->padLeft() === 0.0 && $mods->padTop() === 0.0
                && $mods->padRight() === 2.0 && $mods->padBottom() === 0.0,
            sprintf('实际 %.1f / %.1f / %.1f / %.1f', $mods->padLeft(), $mods->padTop(), $mods->padRight(), $mods->padBottom())
        );

        $this->flushChecks();
    }

    public function testFlexPaddingFamilyGoesThroughLayoutPadding(): void
    {
        $child = static fn (): Widget => SizedBox::make()->size(10.0, 10.0);
        $all = Column::make()->paddingAll(8.0)->children([$child()]);
        $ref = Column::make()->padding(EdgeInsets::all(8.0))->children([$child()]);
        $only = Column::make()->paddingOnly(left: 8.0)->children([$child()]);

        $boxAll = self::laidOut($all);
        $boxRef = self::laidOut($ref);
        $boxOnly = self::laidOut($only);
        check(
            'Layout · Column 上 paddingAll / paddingOnly 与 padding(EdgeInsets) 尺寸一致',
            $boxAll?->size()?->width === 26.0 && $boxAll->size()?->height === 26.0
                && $boxRef?->size()?->width === 26.0 && $boxRef->size()?->height === 26.0
                && $boxOnly?->size()?->width === 18.0 && $boxOnly->size()?->height === 10.0,
            sprintf(
                '实际 all %.1f×%.1f / ref %.1f×%.1f / only %.1f×%.1f',
                $boxAll?->size()?->width ?? -1.0,
                $boxAll?->size()?->height ?? -1.0,
                $boxRef?->size()?->width ?? -1.0,
                $boxRef?->size()?->height ?? -1.0,
                $boxOnly?->size()?->width ?? -1.0,
                $boxOnly?->size()?->height ?? -1.0,
            )
        );
        check(
            'Layout · 容器内距不写进 $mods（否则与自身字段叠加成双份）',
            !$all->mods()->hasPadding() && !$only->mods()->hasPadding()
        );

        $this->flushChecks();
    }

    public function testLazyColumnPaddingAllLandsInInsets(): void
    {
        $lazy = LazyColumn::make(40.0)->paddingAll(8.0);
        check(
            'Widget · LazyColumn::paddingAll 写进 insets（不是盒修饰）',
            $lazy->insets()->equals(EdgeInsets::all(8.0)) && !$lazy->mods()->hasPadding(),
            sprintf(
                'insets %s / mods.hasPadding %s',
                $lazy->insets()->equals(EdgeInsets::all(8.0)) ? 'all(8)' : '别的值',
                $lazy->mods()->hasPadding() ? 'true' : 'false',
            )
        );

        $this->flushChecks();
    }

    public function testPopupPanelPaddingAllReplacesOwnPadding(): void
    {
        $child = static fn (): Widget => SizedBox::make()->size(10.0, 10.0);
        $panel = PopupPanel::make($child())->paddingAll(8.0);
        $ref = PopupPanel::make($child())->padding(EdgeInsets::all(8.0));
        $box = self::laidOut($panel);
        $boxRef = self::laidOut($ref);
        check(
            'Widget · PopupPanel::paddingAll 覆盖默认内距（= padding(all(8))，不是默认 4 + 8）',
            $box?->size()?->width === $boxRef?->size()?->width
                && $box?->size()?->height === $boxRef?->size()?->height
                && !$panel->mods()->hasPadding(),
            sprintf(
                '实际 %.1f×%.1f / ref %.1f×%.1f',
                $box?->size()?->width ?? -1.0,
                $box?->size()?->height ?? -1.0,
                $boxRef?->size()?->width ?? -1.0,
                $boxRef?->size()?->height ?? -1.0,
            )
        );

        $this->flushChecks();
    }
}
