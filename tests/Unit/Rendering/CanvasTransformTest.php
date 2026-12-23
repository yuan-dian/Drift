<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Rendering;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\Matrix2D;
use Drift\Geometry\Rect;
use Drift\Geometry\Scale;
use Drift\Rendering\Color;
use Drift\Rendering\DisplayList;
use Drift\Rendering\Paint;
use Drift\Rendering\Path;
use Drift\Rendering\RasterCanvas;
use Drift\Rendering\RecordingCanvas;

/**
 * `Canvas::transform()` 的三后端口径（A1c / A293）。
 *
 * ## 判据分两块，各测各的
 *
 * | 块 | 判据 | 为什么不能互相替代 |
 * |---|---|---|
 * | 录制 `RecordingCanvas` | 纯平移**折叠**进偏移，绘制 op 坐标直接带偏移；遇非平移才落地成 `OP_TRANSLATE` + `OP_TRANSFORM` | 这是"平移路径零成本"的结构保证，像素看不出来 |
 * | 光栅 `RasterCanvas` | 变换后的**落点**与公式推出来的一致 | 命令录对了不代表画对了（`toDevice` 漏一行就全偏） |
 *
 * ★ 像素判据全部**按公式推**：`scaling(2,2)` 把 `(10,10,20×10)` 变成
 *   `(20,20,40×20)`，每个断言点都能手算，不做"看哪里像"的拟合。
 *
 * ★ `RasterCanvas` 的旋转只测"画的是外接框"，不测精确像素：软光栅没有字形的仿射
 *   能力，矩形旋转降级为**外接框**（类注释写明的取舍）。`TransformTest` 测的是布局
 *   与命中、不含像素 ⇒ 旋转类 golden 只证明"降级没变"，不代表真机。
 */
final class CanvasTransformTest extends SmokeTestCase
{
    public function testRecordingFoldsPureTranslation(): void
    {
        $list = new DisplayList();
        $canvas = new RecordingCanvas($list);

        $canvas->transform(Matrix2D::translation(7.0, -3.0));
        $canvas->transform(Matrix2D::rotation(15.0));
        $canvas->translate(1.0, 2.0);

        check(
            'Transform · 纯平移折叠，遇非平移才落地成 OP_TRANSLATE',
            $list->count() === 2 && $list->opAt(0) === DisplayList::OP_TRANSLATE,
            'count=' . $list->count() . ' op=' . $list->opAt(0),
        );
        check(
            'Transform · 非平移先落地累计偏移再录矩阵',
            $list->argAt(0, 0) === 7.0 && $list->argAt(0, 1) === -3.0
                && $list->opAt(1) === DisplayList::OP_TRANSFORM
                && $list->argAt(1, 0) instanceof Matrix2D,
            'op1=' . $list->opAt(1),
        );
        check(
            'Transform · 后续 translate() 仍折叠（不再追加命令）',
            $list->count() === 2,
            'count=' . $list->count(),
        );
    }

    public function testRecordingFoldsOffsetUntilCommandNeedsIt(): void
    {
        $list = new DisplayList();
        $canvas = new RecordingCanvas($list);

        $canvas->save();
        $canvas->translate(5.0, 6.0);
        $canvas->drawRect(new Rect(1.0, 2.0, 10.0, 10.0), Paint::fill(Color::fromRgb(255, 0, 0)));
        $canvas->drawPath(Path::create()->moveTo(0.0, 0.0)->lineTo(10.0, 0.0), Paint::stroke(Color::fromRgb(0, 0, 0), 1.0));
        $canvas->restore();

        check(
            'Transform · 纯平移绘制折叠成坐标（不产生 translate/save 命令）',
            $list->count() === 5 && $list->opAt(0) === DisplayList::OP_DRAW_RECT,
            'ops=' . $list->count(),
        );
        check(
            'Transform · 折叠后的绘制坐标已含偏移',
            ($r = $list->argAt(0, 0)) instanceof Rect && $r->left === 6.0 && $r->top === 8.0,
            'rect=' . (($r = $list->argAt(0, 0)) instanceof Rect ? $r->left . ',' . $r->top : '?'),
        );
        check(
            'Transform · 路径命令前落地偏移（补 OP_SAVE + OP_TRANSLATE）',
            $list->opAt(1) === DisplayList::OP_SAVE
                && $list->opAt(2) === DisplayList::OP_TRANSLATE
                && $list->argAt(2, 0) === 5.0 && $list->argAt(2, 1) === 6.0
                && $list->opAt(3) === DisplayList::OP_DRAW_PATH
                && $list->opAt(4) === DisplayList::OP_RESTORE,
            'op1=' . $list->opAt(1) . ' op4=' . $list->opAt(4),
        );
        check(
            'Transform · 补录的 save/restore 配平',
            $list->saveDepth() === 0,
            'saveDepth=' . $list->saveDepth(),
        );
    }

    public function testExtraRestoreStaysVisibleToBalanceCheck(): void
    {
        $list = new DisplayList();
        $canvas = new RecordingCanvas($list);

        $canvas->restore();

        check(
            'Transform · 多余的 restore 照录 OP_RESTORE（配平检查仍能响）',
            $list->count() === 1 && $list->opAt(0) === DisplayList::OP_RESTORE
                && $list->saveDepth() === -1,
            'count=' . $list->count() . ' saveDepth=' . $list->saveDepth(),
        );
    }

    public function testRasterAppliesScale(): void
    {
        $canvas = new RasterCanvas(120, 120, Color::white(), Scale::of(1.0));
        $canvas->transform(Matrix2D::scaling(2.0, 2.0));
        $canvas->drawRect(new Rect(10.0, 10.0, 20.0, 10.0), Paint::fill(Color::fromRgb(255, 0, 0)));

        // (10,10,20×10) 放大 2 倍 ⇒ (20,20,40×20)
        check('Transform · 缩放后落在 (25,25)', $canvas->pixelAt(25, 25)->toArgb() === self::red());
        check('Transform · 缩放后落在 (55,35)（右下角内侧）', $canvas->pixelAt(55, 35)->toArgb() === self::red());
        check('Transform · 原位置 (15,15) 已经空了', $canvas->pixelAt(15, 15)->toArgb() === self::white());
        check('Transform · 缩放后外沿 (65,45) 仍然白', $canvas->pixelAt(65, 45)->toArgb() === self::white());
    }

    public function testRasterRestoresTransformOnRestore(): void
    {
        $canvas = new RasterCanvas(120, 120, Color::white(), Scale::of(1.0));
        $canvas->drawRect(new Rect(0.0, 0.0, 6.0, 6.0), Paint::fill(Color::fromRgb(255, 0, 0)));

        $canvas->save();
        $canvas->transform(Matrix2D::translation(40.0, 40.0));
        $canvas->drawRect(new Rect(0.0, 0.0, 6.0, 6.0), Paint::fill(Color::fromRgb(255, 0, 0)));
        $canvas->restore();

        $canvas->drawRect(new Rect(0.0, 10.0, 6.0, 6.0), Paint::fill(Color::fromRgb(255, 0, 0)));

        check('Transform · 变换内画在 (42,42)', $canvas->pixelAt(42, 42)->toArgb() === self::red());
        check('Transform · 变换外仍画在原点附近 (2,2)', $canvas->pixelAt(2, 2)->toArgb() === self::red());
        check(
            'Transform · restore 之后不再带偏移（(2,12) 有、(42,12) 没有）',
            $canvas->pixelAt(2, 12)->toArgb() === self::red()
                && $canvas->pixelAt(42, 12)->toArgb() === self::white(),
        );
    }

    /**
     * 矩阵模式下 `translate()` 必须**折进矩阵**（`CTM · T`），不能累加偏移。
     *
     * ★ 这是本轮最容易写错的一条：`rotate(90); translate(10,0)` 的正确落点是
     *   `R(p + (10,0))`，而"累加 offset"的实现给出 `R(p) + (10,0)` —— 两者只在
     *   旋转为 0 时相同，所以不写这条判据就永远发现不了。
     */
    public function testTranslateAfterTransformComposesInside(): void
    {
        $canvas = new RasterCanvas(120, 120, Color::white(), Scale::of(1.0));
        $canvas->transform(Matrix2D::rotation(90.0));
        $canvas->translate(10.0, 0.0);

        // 局部 (0,0,4×4) 先平移 ⇒ (10,0,4×4)，再旋转 90° 绕原点 ⇒ x∈[-4,0), y∈[10,14)
        // ⇒ 这块画不出来（x<0）。换一个能落进画布的点来判：局部 (10,-40) 那块。
        $canvas->drawRect(new Rect(10.0, -40.0, 4.0, 4.0), Paint::fill(Color::fromRgb(255, 0, 0)));

        // 局部矩形先 +(10,0) ⇒ (20,-40,4×4)；旋转 90° ⇒ (x,y)=(0,20) 到 (40,24) 区域旋转
        // 手算：四角 (20,-40),(24,-40),(24,-36),(20,-36) ⇒ R90 ⇒ (40,20),(40,24),(36,24),(36,20)
        check(
            'Transform · rotate 之后再 translate 是「先平移再旋转」（落点 (38,22)）',
            $canvas->pixelAt(38, 22)->toArgb() === self::red(),
            'argb=' . \dechex($canvas->pixelAt(38, 22)->toArgb()),
        );
        check(
            'Transform · 反向位置（只旋转不平移会落在 (22,42) 附近）是空的',
            $canvas->pixelAt(22, 42)->toArgb() === self::white(),
            'argb=' . \dechex($canvas->pixelAt(22, 42)->toArgb()),
        );
    }

    public function testDegenerateTransformCollapses(): void
    {
        $canvas = new RasterCanvas(60, 60, Color::white(), Scale::of(1.0));
        $canvas->transform(Matrix2D::scaling(1.0, 0.0));
        $canvas->drawRect(new Rect(5.0, 5.0, 20.0, 20.0), Paint::fill(Color::fromRgb(255, 0, 0)));

        // 高被压成 0 ⇒ 一个像素都不该亮（"压成一条线"在像素网格上就是没有面积）
        $ink = 0;
        for ($y = 0; $y < 60; ++$y) {
            for ($x = 0; $x < 60; ++$x) {
                if ($canvas->pixelAt($x, $y)->toArgb() === self::red()) {
                    ++$ink;
                }
            }
        }

        check('Transform · 退化矩阵压成零高 ⇒ 零像素', $ink === 0, 'ink=' . $ink);
    }

    /**
     * 旋转在软光栅下**降级为外接矩形**：钉住"画的是 AABB"，不是旋转后的形状。
     *
     * 40×20 的矩形绕中心 (60,40) 转 45°：外接框半边 `(20+10)/√2 ≈ 21.21`，
     * 而形状上最远点距中心 `√(20²+10²) ≈ 22.36` ⇒ (78,58) 距中心 25.46，
     * 落在**外接框内**、旋转形状**外**。填红即证明画的是外接框。
     */
    public function testRasterRotationDegradesToAxisAlignedBounds(): void
    {
        $rect = new Rect(40.0, 30.0, 40.0, 20.0);
        $matrix = Matrix2D::rotationAround(45.0, 60.0, 40.0);
        $aabb = $matrix->applyRect($rect);
        check(
            'Transform · 45° 绕中心的外接框 ≈ 42.43²（(20+10)/√2 × 2）',
            \abs($aabb->width - 42.426) < 0.01 && \abs($aabb->height - 42.426) < 0.01,
            sprintf('%.3f×%.3f', $aabb->width, $aabb->height),
        );

        $canvas = new RasterCanvas(120, 120, Color::white(), Scale::of(1.0));
        $canvas->transform($matrix);
        $canvas->drawRect($rect, Paint::fill(Color::fromRgb(255, 0, 0)));

        check(
            'Transform · 旋转降级成外接框：(78,58) 在形状外、框内，被填红',
            $canvas->pixelAt(78, 58)->toArgb() === self::red(),
            'argb=' . dechex($canvas->pixelAt(78, 58)->toArgb()),
        );
        check(
            'Transform · 外接框之外不画：(85,65) 仍白',
            $canvas->pixelAt(85, 65)->toArgb() === self::white(),
        );
        check(
            'Transform · 中心照常填充：(60,40) 红',
            $canvas->pixelAt(60, 40)->toArgb() === self::red(),
        );

        $this->flushChecks();
    }

    /**
     * 斜切同样降级为外接框（与旋转共用 `toDevice()` 的 AABB 路径）。
     *
     * `x' = x + 0.5y` 把 (20,20,40×20) 的四角送到 x=30/70/80/40，AABB 为
     * (30,20,50×20)。(78,30) 逆变换回局部 x=63 > 右边界 60 ⇒ 形状外、框内，
     * 填红即证明画的是外接框。
     */
    public function testRasterSkewDegradesToAxisAlignedBounds(): void
    {
        $rect = new Rect(20.0, 20.0, 40.0, 20.0);
        $matrix = new Matrix2D(1.0, 0.0, 0.5, 1.0);
        $aabb = $matrix->applyRect($rect);
        check(
            'Transform · 斜切外接框 = (30,20,50×20)',
            $aabb->left === 30.0 && $aabb->top === 20.0
                && $aabb->width === 50.0 && $aabb->height === 20.0,
            sprintf('(%.0f,%.0f,%.0f×%.0f)', $aabb->left, $aabb->top, $aabb->width, $aabb->height),
        );

        $canvas = new RasterCanvas(120, 120, Color::white(), Scale::of(1.0));
        $canvas->transform($matrix);
        $canvas->drawRect($rect, Paint::fill(Color::fromRgb(255, 0, 0)));

        check(
            'Transform · 斜切降级成外接框：(78,30) 在形状外、框内，被填红',
            $canvas->pixelAt(78, 30)->toArgb() === self::red(),
            'argb=' . dechex($canvas->pixelAt(78, 30)->toArgb()),
        );
        check(
            'Transform · 外接框之外不画：(85,45) 仍白',
            $canvas->pixelAt(85, 45)->toArgb() === self::white(),
        );
        check(
            'Transform · 形状中心照常填充：(50,30) 红',
            $canvas->pixelAt(50, 30)->toArgb() === self::red(),
        );

        $this->flushChecks();
    }

    private static function red(): int
    {
        return Color::fromRgb(255, 0, 0)->toArgb();
    }

    private static function white(): int
    {
        return Color::white()->toArgb();
    }
}
