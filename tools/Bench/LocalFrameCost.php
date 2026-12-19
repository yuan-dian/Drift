<?php
declare(strict_types=1);

namespace Drift\Dev\Bench;

use Drift\Core\Pipeline;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Rect;
use Drift\Geometry\Size;
use Drift\Layout\RenderBox;
use Drift\Rendering\CanvasSurface;
use Drift\Rendering\Color;
use Drift\Rendering\CpuRenderDevice;
use Drift\Rendering\RasterCache;
use Drift\Rendering\RenderBackend;
use Drift\Rendering\SurfaceCanvas;
use Drift\Rendering\SurfacePresenter;
use Drift\Widget\Column;
use Drift\Widget\Element;
use Drift\Widget\Row;
use Drift\Widget\ScrollView;
use Drift\Widget\ScrollViewState;
use Drift\Widget\SizedBox;
use Drift\Widget\StatefulElement;
use Drift\Widget\Widget;

/**
 * 局部更新帧成本量具：同一棵内容树（色块网格 + 可滚动列表）下四种帧形态对照。
 *
 * 口径（每档独立应用与设备，避免缓存串档）：
 *  · `full`   —— 每帧整帧损伤（`markNeedsPaint()`），全屏清屏 + 整棵重放（基准）；
 *  · `damage` —— 单盒 1px 合成位移，损伤区只有该盒外接框；
 *  · `layer`  —— 重绘边界整块平移动画（不透明度动画的合成成本被软光栅逐像素混合
 *                主导，会盖住缓存收益），第二帧起命中层内容光栅缓存只合成位图；
 *  · `scroll` —— 滚动帧：内容边界位图命中缓存，只清/贴视口损伤区。
 *
 * 主数逐帧采样取中位（`Samples`），并印出损伤面积占比、重录/重排计数与缓存命中，
 * 用来区分「真的省了」与「量到的是噪声」。`--check` 只判确定性不变量，不判墙钟。
 *
 * @internal 量具专用，不进公共 API
 */
final class LocalFrameCost
{
    public const int WIDTH = 800;
    public const int HEIGHT = 600;
    public const int DEFAULT_FRAMES = 20;
    public const int DEFAULT_ROWS = 10;
    public const int DEFAULT_COLS = 12;
    private const int CELL_W = 48;
    private const int CELL_H = 32;
    private const int SCROLL_ROWS = 24;
    private const int SCROLL_STEP = 30;

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function measure(
        int $frames = self::DEFAULT_FRAMES,
        int $rows = self::DEFAULT_ROWS,
        int $cols = self::DEFAULT_COLS,
    ): array {
        $out = [
            'full' => self::full($frames, $rows, $cols),
            'damage' => self::damage($frames, $rows, $cols),
            'layer' => self::layer($frames, $rows, $cols),
            'scroll' => self::scroll($frames, $rows, $cols),
        ];
        $refUs = (float) $out['full']['medianUs'];
        foreach ($out as $name => $row) {
            $out[$name]['baseline'] = 'full';
            $out[$name]['vsBasePct'] = $refUs > 0.0
                ? \round((float) $row['medianUs'] / $refUs * 100.0, 1)
                : 0.0;
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function full(int $frames, int $rows, int $cols): array
    {
        [$app, $surface, $presenter, $tight, $pipeline] = self::session(
            static fn(): Widget => self::gridRoot($rows, $cols, false),
        );

        return self::sample(
            $app,
            $surface,
            $presenter,
            $tight,
            $pipeline,
            static function (int $tick) use ($pipeline): void {
                $pipeline->markNeedsPaint();
            },
            4,
            $frames,
            1,
        );
    }

    /** @return array<string, mixed> */
    private static function damage(int $frames, int $rows, int $cols): array
    {
        [$app, $surface, $presenter, $tight, $pipeline] = self::session(
            static fn(): Widget => self::gridRoot($rows, $cols, false),
        );
        $box = self::findLeafBox($app->root(), (float) self::CELL_W, (float) self::CELL_H);
        // 非恒等起手：之后只在非恒等 ↔ 非恒等之间切，外层命令流形状不变
        if ($box !== null) {
            $box->setCompose(1.0, 1.0, 0.0);
            $app->frame(16.0, $tight);
        }

        return self::sample(
            $app,
            $surface,
            $presenter,
            $tight,
            $pipeline,
            static function (int $tick) use ($box): void {
                if ($box !== null) {
                    $box->setCompose(1.0, $tick % 2 === 0 ? 1.0 : 2.0, 0.0);
                }
            },
            4,
            $frames,
            2,
        );
    }

    /** @return array<string, mixed> */
    private static function layer(int $frames, int $rows, int $cols): array
    {
        [$app, $surface, $presenter, $tight, $pipeline] = self::session(
            static fn(): Widget => self::gridRoot($rows, $cols, true),
        );
        $box = $app->root()?->childAt(0)?->effectiveBox();

        return self::sample(
            $app,
            $surface,
            $presenter,
            $tight,
            $pipeline,
            static function (int $tick) use ($box): void {
                if ($box !== null) {
                    // 平移 1/2px 交替：非恒等↔非恒等，只改层字段 + 登记新旧外接框
                    $box->setCompose(1.0, $tick % 2 === 0 ? 1.0 : 2.0, 0.0);
                }
            },
            8,
            $frames,
            1,
        );
    }

    /** @return array<string, mixed> */
    private static function scroll(int $frames, int $rows, int $cols): array
    {
        [$app, $surface, $presenter, $tight, $pipeline] = self::session(
            static fn(): Widget => self::gridRoot($rows, $cols, false),
        );
        $state = self::findScrollState($app->root());

        return self::sample(
            $app,
            $surface,
            $presenter,
            $tight,
            $pipeline,
            static function (int $tick) use ($state): void {
                if ($state !== null) {
                    // 三角波：+30 / +30 / -30 / -30 循环，偏移每帧变且不触界
                    $state->scrollBy($tick % 4 < 2 ? (float) self::SCROLL_STEP : -(float) self::SCROLL_STEP);
                }
            },
            8,
            $frames,
            1,
        );
    }

    /**
     * @param \Closure(int): void $drive 计时外执行（模拟输入 / 动画 tick 对帧的写入）
     *
     * @return array<string, mixed>
     */
    private static function sample(
        FrameTaxApp $app,
        CanvasSurface $surface,
        LocalFramePresenter $presenter,
        BoxConstraints $tight,
        Pipeline $pipeline,
        \Closure $drive,
        int $warm,
        int $frames,
        int $tick,
    ): array {
        for ($i = 0; $i < $warm; $i++) {
            $drive($tick);
            $app->frame($tick * 16.0, $tight);
            $tick++;
        }

        $cache = self::cacheOf($surface);
        $presenter->reset();
        $paintRun0 = $pipeline->paintRunCount();
        $paint0 = $pipeline->paintCount();
        $replay0 = $pipeline->replayCount();
        $layout0 = $pipeline->layoutCount();
        $hits0 = $cache?->hits() ?? 0;
        $misses0 = $cache?->misses() ?? 0;

        $us = [];
        for ($i = 0; $i < $frames; $i++) {
            $drive($tick);
            $t = \hrtime(true);
            $app->frame($tick * 16.0, $tight);
            $us[] = (\hrtime(true) - $t) / 1000.0;
            $tick++;
        }
        $samples = Samples::of($us);
        $cache = self::cacheOf($surface);

        return [
            'medianUs' => \round($samples->median, 1),
            'minUs' => \round($samples->min, 1),
            'maxUs' => \round($samples->max, 1),
            'spread' => \round($samples->spread(), 2),
            'damagePct' => \round($presenter->damageMean() * 100.0, 1),
            'damageMaxPct' => \round($presenter->damageMax() * 100.0, 1),
            'paintRuns' => $pipeline->paintRunCount() - $paintRun0,
            'paint' => $pipeline->paintCount() - $paint0,
            'replay' => $pipeline->replayCount() - $replay0,
            'layout' => $pipeline->layoutCount() - $layout0,
            'hits' => ($cache?->hits() ?? 0) - $hits0,
            'misses' => ($cache?->misses() ?? 0) - $misses0,
            'tiles' => $cache?->count() ?? 0,
            'bytes' => $cache?->bytes() ?? 0,
        ];
    }

    /**
     * @return array{0: FrameTaxApp, 1: CanvasSurface, 2: LocalFramePresenter, 3: BoxConstraints, 4: Pipeline}
     */
    private static function session(\Closure $rootFactory): array
    {
        $app = new FrameTaxApp($rootFactory);
        $presenter = new LocalFramePresenter();
        $surface = new CanvasSurface(1, RenderBackend::Soft, $presenter);
        $surface->resize(self::WIDTH, self::HEIGHT, 1.0);
        $tight = BoxConstraints::tight(new Size((float) self::WIDTH, (float) self::HEIGHT));
        $app->attach($surface, $tight);

        return [$app, $surface, $presenter, $tight, Pipeline::current()];
    }

    private static function cacheOf(CanvasSurface $surface): ?RasterCache
    {
        $device = $surface->device();

        return $device instanceof CpuRenderDevice ? $device->rasterCache() : null;
    }

    private static function gridRoot(int $rows, int $cols, bool $boundary): Widget
    {
        $rowWidgets = [];
        for ($r = 0; $r < $rows; $r++) {
            $cells = [];
            for ($c = 0; $c < $cols; $c++) {
                $shade = (($r * 37 + $c * 53) % 180) + 40;
                $cells[] = SizedBox::make()
                    ->size((float) self::CELL_W, (float) self::CELL_H)
                    ->background(Color::fromRgb($shade, ($shade + 40) % 256, ($shade + 80) % 256));
            }
            $rowWidgets[] = Row::make()->children($cells);
        }
        $grid = Column::make()->children($rowWidgets);
        if ($boundary) {
            $grid = $grid->repaintBoundary(true);
        }
        $scrollRows = [];
        for ($i = 0; $i < self::SCROLL_ROWS; $i++) {
            $shade = (($i * 29) % 180) + 40;
            $scrollRows[] = SizedBox::make()
                ->size(300.0, 30.0)
                ->background(Color::fromRgb($shade, ($shade + 60) % 256, ($shade + 120) % 256));
        }

        return Column::make()->children([
            $grid,
            SizedBox::make(ScrollView::make(Column::make()->children($scrollRows)))->size(300.0, 200.0),
        ]);
    }

    private static function findLeafBox(?Element $e, float $w, float $h): ?RenderBox
    {
        if ($e === null) {
            return null;
        }
        $box = $e->effectiveBox();
        if ($box instanceof RenderBox && $e->childCount() === 0) {
            $size = $box->size();
            if ($size !== null && $size->width === $w && $size->height === $h) {
                return $box;
            }
        }
        for ($i = 0; $i < $e->childCount(); $i++) {
            $found = self::findLeafBox($e->childAt($i), $w, $h);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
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
}

/** @internal 只记损伤面积占比，不读像素（读像素会盖住帧成本） */
final class LocalFramePresenter implements SurfacePresenter
{
    /** @var list<float> */
    private array $damage = [];

    public function present(
        int $windowHandle,
        SurfaceCanvas $canvas,
        int $width,
        int $height,
        ?Rect $damage = null,
    ): void {
        $area = \max(1, $width * $height);
        $this->damage[] = $damage === null
            ? 1.0
            : \max(0.0, $damage->width * $damage->height) / $area;
    }

    public function reset(): void
    {
        $this->damage = [];
    }

    public function damageMean(): float
    {
        $n = \count($this->damage);
        if ($n === 0) {
            return 0.0;
        }

        return \array_sum($this->damage) / $n;
    }

    public function damageMax(): float
    {
        return $this->damage === [] ? 0.0 : \max($this->damage);
    }
}
