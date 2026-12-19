<?php
declare(strict_types=1);

namespace Drift\Rendering;

use Drift\Geometry\Scale;

/**
 * 渲染表面的唯一生命周期实现：resize → beginFrame 造画布 → endFrame 交给平台贴屏。
 *
 * ★ 两件事正交：**造哪种画布**看 `RenderBackend`，**怎么上屏**看 `SurfacePresenter`。
 *   平台只装配这两件，不再各写一份 resize / 底色 / 清屏 —— 那是 N×M 的重复来源。
 * ★ 释放走 `SurfaceCanvas::dispose()`（幂等）：表面与 Presenter 都调，不做 `instanceof` 分派。
 *
 * @internal 平台实现；应用只认 `RenderSurface`
 */
final class CanvasSurface implements RenderSurface
{
    private int $width = 0;

    private int $height = 0;

    private float $dpr = 1.0;

    private ?SurfaceCanvas $canvas = null;

    private Color $background;

    public function __construct(
        private readonly int $windowHandle,
        private readonly RenderBackend $backend,
        private readonly SurfacePresenter $presenter,
    ) {
        $this->background = Color::white();
    }

    /** 解析后的后端（探针与诊断用；创建失败由画布句柄另行判断） */
    public function backend(): RenderBackend
    {
        return $this->backend;
    }

    public function resize(int $width, int $height, float $dpr): void
    {
        $this->width = \max(0, $width);
        $this->height = \max(0, $height);
        $this->dpr = $dpr > 0.0 ? $dpr : 1.0;
    }

    public function setBackground(Color $color): void
    {
        $this->background = $color;
    }

    public function beginFrame(float $timestampMs): SurfaceCanvas
    {
        $canvas = match ($this->backend) {
            RenderBackend::Skia => new SkiaCanvas(
                $this->width,
                $this->height,
                $this->background,
                Scale::of($this->dpr),
            ),
            RenderBackend::Soft => new RasterCanvas(
                $this->width,
                $this->height,
                $this->background,
                Scale::of($this->dpr),
            ),
        };
        $this->canvas = $canvas;

        return $canvas;
    }

    public function endFrame(): void
    {
        $canvas = $this->canvas;
        $this->canvas = null;

        if ($canvas === null) {
            return;
        }

        try {
            $this->presenter->present($this->windowHandle, $canvas, $this->width, $this->height);
        } finally {
            // presenter 正常路径已释放；这里只兜它抛异常的后半段（dispose 幂等）。
            $canvas->dispose();
        }
    }

    public function discardFrame(): void
    {
        $canvas = $this->canvas;
        $this->canvas = null;

        if ($canvas !== null) {
            $canvas->dispose();
        }
    }
}
