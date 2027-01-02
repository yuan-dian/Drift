<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Rendering;

use Drift\Core\Pipeline;
use Drift\Dev\Bench\FrameTaxApp;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Rect;
use Drift\Geometry\Scale;
use Drift\Geometry\Size;
use Drift\Rendering\CanvasSurface;
use Drift\Rendering\Color;
use Drift\Rendering\RasterCanvas;
use Drift\Rendering\RenderBackend;
use Drift\Rendering\SurfaceCanvas;
use Drift\Rendering\SurfacePresenter;
use Drift\Widget\BackdropFilter;
use Drift\Widget\Column;
use Drift\Widget\Element;
use Drift\Widget\Opacity;
use Drift\Widget\ScrollView;
use Drift\Widget\ScrollViewState;
use Drift\Widget\SizedBox;
use Drift\Widget\StatefulElement;
use Drift\Widget\Widget;

/**
 * 损伤区贯通帧循环：局部帧像素与全量重绘逐字节相同，动画/滚动复用层缓存。
 *
 * ★ 判据必须两侧都有：
 *   - 只验"局部帧出现"会奖励"清了损伤却没重放对"（画面缺块）；
 *   - 只验"像素一致"会奖励"永远整帧重画"（局部帧根本没发生）。
 */
final class DamageFrameTest extends SmokeTestCase
{
    private const int W = 200;

    public function testPartialFramePixelsMatchFullRedraw(): void
    {
        $presenter = new FrameCapturePresenter();
        $surface = new CanvasSurface(21, RenderBackend::Soft, $presenter);
        $surface->resize(self::W, self::W, 1.0);
        $app = new FrameTaxApp(static fn(): Widget => Column::make()->children([
            SizedBox::make()->size(40.0, 40.0)->background(Color::fromRgb(255, 0, 0)),
            SizedBox::make()->size(40.0, 40.0)->background(Color::fromRgb(0, 0, 255)),
        ]));
        $tight = BoxConstraints::tight(new Size((float) self::W, (float) self::W));
        $app->attach($surface, $tight);
        $app->frame(0.0, $tight);

        check('损伤帧 · 首帧整帧呈现（damage=null）', $presenter->damageAt(0) === null && $presenter->count() === 1);
        $firstRegion = $app->pipeline()->lastPaintRegion();
        check('损伤帧 · Pipeline 记录首帧整帧损伤', $firstRegion !== null && $firstRegion->isFull(), $firstRegion === null ? 'null' : 'not full');
        check(
            '损伤帧 · 首帧整帧原因是 first',
            $app->pipeline()->lastPaintFullReason() === Pipeline::FULL_FIRST,
            (string) $app->pipeline()->lastPaintFullReason(),
        );

        $rootBox = $app->root()?->effectiveBox();
        $firstBox = $app->root()?->childAt(0)?->effectiveBox();
        check('损伤帧 · 找到首个色块盒', $rootBox !== null && $firstBox !== null);
        if ($rootBox === null || $firstBox === null) {
            return;
        }

        // 纯合成平移：不重建、不重排，只登记新旧两个窗口矩形
        $firstBox->setCompose(1.0, 80.0, 0.0);
        $app->frame(16.0, $tight);

        $damage = $presenter->damageAt(1);
        $lastRegion = $app->pipeline()->lastPaintRegion();
        check(
            '损伤帧 · Pipeline 记录与呈现同源的局部损伤区',
            $lastRegion !== null && !$lastRegion->isFull() && $lastRegion->rects !== [],
            $lastRegion === null ? 'null' : ($lastRegion->isFull() ? 'full' : 'rects=' . \count($lastRegion->rects)),
        );
        check(
            '损伤帧 · 局部帧清掉整帧原因（不残留上一帧的 first）',
            $app->pipeline()->lastPaintFullReason() === null,
            (string) $app->pipeline()->lastPaintFullReason(),
        );
        check(
            '损伤帧 · 合成平移只报局部损伤（不是整帧）',
            $damage !== null && $damage->width < self::W && $damage->height < self::W,
            $damage === null ? 'null' : \sprintf('%g×%g', $damage->width, $damage->height),
        );

        // 期望 = 同一棵当前树在全新画布上整帧重画
        $fresh = new RasterCanvas(self::W, self::W, Color::white(), Scale::of(1.0));
        $rootBox->paintComposed($fresh);
        $expected = $fresh->toRgba();
        $actual = $presenter->rgbaAt(1);
        check('损伤帧 · 局部帧像素与全量重绘逐字节相同', $actual === $expected, $this->firstDiff($actual, $expected));

        // 再滚一帧（同一状态、同一次平移不重复登记）也应保持逐字节一致
        $app->frame(32.0, $tight);
        $actual2 = $presenter->rgbaAt($presenter->count() - 1);
        check('损伤帧 · 多帧后像素仍与全量重绘一致', $actual2 === $expected, $this->firstDiff($actual2, $expected));
    }

    public function testComposeAnimationReplaysCachedBoundaryWithoutRepaint(): void
    {
        $presenter = new FrameCapturePresenter();
        $surface = new CanvasSurface(22, RenderBackend::Soft, $presenter);
        $surface->resize(self::W, self::W, 1.0);
        $app = new FrameTaxApp(static fn(): Widget => Column::make()->children([
            Column::make()->children([
                Column::make()->children([
                    SizedBox::make()->size(20.0, 20.0)->background(Color::fromRgb(10, 200, 30)),
                ])->repaintBoundary(true),
            ]),
            SizedBox::make()->size(20.0, 20.0)->background(Color::fromRgb(0, 0, 255)),
        ]));
        $tight = BoxConstraints::tight(new Size((float) self::W, (float) self::W));
        $app->attach($surface, $tight);
        $app->frame(0.0, $tight);

        $outer = $app->root()?->childAt(0)?->effectiveBox();
        check('损伤帧 · 找到外层容器盒', $outer !== null);
        if ($outer === null) {
            return;
        }

        $pipeline = $app->pipeline();
        $paintBefore = $pipeline->paintCount();
        $replayBefore = $pipeline->replayCount();
        $runBefore = $pipeline->paintRunCount();

        $outer->setCompose(1.0, 30.0, 0.0);
        $app->frame(16.0, $tight);

        check(
            '损伤帧 · 合成动画不重录重绘边界（paintCount 不涨）',
            $pipeline->paintCount() === $paintBefore,
            'delta=' . ($pipeline->paintCount() - $paintBefore),
        );
        check(
            '损伤帧 · 边界命中层缓存（replayCount 上涨）',
            $pipeline->replayCount() > $replayBefore,
            'delta=' . ($pipeline->replayCount() - $replayBefore),
        );
        check(
            '损伤帧 · 动画帧仍真的画了（paintRunCount +1）',
            $pipeline->paintRunCount() === $runBefore + 1,
            'delta=' . ($pipeline->paintRunCount() - $runBefore),
        );
        check(
            '损伤帧 · 动画帧仍是局部损伤',
            $presenter->damageAt(1) !== null && $presenter->damageAt(1)->width < self::W,
            $presenter->damageAt(1) === null ? 'null' : \sprintf('%g×%g', $presenter->damageAt(1)->width, $presenter->damageAt(1)->height),
        );
    }

    public function testScrollReplaysContentWithoutRepaintAndKeepsDamageInViewport(): void
    {
        $presenter = new FrameCapturePresenter();
        $surface = new CanvasSurface(23, RenderBackend::Soft, $presenter);
        $surface->resize(300, 300, 1.0);

        $app = new FrameTaxApp(static function (): Widget {
            $rows = [];
            for ($i = 0; $i < 20; $i++) {
                $rows[] = SizedBox::make()->height(40.0)->background(
                    $i % 2 === 0 ? Color::fromRgb(240, 240, 240) : Color::fromRgb(200, 200, 200)
                );
            }

            return Column::make()->children([
                SizedBox::make(ScrollView::make(Column::make()->children($rows)))->size(200.0, 150.0),
            ]);
        });
        $tight = BoxConstraints::tight(new Size(300.0, 300.0));
        $app->attach($surface, $tight);
        $app->frame(0.0, $tight);

        $state = self::findScrollState($app->root());
        check('损伤帧 · 找到 ScrollViewState', $state !== null);
        if ($state === null) {
            return;
        }

        $pipeline = $app->pipeline();
        $paintBefore = $pipeline->paintCount();
        $replayBefore = $pipeline->replayCount();

        $state->scrollBy(40.0);
        $app->frame(16.0, $tight);

        check(
            '损伤帧 · 滚动不重绘内容（paintCount 不涨）',
            $pipeline->paintCount() === $paintBefore,
            'delta=' . ($pipeline->paintCount() - $paintBefore),
        );
        check(
            '损伤帧 · 滚动重放内容层缓存（replayCount 上涨）',
            $pipeline->replayCount() > $replayBefore,
            'delta=' . ($pipeline->replayCount() - $replayBefore),
        );
        $damage = $presenter->damageAt(1);
        check(
            '损伤帧 · 滚动损伤被视口裁剪（视口 200×150 + 1px 外扩）',
            $damage !== null && $damage->width <= 202.0 && $damage->height <= 152.0,
            $damage === null ? 'null' : \sprintf('%g×%g @%g,%g', $damage->width, $damage->height, $damage->left, $damage->top),
        );
    }

    /**
     * 背景模糊会采样已画像素 ⇒ 局部损伤帧必须退化为整帧，且原因可查（`backdrop-blur`）。
     *
     * ★ 判据要有"本来能局部"的对照：这一帧只平移旁边的色块（不重建 / 不重排），
     *   若没有背景模糊它就是局部帧 —— 「退整帧 + 原因 backdrop-blur」不是假绿。
     */
    /**
     * 与背景模糊无关的合成层（`setCompose` 平移 → `OP_DRAW_LAYER`）不该把带模糊的
     * 局部帧拖回整帧：`backdropRects()` 跳过不含模糊的层，损伤仍只并入模糊矩形。
     */
    public function testBackdropBlurWithUnrelatedComposeLayerStaysLocal(): void
    {
        $presenter = new FrameCapturePresenter();
        $surface = new CanvasSurface(23, RenderBackend::Soft, $presenter);
        $surface->resize(self::W, self::W, 1.0);
        $app = new FrameTaxApp(static fn(): Widget => Column::make()->children([
            BackdropFilter::make(
                SizedBox::make()->size(80.0, 60.0)->background(Color::fromRgb(200, 200, 200))
            ),
            SizedBox::make()->size(40.0, 40.0)->background(Color::fromRgb(255, 0, 0)),
        ]));
        $tight = BoxConstraints::tight(new Size((float) self::W, (float) self::W));
        $app->attach($surface, $tight);
        $app->frame(0.0, $tight);

        $pipeline = $app->pipeline();
        check(
            '损伤帧 · 首帧整帧原因是 first',
            $pipeline->lastPaintFullReason() === Pipeline::FULL_FIRST,
            (string) $pipeline->lastPaintFullReason(),
        );

        // 只动旁边的色块（不重建、不重排 ⇒ 损伤只有一小块）；setCompose 平移会生成
        // 一个与模糊无关的合成层，它不该触发整帧退化
        $sibling = $app->root()?->childAt(1)?->effectiveBox();
        check('损伤帧 · 找到背景模糊旁的色块盒', $sibling !== null);
        if ($sibling === null) {
            return;
        }
        $sibling->setCompose(1.0, 10.0, 0.0);
        $app->frame(16.0, $tight);

        $region = $pipeline->lastPaintRegion();
        $right = -1.0;
        if ($region !== null) {
            foreach ($region->rects as $r) {
                $right = \max($right, $r->right());
            }
        }
        check(
            '损伤帧 · 无关合成层不触发整帧，模糊局部化仍生效',
            $pipeline->lastPaintFullReason() === null
                && $region !== null && !$region->isFull() && $right >= 117.0,
            \sprintf(
                'reason=%s full=%s right=%g',
                (string) $pipeline->lastPaintFullReason(),
                $region?->isFull() ? 'y' : 'n',
                $right,
            ),
        );

        $rootBox = $app->root()?->effectiveBox();
        check('损伤帧 · 背景模糊场景根盒存在', $rootBox !== null);
        if ($rootBox !== null) {
            $fresh = new RasterCanvas(self::W, self::W, Color::white(), Scale::of(1.0));
            $rootBox->paintComposed($fresh);
            check(
                '损伤帧 · 无关合成层下背景模糊局部帧像素与全量重绘逐字节相同',
                $presenter->rgbaAt($presenter->count() - 1) === $fresh->toRgba(),
                $this->firstDiff($presenter->rgbaAt($presenter->count() - 1), $fresh->toRgba()),
            );
        }
    }

    /**
     * 模糊在可展开的合成层（`Opacity` → 画面层）里仍能按层变换折算，保持局部帧。
     */
    public function testBackdropBlurInsideOpacityLayerStillLocalizes(): void
    {
        $presenter = new FrameCapturePresenter();
        $surface = new CanvasSurface(25, RenderBackend::Soft, $presenter);
        $surface->resize(self::W, self::W, 1.0);
        $app = new FrameTaxApp(static fn(): Widget => Column::make()->children([
            SizedBox::make()->size(40.0, 40.0)->background(Color::fromRgb(255, 0, 0)),
            Opacity::make(0.5, BackdropFilter::make(
                SizedBox::make()->size(80.0, 60.0)->background(Color::fromRgb(200, 200, 200))
            )->sigma(4.0)),
        ]));
        $tight = BoxConstraints::tight(new Size((float) self::W, (float) self::W));
        $app->attach($surface, $tight);
        $app->frame(0.0, $tight);

        $pipeline = $app->pipeline();
        $pipeline->noteDamage(new Rect(2.0, 45.0, 10.0, 10.0));
        $pipeline->bumpPaintEpoch();
        $app->frame(16.0, $tight);

        $region = $pipeline->lastPaintRegion();
        $right = -1.0;
        if ($region !== null) {
            foreach ($region->rects as $r) {
                $right = \max($right, $r->right());
            }
        }
        check(
            '损伤帧 · 模糊在合成层（Opacity）内仍展开为局部帧',
            $pipeline->lastPaintFullReason() === null
                && $region !== null && !$region->isFull() && $right >= 90.0,
            \sprintf(
                'reason=%s full=%s right=%g',
                (string) $pipeline->lastPaintFullReason(),
                $region?->isFull() ? 'y' : 'n',
                $right,
            ),
        );

        $rootBox = $app->root()?->effectiveBox();
        check('损伤帧 · 合成层内模糊场景根盒存在', $rootBox !== null);
        if ($rootBox !== null) {
            $fresh = new RasterCanvas(self::W, self::W, Color::white(), Scale::of(1.0));
            $rootBox->paintComposed($fresh);
            check(
                '损伤帧 · 合成层内背景模糊局部帧像素与全量重绘逐字节相同',
                $presenter->rgbaAt($presenter->count() - 1) === $fresh->toRgba(),
                $this->firstDiff($presenter->rgbaAt($presenter->count() - 1), $fresh->toRgba()),
            );
        }
    }

    /**
     * 背景模糊只在损伤碰到它的采样区时才并入矩形（不再一律退整帧）。
     *
     * ★ 两侧判据：碰不到 ⇒ 保持局部且不扩张；碰到 ⇒ 并入模糊矩形 + 3σ 光晕，
     *   仍是局部帧，且像素与全量重绘逐字节一致。
     */
    public function testBackdropDamageExpandsToItsBoundsInsteadOfFullFrame(): void
    {
        $presenter = new FrameCapturePresenter();
        $surface = new CanvasSurface(24, RenderBackend::Soft, $presenter);
        $surface->resize(self::W, self::W, 1.0);
        $app = new FrameTaxApp(static fn(): Widget => Column::make()->children([
            SizedBox::make()->size(40.0, 40.0)->background(Color::fromRgb(255, 0, 0)),
            BackdropFilter::make(
                SizedBox::make()->size(80.0, 60.0)->background(Color::fromRgb(200, 200, 200))
            )->sigma(4.0),
        ]));
        $tight = BoxConstraints::tight(new Size((float) self::W, (float) self::W));
        $app->attach($surface, $tight);
        $app->frame(0.0, $tight);

        $pipeline = $app->pipeline();
        $pipeline->noteDamage(new Rect(2.0, 2.0, 20.0, 20.0));
        $pipeline->bumpPaintEpoch();
        $app->frame(16.0, $tight);
        $far = $pipeline->lastPaintRegion();
        $farRight = -1.0;
        if ($far !== null) {
            foreach ($far->rects as $r) {
                $farRight = \max($farRight, $r->right());
            }
        }
        check(
            '损伤帧 · 不碰背景模糊的局部损伤不扩张',
            $pipeline->lastPaintFullReason() === null && $far !== null
                && !$far->isFull() && $farRight <= 25.0,
            \sprintf('reason=%s full=%s right=%g', $pipeline->lastPaintFullReason(), $far?->isFull() ? 'y' : 'n', $farRight),
        );

        $pipeline->noteDamage(new Rect(2.0, 45.0, 10.0, 10.0));
        $pipeline->bumpPaintEpoch();
        $app->frame(32.0, $tight);
        $near = $pipeline->lastPaintRegion();
        $nearRight = -1.0;
        if ($near !== null) {
            foreach ($near->rects as $r) {
                $nearRight = \max($nearRight, $r->right());
            }
        }
        check(
            '损伤帧 · 碰到背景模糊时并入矩形+光晕且仍为局部帧',
            $pipeline->lastPaintFullReason() === null && $near !== null
                && !$near->isFull() && $nearRight >= 90.0,
            \sprintf('reason=%s full=%s right=%g', $pipeline->lastPaintFullReason(), $near?->isFull() ? 'y' : 'n', $nearRight),
        );

        $rootBox = $app->root()?->effectiveBox();
        check('损伤帧 · 背景模糊场景根盒存在', $rootBox !== null);
        if ($rootBox !== null) {
            $fresh = new RasterCanvas(self::W, self::W, Color::white(), Scale::of(1.0));
            $rootBox->paintComposed($fresh);
            check(
                '损伤帧 · 背景模糊局部帧像素与全量重绘逐字节相同',
                $presenter->rgbaAt($presenter->count() - 1) === $fresh->toRgba(),
                $this->firstDiff($presenter->rgbaAt($presenter->count() - 1), $fresh->toRgba()),
            );
        }
    }

    private static function findScrollState(?Element $e): ?ScrollViewState
    {
        if ($e === null) {
            return null;
        }
        if ($e instanceof StatefulElement && $e->state() instanceof ScrollViewState) {
            return $e->state();
        }
        for ($i = 0; $i < $e->childCount(); $i++) {
            $found = self::findScrollState($e->childAt($i));
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    private function firstDiff(string $a, string $b): string
    {
        if ($a === $b) {
            return 'equal';
        }
        $n = \min(\strlen($a), \strlen($b));
        for ($i = 0; $i < $n; $i++) {
            if ($a[$i] !== $b[$i]) {
                return \sprintf('len %d/%d, first diff at byte %d (%d vs %d)', \strlen($a), \strlen($b), $i, \ord($a[$i]), \ord($b[$i]));
            }
        }

        return \sprintf('len %d/%d, prefix equal', \strlen($a), \strlen($b));
    }
}

/** @internal 记录每帧像素与损伤矩形 */
final class FrameCapturePresenter implements SurfacePresenter
{
    /** @var list<array{rgba: string, damage: ?Rect, canvas: SurfaceCanvas}> */
    private array $frames = [];

    public function present(int $windowHandle, SurfaceCanvas $canvas, int $width, int $height, ?Rect $damage = null): void
    {
        $this->frames[] = ['rgba' => $canvas->toRgba(), 'damage' => $damage, 'canvas' => $canvas];
    }

    public function count(): int
    {
        return \count($this->frames);
    }

    public function damageAt(int $index): ?Rect
    {
        return $this->frames[$index]['damage'] ?? null;
    }

    public function rgbaAt(int $index): string
    {
        return $this->frames[$index]['rgba'] ?? '';
    }
}
