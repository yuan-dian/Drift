<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Rendering;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Rendering\BoxShadow;
use Drift\Rendering\Color;
use Drift\Rendering\Elevation;

/**
 * `BoxShadow`：浓度 → 几何的换算，与多层插值。
 *
 * ★ 这两条都不在像素上看得出来，但错了会**静默**：`elevation()` 的公式偏一点，
 *   所有卡片的影子就整体偏大/偏小，而没有任何一条断言会响。
 * ★ 构造器的三处 `Errors::report()` 不测：那是 FATAL（`abort()` 直接退出进程），
 *   测试进程活不到断言。与 `Shadow` 同一笔账。
 */
final class BoxShadowTest extends SmokeTestCase
{
    public function testElevationPushesGeometryFromAlpha(): void
    {
        $s = BoxShadow::elevation(Elevation::Raised);

        check(
            'BoxShadow · elevation() 浓度 → alpha / dy / blur 的公式（blur = 3+9t、dy = 1+3t）',
            $s->color->a === 15
            && self::near($s->dy, 1.18)
            && self::near($s->blur, 3.54)
            && self::near($s->dx, 0.0)
            && self::near($s->spread, 0.0)
            && $s->color->r === 0
            && $s->color->g === 0
            && $s->color->b === 0,
            sprintf('a=%d dy=%.4f blur=%.4f', $s->color->a, $s->dy, $s->blur),
        );
    }

    public function testElevationOfFlatIsAnInvisibleZeroEnd(): void
    {
        $flat = BoxShadow::elevation(Elevation::Flat);

        check(
            'BoxShadow · elevation(Flat) ⇒ 1/255 的零端（几何全 0，视觉不存在）',
            $flat->color->a === 1
            && self::near($flat->dx, 0.0)
            && self::near($flat->dy, 0.0)
            && self::near($flat->blur, 0.0)
            && self::near($flat->spread, 0.0),
            sprintf('a=%d dy=%.2f blur=%.2f', $flat->color->a, $flat->dy, $flat->blur),
        );
        check(
            'BoxShadow · elevation(负数) 也走零端（不报错、不留负几何）',
            BoxShadow::elevation(-0.5)->color->a === 1,
        );
    }

    public function testElevationClampsAboveOne(): void
    {
        $s = BoxShadow::elevation(2.0);

        check(
            'BoxShadow · elevation(>1) 夹到 1（alpha 封顶 255，不溢出到别的颜色通道）',
            $s->color->a === 255 && self::near($s->blur, 12.0) && self::near($s->dy, 4.0),
            sprintf('a=%d blur=%.2f', $s->color->a, $s->blur),
        );
    }

    public function testLerpHitsBothEndsExactly(): void
    {
        $a = new BoxShadow(Color::fromRgba(0, 0, 0, 20), 1.0, 2.0, 4.0, 0.0);
        $b = new BoxShadow(Color::fromRgba(0, 0, 0, 200), 5.0, 6.0, 10.0, 3.0);

        $at0 = BoxShadow::lerp($a, $b, 0.0);
        $at1 = BoxShadow::lerp($a, $b, 1.0);

        check(
            'BoxShadow · lerp(t=0) 落在起点、lerp(t=1) 落在终点（收口帧不留浮点尾巴）',
            $at0->color->a === 20 && self::near($at0->dx, 1.0) && self::near($at0->spread, 0.0)
            && $at1->color->a === 200 && self::near($at1->dx, 5.0) && self::near($at1->spread, 3.0),
            sprintf('t0.a=%d t1.a=%d', $at0->color->a, $at1->color->a),
        );
    }

    public function testLerpMidpointIsLinear(): void
    {
        $a = new BoxShadow(Color::fromRgba(0, 0, 0, 100), 0.0, 2.0, 4.0, 0.0);
        $b = new BoxShadow(Color::fromRgba(0, 0, 0, 200), 10.0, 6.0, 12.0, 4.0);
        $mid = BoxShadow::lerp($a, $b, 0.5);

        check(
            'BoxShadow · lerp(0.5) 每维都取中（不是只插颜色）',
            $mid->color->a === 150
            && self::near($mid->dx, 5.0)
            && self::near($mid->dy, 4.0)
            && self::near($mid->blur, 8.0)
            && self::near($mid->spread, 2.0),
            sprintf('a=%d dx=%.2f dy=%.2f blur=%.2f spread=%.2f',
                $mid->color->a, $mid->dx, $mid->dy, $mid->blur, $mid->spread),
        );
    }

    private static function near(float $a, float $b): bool
    {
        return \abs($a - $b) < 1e-9;
    }
}
