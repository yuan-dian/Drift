<?php
declare(strict_types=1);

namespace Drift\Dev\Golden;

use Drift\Geometry\DamageRegion;
use Drift\Geometry\Scale;
use Drift\Rendering\Canvas;
use Drift\Rendering\CanvasCapabilities;
use Drift\Rendering\CapabilityTable;
use Drift\Rendering\Color;
use Drift\Rendering\RasterCanvas;
use Drift\Rendering\RenderBackend;
use Drift\Rendering\RenderSurface;
use Drift\Rendering\SkiaCanvas;

/**
 * golden 的离屏表面：按后端选**生产画布**（`skia` ⇒ `SkiaCanvas`，`soft` ⇒ `RasterCanvas`）。
 *
 * ★ 与真实窗口的 `CanvasSurface` 不同：无损伤、无跨帧保留、无 Presenter —— golden
 *   每场景新起一张，画完直接取 RGBA。能力表按后端给（页面按能力决定阴影走真模糊
 *   还是降级形状）。
 * ★ Skia 画布是原生资源：`release()` / 下一帧 `beginFrame()` 必须显式 `dispose()`，
 *   不靠析构（AOT 下析构时机不由框架决定）。
 *
 * @internal 量具专用，不进公共 API
 */
final class GoldenSurface implements RenderSurface
{
    private ?Canvas $canvas = null;

    private Color $background;

    public function __construct(
        private readonly int $width,
        private readonly int $height,
        private readonly RenderBackend $backend,
    ) {
        $this->background = Color::white();
    }

    public function resize(int $width, int $height, float $dpr): void
    {
    }

    public function setBackground(Color $color): void
    {
        $this->background = $color;
    }

    public function capabilities(): CapabilityTable
    {
        return CanvasCapabilities::forProfile(GoldenEnvironment::profile($this->backend));
    }

    public function supportsDamage(): bool
    {
        return false;
    }

    public function beginFrame(float $timestampMs, ?DamageRegion $damage = null): Canvas
    {
        $this->release();
        $this->canvas = $this->backend === RenderBackend::Skia
            ? new SkiaCanvas($this->width, $this->height, $this->background, Scale::of(1.0))
            : new RasterCanvas($this->width, $this->height, $this->background, Scale::of(1.0));

        return $this->canvas;
    }

    public function endFrame(): void
    {
    }

    public function discardFrame(): void
    {
        $this->release();
    }

    public function release(): void
    {
        $canvas = $this->canvas;
        $this->canvas = null;
        if ($canvas instanceof SkiaCanvas) {
            $canvas->dispose();
        }
    }

    /** 最近一帧的 RGBA 像素（未画过为空串） */
    public function rgba(): string
    {
        return $this->canvas?->toRgba() ?? '';
    }
}
