<?php
declare(strict_types=1);

namespace Drift\Platform\Win32;

use Drift\Geometry\Scale;
use Drift\Rendering\Canvas;
use Drift\Rendering\Color;
use Drift\Rendering\RasterCanvas;
use Drift\Rendering\RenderSurface;

use function drift_win_present;

/**
 * Win32 的 PHP 软光栅 + 贴屏表面。
 *
 * ★ 抽象存在的意义就是可换：Skia 后端接同一个 `SurfaceProvider`，应用侧一行不改。
 * ★ 每帧 new 一个 `RasterCanvas`：缓冲复用契约针对 `DisplayList`（命令缓冲）不是
 *   像素缓冲，复用像素会留下"上一帧脏像素"这类难查问题。
 * ★ present 是唯一过桥点：一帧一次 `drift_win_present()` 传整块字节，
 *   不是每条绘制命令过一次桥（那是每帧几百次跨边界调用）。
 *
 * @internal 平台实现；应用只认 `Drift\Rendering\RenderSurface`
 */
final class Win32RasterSurface implements RenderSurface
{
    private int $width = 0;

    private int $height = 0;

    private float $dpr = 1.0;

    private ?RasterCanvas $canvas = null;

    /** 每帧清屏色；`a < 255` 的**模式声明**归 `WindowMaterial`（逐像素 on/off 不过这里） */
    private Color $background;

    /** @param int $windowHandle 不透明句柄（只传给桥，这里不解引用） */
    public function __construct(
        private readonly int $windowHandle,
    ) {
        $this->background = Color::white();
    }

    public function resize(int $width, int $height, float $dpr): void
    {
        $this->width = max(0, $width);
        $this->height = max(0, $height);
        $this->dpr = $dpr > 0.0 ? $dpr : 1.0;
    }

    /**
     * 纯像素职责，零过桥：底色只管"画出来是什么像素"，每帧清屏用；
     * "合成器按什么模式上屏"归 `WindowMaterial` 一次声明。
     */
    public function setBackground(Color $color): void
    {
        $this->background = $color;
    }

    public function beginFrame(float $timestampMs): Canvas
    {
        // 底色：`RasterCanvas` 的像素缓冲初始是**全零**（= 全透明黑），
        // 不清底色的话窗口会是黑的，而布局/绘制完全正确 —— 现象像"渲染没跑"。
        $this->canvas = new RasterCanvas(
            $this->width,
            $this->height,
            $this->background,
            Scale::of($this->dpr),
        );

        return $this->canvas;
    }

    public function endFrame(): void
    {
        $canvas = $this->canvas;
        $this->canvas = null;

        if ($canvas === null || $canvas->width() <= 0 || $canvas->height() <= 0) {
            return;   // 0 尺寸窗口（最小化）：没有可贴的东西，也不是错误
        }

        drift_win_present(
            $this->windowHandle,
            $canvas->toRgba(),
            $canvas->width(),
            $canvas->height(),
        );
    }
}
