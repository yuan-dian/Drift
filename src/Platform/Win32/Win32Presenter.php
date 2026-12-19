<?php
declare(strict_types=1);

namespace Drift\Platform\Win32;

use Drift\Geometry\Rect;
use Drift\Rendering\RgbaPresenter;
use Drift\Rendering\SurfaceCanvas;

use function drift_win_present;
use function drift_win_present_skia;
use function drift_win_present_skia_rect;

/**
 * Win32 贴屏：Skia 走表面直贴（零 readback），软光栅走 RGBA 整块上传。
 *
 * ★ 直贴是 Win32 的快路：壳直接读 Skia 表面，像素不进 PHP；不要为了"统一"
 *   改成 RGBA 往返（多两次 swizzle + 4MB 跨界）。
 * ★ 画布归设备所有（跨帧复用），Presenter 只贴屏、不释放。
 *
 * @internal 平台实现
 */
final class Win32Presenter extends RgbaPresenter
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
                    drift_win_present_skia_rect(
                        $windowHandle,
                        $native,
                        (int) $damage->left,
                        (int) $damage->top,
                        (int) $damage->width,
                        (int) $damage->height,
                    );

                    return;
                }
                drift_win_present_skia($windowHandle, $native);

                return;
            }
        }

        parent::present($windowHandle, $canvas, $width, $height, $damage);
    }

    protected function presentRgba(int $windowHandle, string $rgba, int $width, int $height): void
    {
        drift_win_present($windowHandle, $rgba, $width, $height);
    }
}
