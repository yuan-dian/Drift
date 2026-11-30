<?php
declare(strict_types=1);

namespace Drift\Platform\Win32;

use Drift\Geometry\Scale;
use Drift\Rendering\Canvas;
use Drift\Rendering\Color;
use Drift\Rendering\FrameStage;
use Drift\Rendering\RenderSurface;
use Drift\Rendering\SkiaCanvas;
use Drift\Rendering\SurfaceProfile;

use function drift_win_present_skia;

/**
 * Win32 的 Skia 表面：Skia 光栅 + 直贴屏。
 *
 * ★ 与 `Win32RasterSurface` 只差造哪种画布：每帧一张新画布、`endFrame()` 交给壳贴屏。
 *   换后端不动应用、不动贴屏路径。
 *
 * ★ 贴屏由壳统一负责（`WM_PAINT` 重贴缓存）：Skia 侧不自己贴，否则窗口被遮住
 *   再露出来时缓存还是上一帧的旧像素（白屏）。
 *
 * ★ 每帧新建、用完显式 `dispose()`：Skia 画布是 C++ 侧 `new` 出来的原生资源，
 *   不释放就是每帧漏一张 w×h×4；销毁必须在贴屏之后（壳取的是表面指针）。
 *
 * ★ 三段计时受 `SurfaceProfile::$on` 控制（默认关，关时只多一次静态读）：
 *   真机一帧的大头可能在像素搬出搬进上，先量再决定要不要拆布局。
 *
 * @internal 平台实现；应用只认 `Drift\Rendering\RenderSurface`
 */
final class Win32SkiaSurface implements RenderSurface
{
    private int $width = 0;

    private int $height = 0;

    private float $dpr = 1.0;

    private ?SkiaCanvas $canvas = null;

    /** 每帧清屏色；`a < 255` ⇒ Skia 位图非不透明 + 窗口走逐像素 alpha 上屏 */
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
     * ★ 底色带 alpha 时桥按它决定 `allocN32Pixels(…, isOpaque)` —— 不翻 `isOpaque`
     *   的话 Skia 会把 alpha 通道写成恒 255，逐像素透明无从谈起。
     * ★ 逐像素上屏的模式声明归 `WindowMaterial` + `WindowHost::applyMaterial()`，
     *   不靠调用顺序。
     */
    public function setBackground(Color $color): void
    {
        $this->background = $color;
    }

    public function beginFrame(float $timestampMs): Canvas
    {
        $prof = SurfaceProfile::$on;
        $t0 = $prof ? \hrtime(true) : 0;

        // 底色：Skia 的 bitmap 初值不确定，不清底色的话窗口会是黑的/花的，
        // 而布局与绘制完全正确 —— 现象像"渲染没跑"（`Win32RasterSurface` 同款）。
        $this->canvas = new SkiaCanvas(
            $this->width,
            $this->height,
            $this->background,
            Scale::of($this->dpr),
        );

        if ($prof) {
            SurfaceProfile::add(FrameStage::BEGIN_FRAME, \hrtime(true) - $t0);
        }

        return $this->canvas;
    }

    public function endFrame(): void
    {
        $canvas = $this->canvas;
        $this->canvas = null;

        if ($canvas === null) {
            return;
        }

        $prof = SurfaceProfile::$on;
        $t0 = $prof ? \hrtime(true) : 0;

        // ★ 直贴：壳直接读 Skia 表面，像素不进 PHP；RGBA 往返要两次反向 swizzle + 跨界拷贝。
        if ($canvas->isValid()) {
            drift_win_present_skia($this->windowHandle, $canvas->handle());

            // ★ 顺序：先贴后销毁。`drift_win_present_skia()` 内部取的是 Skia 表面的
            //   指针并立刻拷进 `g_frame`（同一帧用完）⇒ 生命周期符合约定。
            $canvas->dispose();

            if ($prof) {
                SurfaceProfile::add(FrameStage::PRESENT, \hrtime(true) - $t0);
            }

            return;
        }

        // 回落：句柄无效（创建失败 / 已销毁）⇒ 没有可贴的东西。
        // 与"画布无效时所有绘制静默跳过"同档 —— 这一帧没画，不是"应用该崩"。
        $canvas->dispose();
    }
}
