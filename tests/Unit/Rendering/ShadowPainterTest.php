<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Rendering;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\Rect;
use Drift\Rendering\BoxShadow;
use Drift\Rendering\CanvasCapabilities;
use Drift\Rendering\CapabilityTable;
use Drift\Rendering\Color;
use Drift\Rendering\DisplayList;
use Drift\Rendering\RecordingCanvas;
use Drift\Rendering\Shadow;
use Drift\Rendering\ShadowPainter;

/**
 * `ShadowPainter::paint()` —— 一层一次，两条渲染路各自的形状。
 *
 * ## 判据用命令流而不是像素
 *
 * 降级路径的三层外扩在像素上要看"过渡带"，随 `blur` 变成小数后边界会碎；
 * 而命令流能直接回答"画了几次、每次的矩形多大、偏移多少"——**形状**是这里
 * 真正要钉的东西，像素只是它的结果。
 *
 * ★ `RecordingCanvas` 默认取 soft-raster 的能力（无 shadow）⇒ 走降级；
 *   传 skia-cpu 能力表才走真模糊。两条路用同一个夹具，差别只在构造参数。
 */
final class ShadowPainterTest extends SmokeTestCase
{
    private static function record(BoxShadow $shadow, ?CapabilityTable $capabilities = null): DisplayList
    {
        $list = new DisplayList();
        $canvas = new RecordingCanvas($list, $capabilities);

        ShadowPainter::paint($canvas, new Rect(0.0, 0.0, 40.0, 20.0), 4.0, $shadow);

        return $list;
    }

    /** 数某类 op 出现了几次 */
    private static function countOps(DisplayList $list, int $op): int
    {
        $n = 0;
        for ($i = 0; $i < $list->count(); $i++) {
            if ($list->opAt($i) === $op) {
                ++$n;
            }
        }

        return $n;
    }

    /** 取第 `$nth` 个 `$op` 的下标（找不到返回 -1） */
    private static function nthOp(DisplayList $list, int $op, int $nth): int
    {
        $n = 0;
        for ($i = 0; $i < $list->count(); $i++) {
            if ($list->opAt($i) === $op) {
                if ($n === $nth) {
                    return $i;
                }
                ++$n;
            }
        }

        return -1;
    }

    public function testFallbackDrawsThreeBandsForSoftBlur(): void
    {
        $list = self::record(new BoxShadow(Color::fromRgba(0, 0, 0, 120), 0.0, 0.0, 9.0));

        check(
            'ShadowPainter · 软模糊降级画三层（单层实心矩形看起来像描边）',
            self::countOps($list, DisplayList::OP_DRAW_RECT) === 3,
            'drawRect=' . self::countOps($list, DisplayList::OP_DRAW_RECT),
        );

        // 三层外扩 = blur × [1, 2/3, 1/3] ⇒ 9 / 6 / 3
        $widths = [];
        for ($i = 0; $i < 3; $i++) {
            $idx = self::nthOp($list, DisplayList::OP_DRAW_RECT, $i);
            $rect = $idx >= 0 ? $list->argAt($idx, 0) : null;
            $widths[] = $rect instanceof Rect ? \round($rect->width, 3) : -1.0;
        }

        check(
            'ShadowPainter · 三层外扩按 blur 等比递减（9 ⇒ 宽 40+18 / 40+12 / 40+6）',
            $widths === [58.0, 52.0, 46.0],
            'widths=' . \implode(',', \array_map(static fn (float $w): string => (string) $w, $widths)),
        );
    }

    public function testHardBlurDrawsASingleRect(): void
    {
        $list = self::record(new BoxShadow(Color::fromRgba(0, 0, 0, 200), 0.0, 0.0, 0.0));

        check(
            'ShadowPainter · blur=0 ⇒ 硬边走单次 drawRect（三层叠一个实心矩形只是浪费）',
            self::countOps($list, DisplayList::OP_DRAW_RECT) === 1,
            'drawRect=' . self::countOps($list, DisplayList::OP_DRAW_RECT),
        );
    }

    public function testSpreadInflatesTheShapeBeforeBlurring(): void
    {
        // blur=0 ⇒ 单层，矩形尺寸直接可读；spread=5 ⇒ 宽 40+10、圆角 4+5
        $list = self::record(new BoxShadow(Color::fromRgba(0, 0, 0, 200), 0.0, 0.0, 0.0, 5.0));
        $idx = self::nthOp($list, DisplayList::OP_DRAW_RECT, 0);
        $rect = $idx >= 0 ? $list->argAt($idx, 0) : null;

        check(
            'ShadowPainter · spread 先把形状外扩（不是模糊半径）',
            $rect instanceof Rect && \round($rect->width, 3) === 50.0
                && \round($rect->height, 3) === 30.0,
            $rect instanceof Rect
                ? \sprintf('w=%.2f h=%.2f', $rect->width, $rect->height)
                : 'rect 不是 Rect',
        );
    }

    public function testFallbackAppliesOffsetItself(): void
    {
        $list = self::record(new BoxShadow(Color::fromRgba(0, 0, 0, 200), 3.0, 7.0, 0.0));
        $idx = self::nthOp($list, DisplayList::OP_DRAW_RECT, 0);
        $rect = $idx >= 0 ? $list->argAt($idx, 0) : null;

        check(
            'ShadowPainter · 降级路径自己施加 dx/dy（没有 Shadow 原语替它偏移）',
            $rect instanceof Rect && \round($rect->left, 3) === 3.0 && \round($rect->top, 3) === 7.0,
            $rect instanceof Rect
                ? \sprintf('left=%.2f top=%.2f', $rect->left, $rect->top)
                : 'rect 不是 Rect',
        );
    }

    public function testCapShadowPathRecordsOneShadowPerLayer(): void
    {
        $list = self::record(
            new BoxShadow(Color::fromRgba(10, 20, 30, 180), 2.0, 5.0, 12.0),
            CanvasCapabilities::forProfile(CanvasCapabilities::PROFILE_SKIA_CPU),
        );

        check(
            'ShadowPainter · 有 CAP_SHADOW ⇒ 一次真模糊 op（不是三层外扩）',
            self::countOps($list, DisplayList::OP_DRAW_SHADOW) === 1
                && self::countOps($list, DisplayList::OP_DRAW_RECT) === 0,
            \sprintf(
                'shadow=%d rect=%d',
                self::countOps($list, DisplayList::OP_DRAW_SHADOW),
                self::countOps($list, DisplayList::OP_DRAW_RECT),
            ),
        );

        $idx = self::nthOp($list, DisplayList::OP_DRAW_SHADOW, 0);
        $primitive = $idx >= 0 ? $list->argAt($idx, 0) : null;

        check(
            'ShadowPainter · 真模糊把颜色 / 偏移 / 模糊原样交给 Shadow 原语（不再自己 translate）',
            $primitive instanceof Shadow
                && $primitive->color->r === 10
                && $primitive->color->a === 180
                && \round($primitive->dx, 3) === 2.0
                && \round($primitive->dy, 3) === 5.0
                && \round($primitive->blur, 3) === 12.0,
            $primitive instanceof Shadow
                ? \sprintf('dx=%.1f dy=%.1f blur=%.1f', $primitive->dx, $primitive->dy, $primitive->blur)
                : 'op 参数不是 Shadow',
        );
    }

    /**
     * 多层由调用方循环 —— 一层一次，次数与层数相等（绘制顺序 = 列表顺序）。
     *
     * ★ 这条挡的是"`paint()` 悄悄只画第一层"：那种实现单层场景全绿，
     *   只有声明两层时影子少一半，而没有任何断言会响。
     */
    public function testEachLayerCostsItsOwnOps(): void
    {
        $list = new DisplayList();
        $canvas = new RecordingCanvas($list, CanvasCapabilities::forProfile(CanvasCapabilities::PROFILE_SKIA_CPU));

        $rect = new Rect(0.0, 0.0, 40.0, 20.0);
        ShadowPainter::paint($canvas, $rect, 4.0, new BoxShadow(Color::fromRgba(0, 0, 0, 40), 0.0, 1.0, 4.0));
        ShadowPainter::paint($canvas, $rect, 4.0, new BoxShadow(Color::fromRgba(0, 0, 0, 90), 0.0, 6.0, 16.0));

        check(
            'ShadowPainter · 两层 ⇒ 两次 op，顺序与声明一致（后画的盖前面）',
            self::countOps($list, DisplayList::OP_DRAW_SHADOW) === 2,
            'shadow=' . self::countOps($list, DisplayList::OP_DRAW_SHADOW),
        );

        $first = self::nthOp($list, DisplayList::OP_DRAW_SHADOW, 0);
        $second = self::nthOp($list, DisplayList::OP_DRAW_SHADOW, 1);
        $a = $first >= 0 ? $list->argAt($first, 0) : null;
        $b = $second >= 0 ? $list->argAt($second, 0) : null;

        check(
            'ShadowPainter · 先声明的先画（第一笔是 alpha 40 那层）',
            $a instanceof Shadow && $b instanceof Shadow
                && $a->color->a === 40 && $b->color->a === 90,
            ($a instanceof Shadow && $b instanceof Shadow)
                ? \sprintf('a=%d/%d', $a->color->a, $b->color->a)
                : 'op 参数不是 Shadow',
        );
    }
}
