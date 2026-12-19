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
use Drift\Rendering\CpuRenderDevice;
use Drift\Rendering\RasterCanvas;
use Drift\Rendering\RenderBackend;
use Drift\Rendering\SurfaceCanvas;
use Drift\Rendering\SurfacePresenter;
use Drift\Widget\Column;
use Drift\Widget\Element;
use Drift\Widget\ScrollView;
use Drift\Widget\ScrollViewState;
use Drift\Widget\SizedBox;
use Drift\Widget\StatefulElement;
use Drift\Widget\Widget;

/**
 * 层内容光栅缓存贯通帧循环：透明度动画 / 滚动帧只按位图合成，不重放命令、不重光栅。
 *
 * ★ 两侧判据：只验 `hits` 涨会奖励"命中却照样重放"（位图缓存白做）；
 *   只验像素会放过"根本没用缓存"（回到每帧重光栅）。
 */
final class RetainedLayerRasterTest extends SmokeTestCase
{
    private const int W = 200;

    public function testOpacityAnimationHitsRasterCacheWithExactPixels(): void
    {
        $presenter = new LayerRasterCapturePresenter();
        $surface = new CanvasSurface(31, RenderBackend::Soft, $presenter);
        $surface->resize(self::W, self::W, 1.0);
        $app = new FrameTaxApp(static fn(): Widget => Column::make()->children([
            Column::make()->children([
                SizedBox::make()->size(40.0, 40.0)->background(Color::fromRgb(10, 200, 30)),
            ])->repaintBoundary(true),
        ]));
        $tight = BoxConstraints::tight(new Size((float) self::W, (float) self::W));
        $app->attach($surface, $tight);
        $app->frame(0.0, $tight);

        $box = $app->root()?->childAt(0)?->effectiveBox();
        check('层光栅缓存 · 找到边界盒', $box !== null);
        if ($box === null) {
            return;
        }
        $device = $surface->device();
        check('层光栅缓存 · 设备持光栅缓存（CPU 档）', $device instanceof CpuRenderDevice);
        if (!$device instanceof CpuRenderDevice) {
            return;
        }
        $cache = $device->rasterCache();
        $cache->resetStats();
        $pipeline = Pipeline::current();
        $paintBefore = $pipeline->paintCount();

        // 帧 1（首次合成）：只登记，直画；帧 2：光栅成位图；帧 3：命中位图
        $box->setCompose(0.8);
        $app->frame(16.0, $tight);
        $box->setCompose(0.6);
        $app->frame(32.0, $tight);
        $tiles = $cache->count();
        $box->setCompose(0.4);
        $app->frame(48.0, $tight);

        check(
            '层光栅缓存 · 透明度动画第二帧起位图进缓存',
            $tiles === 1,
            'tiles=' . $tiles . ' misses=' . $cache->misses(),
        );
        check(
            '层光栅缓存 · 后续动画帧命中位图（不重光栅）',
            $cache->hits() >= 1,
            'hits=' . $cache->hits() . ' misses=' . $cache->misses(),
        );
        check(
            '层光栅缓存 · 动画帧不重录边界（paintCount 不涨）',
            $pipeline->paintCount() === $paintBefore,
            'delta=' . ($pipeline->paintCount() - $paintBefore),
        );

        // 期望 = 同一棵当前树在裸画布上直画（无缓存，逐条回放）
        $fresh = new RasterCanvas(self::W, self::W, Color::white(), Scale::of(1.0));
        $box->paintComposed($fresh);
        $actual = $presenter->rgbaAt($presenter->count() - 1);
        check(
            '层光栅缓存 · 缓存帧像素与裸画布直画逐字节相同',
            $actual === $fresh->toRgba(),
            $this->firstDiff($actual, $fresh->toRgba()),
        );

        $this->flushChecks();
    }

    public function testScrollFrameHitsRasterCacheForBoundaryContent(): void
    {
        $presenter = new LayerRasterCapturePresenter();
        $surface = new CanvasSurface(32, RenderBackend::Soft, $presenter);
        $surface->resize(300, 300, 1.0);

        $app = new FrameTaxApp(static function (): Widget {
            $rows = [];
            for ($i = 0; $i < 20; $i++) {
                $rows[] = SizedBox::make()->size(200.0, 40.0)->background(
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
        $device = $surface->device();
        check('层光栅缓存 · 找到 ScrollViewState 与设备', $state !== null && $device instanceof CpuRenderDevice);
        if ($state === null || !$device instanceof CpuRenderDevice) {
            return;
        }
        $cache = $device->rasterCache();
        $cache->resetStats();

        // 滚三帧（整数偏移）：内容边界位图第二次起进缓存，第三帧命中
        $state->scrollBy(40.0);
        $app->frame(16.0, $tight);
        $state->scrollBy(40.0);
        $app->frame(32.0, $tight);
        $tiles = $cache->count();
        $state->scrollBy(40.0);
        $app->frame(48.0, $tight);

        check(
            '层光栅缓存 · 滚动内容边界位图进缓存',
            $tiles >= 1,
            'tiles=' . $tiles . ' misses=' . $cache->misses(),
        );
        check(
            '层光栅缓存 · 滚动帧命中位图（不重放内容命令）',
            $cache->hits() >= 1,
            'hits=' . $cache->hits(),
        );

        $rootBox = $app->root()?->effectiveBox();
        if ($rootBox !== null) {
            $fresh = new RasterCanvas(300, 300, Color::white(), Scale::of(1.0));
            $rootBox->paintComposed($fresh);
            $actual = $presenter->rgbaAt($presenter->count() - 1);
            check(
                '层光栅缓存 · 滚动缓存帧像素与裸画布直画逐字节相同',
                $actual === $fresh->toRgba(),
                $this->firstDiff($actual, $fresh->toRgba()),
            );
        }

        $this->flushChecks();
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

/** @internal 记录每帧 RGBA 与损伤矩形 */
final class LayerRasterCapturePresenter implements SurfacePresenter
{
    /** @var list<array{rgba: string, damage: ?Rect}> */
    private array $frames = [];

    public function present(int $windowHandle, SurfaceCanvas $canvas, int $width, int $height, ?Rect $damage = null): void
    {
        $this->frames[] = ['rgba' => $canvas->toRgba(), 'damage' => $damage];
    }

    public function count(): int
    {
        return \count($this->frames);
    }

    public function rgbaAt(int $index): string
    {
        return $this->frames[$index]['rgba'] ?? '';
    }
}
