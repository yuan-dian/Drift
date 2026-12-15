<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Rendering;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\Scale;
use Drift\Rendering\Color;
use Drift\Rendering\Paint;
use Drift\Rendering\Path;
use Drift\Rendering\RasterCanvas;

/**
 * 软光栅上的三次贝塞尔与 SVG 弧：扁平化真走了曲线，不是悄悄退化成弦。
 *
 * ★ 判据挑"弦上没有、曲线上有"的像素：只断言"有墨"时，CUBIC 被忽略（只剩
 *   起终点之间的直线）也会绿。
 */
final class PathCubicRasterTest extends SmokeTestCase
{
    public function testCubicBulgesAwayFromTheChord(): void
    {
        $canvas = new RasterCanvas(32, 32, Color::white(), Scale::of(1.0));
        $canvas->drawPath(
            Path::create()->moveTo(4.0, 4.0)->cubicTo(24.0, 4.0, 24.0, 20.0, 4.0, 20.0),
            Paint::stroke(Color::black(), 2.0),
        );

        check(
            'Path · 三次贝塞尔中段落在 t=0.5 的 (19,12)，弦上 (5,12) 无墨',
            self::hasInkNear($canvas, 19, 12, 1) && !self::hasInkNear($canvas, 5, 12, 1),
        );

        $this->flushChecks();
    }

    public function testSvgArcRendersAsUpperSemicircle(): void
    {
        $canvas = new RasterCanvas(32, 32, Color::white(), Scale::of(1.0));
        $canvas->drawPath(
            Path::fromSvg('M 6 16 A 10 10 0 0 1 26 16'),
            Paint::stroke(Color::black(), 2.0),
        );

        check(
            'Path · SVG 半圆弧画成圆顶（顶 (16,6) 有墨、圆心 (16,16) 无墨）',
            self::hasInkNear($canvas, 16, 6, 2) && !self::hasInkNear($canvas, 16, 16, 1),
        );

        $this->flushChecks();
    }

    private static function hasInkNear(RasterCanvas $canvas, int $x, int $y, int $radius): bool
    {
        for ($dy = -$radius; $dy <= $radius; $dy++) {
            for ($dx = -$radius; $dx <= $radius; $dx++) {
                if (!$canvas->pixelAt($x + $dx, $y + $dy)->equals(Color::white())) {
                    return true;
                }
            }
        }

        return false;
    }
}
