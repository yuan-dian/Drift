<?php
declare(strict_types=1);

namespace Drift\Platform\Win32;

use Drift\Geometry\Rect;
use Drift\Rendering\RgbaPresenter;

use function drift_win_present;
use function drift_win_present_skia;
use function drift_win_present_skia_rect;

/**
 * Win32 贴屏：Skia 走表面直贴（零 readback），软光栅走 RGBA 整块上传。
 *
 * ★ 直贴是 Win32 的快路：壳直接读 Skia 表面，像素不进 PHP；不要为了"统一"
 *   改成 RGBA 往返（多两次 swizzle + 4MB 跨界）。
 *
 * @internal 平台实现
 */
final class Win32Presenter extends RgbaPresenter
{
    protected function presentNative(int $windowHandle, int $native): void
    {
        drift_win_present_skia($windowHandle, $native);
    }

    protected function presentNativeRect(int $windowHandle, int $native, Rect $damage): void
    {
        drift_win_present_skia_rect(
            $windowHandle,
            $native,
            (int) $damage->left,
            (int) $damage->top,
            (int) $damage->width,
            (int) $damage->height,
        );
    }

    protected function presentRgba(int $windowHandle, string $rgba, int $width, int $height): void
    {
        drift_win_present($windowHandle, $rgba, $width, $height);
    }
}
