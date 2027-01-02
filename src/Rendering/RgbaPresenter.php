<?php
declare(strict_types=1);

namespace Drift\Rendering;

use Drift\Geometry\Rect;

/**
 * 贴屏的共用模板：校验画布 / 尺寸 / 损伤 → 原生直贴 → RGBA 兜底。
 *
 * ★ 有没有直贴路径由 `SurfaceCanvas::nativeHandle()` 回答；子类只写桥调用。
 * ★ 画布归表面所有，这里不释放；软光栅没有直贴路径，损伤只用于跳过空贴屏。
 *
 * @internal 平台实现
 */
abstract class RgbaPresenter implements SurfacePresenter
{
    public function present(
        int $windowHandle,
        SurfaceCanvas $canvas,
        int $width,
        int $height,
        ?Rect $damage = null,
    ): void {
        if ($width <= 0 || $height <= 0 || !$canvas->isValid()) {
            return;
        }
        if ($damage !== null && ($damage->width <= 0.0 || $damage->height <= 0.0)) {
            return;
        }

        $native = $canvas->nativeHandle();
        if ($native !== null) {
            if ($damage === null) {
                $this->presentNative($windowHandle, $native);
            } else {
                $this->presentNativeRect($windowHandle, $native, $damage);
            }

            return;
        }

        $this->presentRgba($windowHandle, $canvas->toRgba(), $width, $height);
    }

    /** 平台桥：整帧直贴原生画布 */
    abstract protected function presentNative(int $windowHandle, int $native): void;

    /** 平台桥：只贴损伤矩形；默认退整帧（留给只支持整帧的 presenter；三端 Skia 均已覆写） */
    protected function presentNativeRect(int $windowHandle, int $native, Rect $damage): void
    {
        $this->presentNative($windowHandle, $native);
    }

    /** 平台桥：把一整块 RGBA 贴到窗口 */
    abstract protected function presentRgba(int $windowHandle, string $rgba, int $width, int $height): void;
}
