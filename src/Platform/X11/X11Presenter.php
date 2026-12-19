<?php
declare(strict_types=1);

namespace Drift\Platform\X11;

use Drift\Geometry\Rect;
use Drift\Rendering\RgbaPresenter;
use Drift\Rendering\SurfaceCanvas;

use function drift_x11_present;
use function drift_x11_present_skia;
use function drift_x11_present_skia_rect;

/**
 * X11 贴屏：Skia 直读位图指针，软光栅走 RGBA。
 *
 * ★ 直贴不是"和 Win32 对称"的装饰：XImage 的 32bpp `0xAARRGGBB` 与 Skia N32 在内存里
 *   逐字节同布局 ⇒ 省掉百万次打包循环 + 4MB PHP 字符串。
 * ★ XPutImage 同步发出，之后改画布不影响已贴内容 —— 与 Win32 直贴的前提相同。
 *
 * @internal 平台实现
 */
final class X11Presenter extends RgbaPresenter
{
    public function present(
        int $windowHandle,
        SurfaceCanvas $canvas,
        int $width,
        int $height,
        ?Rect $damage = null,
    ): void {
        if (!$canvas->isValid()) {
            return;
        }

        if ($width > 0 && $height > 0) {
            $native = $canvas->nativeHandle();
            if ($native !== null) {
                if ($damage !== null) {
                    if ($damage->width <= 0.0 || $damage->height <= 0.0) {
                        return;
                    }
                    drift_x11_present_skia_rect(
                        $windowHandle,
                        $native,
                        (int) $damage->left,
                        (int) $damage->top,
                        (int) $damage->width,
                        (int) $damage->height,
                    );

                    return;
                }
                drift_x11_present_skia($windowHandle, $native);

                return;
            }
        }

        parent::present($windowHandle, $canvas, $width, $height, $damage);
    }

    protected function presentRgba(int $windowHandle, string $rgba, int $width, int $height): void
    {
        drift_x11_present($windowHandle, $rgba, $width, $height);
    }
}
