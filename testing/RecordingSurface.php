<?php
declare(strict_types=1);

namespace Drift\Testing;

use Drift\Rendering\Canvas;
use Drift\Rendering\Color;
use Drift\Rendering\DisplayList;
use Drift\Rendering\RasterCanvas;
use Drift\Rendering\RecordingCanvas;
use Drift\Rendering\RenderSurface;

/**
 * 测试表面：帧内只录命令，读像素时才回放。
 *
 * 回放延迟不是优化细节：1920×1017 一帧光分配像素就 0.26s、画满 1.5s，
 * 只读树的断言不该付这份钱。像素口径由 `RasterCanvas` 决定，与本表面无关。
 *
 * 与 `SurfaceProbe` 的分别只在记账：`SurfaceProbe` 懒回放并数帧，这里只录命令。
 *
 * @api experimental
 */
class RecordingSurface implements RenderSurface
{
    private int $width = 0;
    private int $height = 0;
    private DisplayList $list;
    private Color $background;

    public function __construct()
    {
        $this->list = new DisplayList();
        $this->background = Color::white();
    }

    public function resize(int $width, int $height, float $dpr): void
    {
        $this->width = $width;
        $this->height = $height;
    }

    public function setBackground(Color $color): void
    {
        $this->background = $color;
    }

    public function beginFrame(float $timestampMs): Canvas
    {
        $this->list = new DisplayList();

        return new RecordingCanvas($this->list);
    }

    public function endFrame(): void
    {
    }

    public function discardFrame(): void
    {
    }

    /** 上一帧录到的命令表（判"画了什么"用它，不花像素钱） */
    public function list(): DisplayList
    {
        return $this->list;
    }

    /** 把上一帧画到光栅上（读像素才调）—— 底色取 `setBackground` 的值 */
    public function raster(): RasterCanvas
    {
        $canvas = new RasterCanvas(max(1, $this->width), max(1, $this->height), $this->background);
        $this->list->replay($canvas);

        return $canvas;
    }
}
