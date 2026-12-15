<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Rendering;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Rendering\Path;

/**
 * `Path::scaled()`：归一化图形 → 目标尺寸的**构造期**换算。
 *
 * 判据读 `commands()` 的原始坐标 —— 缩放错一位在真机上是"图标小了一圈"或
 * "挤在左上角"，靠像素反推既慢又分不清是哪一槽错了。
 *
 * ★ 就地改是 builder 约定（`moveTo()` 同样返回 `$this`）；要保原样先 `clone`。
 */
final class PathScaleTest extends SmokeTestCase
{
    public function testScaledMultipliesEveryCoordinateSlot(): void
    {
        $path = Path::create()
            ->moveTo(0.2, 0.3)
            ->lineTo(0.8, 0.9)
            ->quadTo(0.1, 0.4, 0.5, 0.6)
            ->cubicTo(0.1, 0.2, 0.3, 0.4, 0.5, 0.6)
            ->close();

        $path->scaled(10.0);
        $cmds = $path->commands();

        check(
            'Path · 缩放乘到全部坐标槽（二次两槽 + 三次四槽；空槽保持 0）',
            $cmds[0] === [Path::CMD_MOVE, 2.0, 3.0, 0.0, 0.0, 0.0, 0.0]
                && $cmds[1] === [Path::CMD_LINE, 8.0, 9.0, 0.0, 0.0, 0.0, 0.0]
                && $cmds[2] === [Path::CMD_QUAD, 1.0, 4.0, 5.0, 6.0, 0.0, 0.0]
                && $cmds[3] === [Path::CMD_CUBIC, 1.0, 2.0, 3.0, 4.0, 5.0, 6.0]
                && $cmds[4] === [Path::CMD_CLOSE, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0],
            '实际 ' . \json_encode($cmds),
        );

        $this->flushChecks();
    }

    public function testScaledMutatesInPlaceSoCloneIsTheWayToShare(): void
    {
        $glyph = Path::create()->moveTo(0.5, 0.5)->lineTo(1.0, 1.0);
        $small = (clone $glyph)->scaled(12.0);
        $large = (clone $glyph)->scaled(24.0);

        check(
            'Path · 同一份归一化数据能派生出两个尺寸（原样不动）',
            $small->commands()[1] === [Path::CMD_LINE, 12.0, 12.0, 0.0, 0.0, 0.0, 0.0]
                && $large->commands()[1] === [Path::CMD_LINE, 24.0, 24.0, 0.0, 0.0, 0.0, 0.0]
                && $glyph->commands()[1] === [Path::CMD_LINE, 1.0, 1.0, 0.0, 0.0, 0.0, 0.0],
        );

        $this->flushChecks();
    }

    public function testScaledKeepsEmptyPathEmpty(): void
    {
        $empty = Path::create()->scaled(16.0);

        check('Path · 空路径缩放后仍为空（不凭空长出命令）', $empty->isEmpty());

        $this->flushChecks();
    }
}
