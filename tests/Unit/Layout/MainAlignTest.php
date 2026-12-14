<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Layout;

use Drift\Dev\Smoke\Layout\SolidBox;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\EdgeInsets;
use Drift\Geometry\FlexAlign;
use Drift\Geometry\MainAlign;
use Drift\Geometry\Size;
use Drift\Layout\Overflow;
use Drift\Layout\RenderFlex;

/**
 * 主轴对齐（`MainAlign`）：剩余空间放哪里。
 *
 * 每支都用**同一组夹具**（三个 50 宽的子、300 宽的行）算一遍落位，这样六种对齐的
 * 差别只剩一个数字，读错一格就红。
 *
 * ★ 另守三条边界：`grow` 吃满剩余时对齐必须退化为不动、负剩余（溢出）不许把子
 *   推向负偏移、`spacing` 必须先扣在剩余之前（否则两端对齐会溢出）。
 */
final class MainAlignTest extends SmokeTestCase
{
    /** @param list<float> $widths */
    private static function row(MainAlign $align, array $widths, float $spacing = 0.0): RenderFlex
    {
        $row = new RenderFlex(false, $spacing, new EdgeInsets(), FlexAlign::Start, Overflow::Clip, $align);
        foreach ($widths as $width) {
            $row->addChild(new SolidBox(new Size($width, 10.0), $width, 10.0));
        }

        return $row;
    }

    /** @param RenderFlex $row @return list<float> */
    private static function offsets(RenderFlex $row): array
    {
        $out = [];
        foreach ($row->children() as $child) {
            $out[] = $child->offsetX();
        }

        return $out;
    }

    public function testSixAlignmentsPlaceThreeChildren(): void
    {
        // 三个 50 宽的子排进 300 宽：剩余 150
        $cases = [
            'Start' => [MainAlign::Start, [0.0, 50.0, 100.0]],
            'Center' => [MainAlign::Center, [75.0, 125.0, 175.0]],
            'End' => [MainAlign::End, [150.0, 200.0, 250.0]],
            'SpaceBetween' => [MainAlign::SpaceBetween, [0.0, 125.0, 250.0]],
            'SpaceAround' => [MainAlign::SpaceAround, [25.0, 125.0, 225.0]],
            'SpaceEvenly' => [MainAlign::SpaceEvenly, [37.5, 125.0, 212.5]],
        ];

        foreach ($cases as $label => [$align, $expected]) {
            $row = self::row($align, [50.0, 50.0, 50.0]);
            $row->layout(BoxConstraints::tight(new Size(300.0, 40.0)));
            $actual = self::offsets($row);
            check(
                'Layout · 主轴 ' . $label . ' 的三个落位',
                $actual === $expected,
                '期望 ' . \implode('/', $expected) . ' 实际 ' . \implode('/', $actual)
            );
        }

        $this->flushChecks();
    }

    public function testSpacingIsSubtractedBeforeDistributing(): void
    {
        // 两个间隙共 20，剩余 = 300 - 150 - 20 = 130；SpaceBetween 每隙 +65
        $row = self::row(MainAlign::SpaceBetween, [50.0, 50.0, 50.0], 10.0);
        $row->layout(BoxConstraints::tight(new Size(300.0, 40.0)));
        $actual = self::offsets($row);
        check(
            'Layout · 两端对齐先扣 spacing 再分剩余（末子右边界正好贴 300）',
            $actual === [0.0, 125.0, 250.0],
            '实际 ' . \implode('/', $actual)
        );

        $this->flushChecks();
    }

    public function testSingleChildSpaceBetweenFallsBackToStart(): void
    {
        $row = self::row(MainAlign::SpaceBetween, [50.0]);
        $row->layout(BoxConstraints::tight(new Size(300.0, 40.0)));
        check(
            'Layout · 单个子没有"之间"可填 ⇒ 两端对齐退化为 Start',
            self::offsets($row) === [0.0],
            '实际 ' . \implode('/', self::offsets($row))
        );

        $this->flushChecks();
    }

    public function testGrowChildConsumesFreeSpaceSoAlignDoesNothing(): void
    {
        // 第二个子 grow=1 吃满 200 剩余 ⇒ 没有剩余可对齐，Center 与 Start 落位相同
        $row = new RenderFlex(false, 0.0, new EdgeInsets(), FlexAlign::Start, Overflow::Clip, MainAlign::Center);
        $row->addChild(new SolidBox(new Size(50.0, 10.0), 50.0, 10.0));
        $grow = new SolidBox(new Size(50.0, 10.0), 50.0, 10.0);
        $grow->setFlexIntent(1, 0, \NAN, null);
        $row->addChild($grow);

        $row->layout(BoxConstraints::tight(new Size(300.0, 40.0)));
        $actual = self::offsets($row);
        check(
            'Layout · grow 吃满剩余 ⇒ 主轴对齐不起作用（对齐是分配之后的落位）',
            $actual === [0.0, 50.0],
            '实际 ' . \implode('/', $actual)
        );

        $this->flushChecks();
    }

    public function testOverflowDoesNotShiftChildren(): void
    {
        // 三个 200 宽塞进 300：负剩余 300 ⇒ 不许把首子推到负偏移
        $row = self::row(MainAlign::Center, [200.0, 200.0, 200.0]);
        $row->layout(BoxConstraints::tight(new Size(300.0, 40.0)));
        $actual = self::offsets($row);
        check(
            'Layout · 溢出时对齐不参与（仍从起点排）',
            $actual === [0.0, 200.0, 400.0],
            '实际 ' . \implode('/', $actual)
        );

        $this->flushChecks();
    }

    public function testVerticalMainAlignUsesYAxis(): void
    {
        $column = new RenderFlex(true, 0.0, new EdgeInsets(), FlexAlign::Start, Overflow::Clip, MainAlign::End);
        $column->addChild(new SolidBox(new Size(10.0, 30.0), 10.0, 30.0));
        $column->addChild(new SolidBox(new Size(10.0, 30.0), 10.0, 30.0));

        $column->layout(BoxConstraints::tight(new Size(80.0, 200.0)));
        $y = [];
        foreach ($column->children() as $child) {
            $y[] = $child->offsetY();
        }

        check(
            'Layout · Column 的主轴对齐落在 Y 轴（End ⇒ 首子 140）',
            $y === [140.0, 170.0],
            '实际 ' . \implode('/', $y)
        );

        $this->flushChecks();
    }

    public function testMatchesConfigurationSeesMainAlign(): void
    {
        $box = new RenderFlex(false, 0.0, new EdgeInsets(), FlexAlign::Start, Overflow::Clip, MainAlign::Center);
        check(
            'Layout · 配置判等包含主轴对齐（漏比 ⇒ 换对齐不换盒、静默不生效）',
            !$box->matchesConfiguration(false, 0.0, new EdgeInsets(), FlexAlign::Start, Overflow::Clip, MainAlign::Start)
                && $box->matchesConfiguration(false, 0.0, new EdgeInsets(), FlexAlign::Start, Overflow::Clip, MainAlign::Center)
        );

        $this->flushChecks();
    }
}
