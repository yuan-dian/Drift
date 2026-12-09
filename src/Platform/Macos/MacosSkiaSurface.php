<?php
declare(strict_types=1);

namespace Drift\Platform\Macos;

use Drift\Geometry\Scale;
use Drift\Rendering\Canvas;
use Drift\Rendering\Color;
use Drift\Rendering\RenderSurface;
use Drift\Rendering\SkiaCanvas;

use function drift_macos_present;

/**
 * macOS 的 Skia 光栅表面：Skia 画像素，AppKit 桥一帧贴一次。
 *
 * ★ 与 `MacosRasterSurface` 只差"造哪种画布"：几何、DPI、背景、present 全不变 ——
 *   换后端不动应用，这正是 `RenderSurface` 存在的意义。
 * ★ 不做原生 `SkSurface` 直贴 NSView：deps 包只开 CPU 光栅
 *   （`skia_enable_ganesh = false`），Metal 直贴要另编一份 Ganesh 后端。
 *   整块 RGBA 过桥与 X11 同款，多出的只是 N32→RGBA 一次转换。
 * ★ 每帧新建、用完显式 `dispose()`：Skia 画布是 C++ `new` 出来的原生资源，
 *   不释放就是每帧漏一张 w×h×4。顺序必须是"先取像素、再 present、最后 dispose"。
 *
 * @internal 平台实现；应用只认 Drift\Rendering\RenderSurface
 */
final class MacosSkiaSurface implements RenderSurface
{
    private int $width = 0;

    private int $height = 0;

    private float $dpr = 1.0;

    private ?SkiaCanvas $canvas = null;

    private Color $background;

    /** @param int $windowHandle 不透明句柄（只传给桥，这里不解引用） */
    public function __construct(
        private readonly int $windowHandle,
    ) {
        $this->background = Color::white();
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

    public function beginFrame(float $timestampMs): Canvas
    {
        return $this->canvas = new SkiaCanvas(
            $this->width,
            $this->height,
            $this->background,
            Scale::of($this->dpr),
        );
    }

    public function endFrame(): void
    {
        $canvas = $this->canvas;
        $this->canvas = null;

        if ($canvas === null) {
            return;
        }

        if ($canvas->isValid() && $canvas->width() > 0 && $canvas->height() > 0) {
            drift_macos_present(
                $this->windowHandle,
                $canvas->toRgba(),
                $canvas->width(),
                $canvas->height(),
            );
        }

        // 无效句柄也走 dispose：它内部对 0 幂等，统一收口不会漏。
        $canvas->dispose();
    }
}
