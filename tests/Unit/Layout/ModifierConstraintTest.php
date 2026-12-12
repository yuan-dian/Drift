<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Layout;

use Drift\Dev\Smoke\Layout\SolidBox;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Rendering\Modifier;

/**
 * 尺寸区间修饰（`widthIn` / `heightIn`）：窗口怎么算、怎么进布局。
 *
 * 分两层守：
 *   ① `tighten()` 的**窗口算术** —— 区间与父约束、与定值 `width()` 的优先关系；
 *   ② 端到端 —— 下限真的把自然尺寸顶上去（用 `SolidBox`：它只会被"顶大"，
 *      不会被"压小"，所以只跑下限方向；上限方向让不肯缩的盒去跑会撞 C6，
 *      那是另一条正确行为，不是这里的判据）。
 *
 * ★ 区间是**窗口**、定值是窗口里的**一个点**：`width(500)` 配 `widthIn(_, 400)` 得 400。
 */
final class ModifierConstraintTest extends SmokeTestCase
{
    private static function natural(): SolidBox
    {
        return new SolidBox(new Size(50.0, 10.0), 50.0, 10.0);
    }

    private static function loose(): BoxConstraints
    {
        return BoxConstraints::loose(new Size(400.0, 400.0));
    }

    public function testMinWidthPullsNaturalSizeUp(): void
    {
        $box = self::natural();
        $box->setMods((new Modifier())->withWidthIn(100.0, 200.0));
        $box->layout(self::loose());

        check(
            'Layout · widthIn 的下限把自然宽 50 顶到 100（高不受影响）',
            $box->size()?->width === 100.0 && $box->size()?->height === 10.0,
            '实际 ' . (string) ($box->size()?->width ?? -1.0) . '×' . (string) ($box->size()?->height ?? -1.0)
        );

        $this->flushChecks();
    }

    public function testHeightRangeWorksOnTheOtherAxis(): void
    {
        $box = self::natural();
        $box->setMods((new Modifier())->withHeightIn(20.0, 60.0));
        $box->layout(self::loose());

        check(
            'Layout · heightIn 只动高（宽仍是自然 50）',
            $box->size()?->height === 20.0 && $box->size()?->width === 50.0,
            '实际 ' . (string) ($box->size()?->width ?? -1.0) . '×' . (string) ($box->size()?->height ?? -1.0)
        );

        $this->flushChecks();
    }

    public function testWindowArithmetic(): void
    {
        $loose = self::loose();

        $upper = (new Modifier())->withWidthIn(\NAN, 40.0)->tighten($loose);
        check(
            'Layout · 只给上限 ⇒ 窗口收成 0..40（下限不动）',
            $upper->minWidth === 0.0 && $upper->maxWidth === 40.0,
            '实际 ' . (string) $upper->minWidth . '..' . (string) $upper->maxWidth
        );

        $tightParent = (new Modifier())->withWidthIn(100.0, 200.0)
            ->tighten(BoxConstraints::tight(new Size(30.0, 10.0)));
        check(
            'Layout · 父紧到 30 时区间听父的（不抛 min>max）',
            $tightParent->minWidth === 30.0 && $tightParent->maxWidth === 30.0,
            '实际 ' . (string) $tightParent->minWidth . '..' . (string) $tightParent->maxWidth
        );

        $clamped = (new Modifier())->withWidth(500.0)->withWidthIn(\NAN, 400.0)->tighten($loose);
        check(
            'Layout · 定值 500 被区间上限 400 夹住（区间是窗口，定值只是窗口里的点）',
            $clamped->minWidth === 400.0 && $clamped->maxWidth === 400.0,
            '实际 ' . (string) $clamped->minWidth . '..' . (string) $clamped->maxWidth
        );

        check(
            'Layout · 两端都不设 ⇒ 原样返回入参（不额外分配）',
            (new Modifier())->withWidthIn(\NAN, \NAN)->tighten($loose) === $loose
        );

        $this->flushChecks();
    }

    public function testRangeCountsAsNonDefaultModifier(): void
    {
        check(
            'Layout · 只声明区间也算"有修饰"（漏判 ⇒ 不产盒的控件上静默失效）',
            !(new Modifier())->withWidthIn(10.0, 20.0)->isDefault()
                && !(new Modifier())->withHeightIn(10.0, 20.0)->isDefault()
                && (new Modifier())->withWidthIn(\NAN, \NAN)->isDefault()
        );

        $this->flushChecks();
    }
}
