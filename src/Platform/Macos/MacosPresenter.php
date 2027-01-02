<?php
declare(strict_types=1);

namespace Drift\Platform\Macos;

use Drift\Geometry\Rect;
use Drift\Rendering\RgbaPresenter;

use function drift_macos_present;
use function drift_macos_present_skia;
use function drift_macos_present_skia_rect;

/**
 * macOS 贴屏：Skia 直读位图指针（整帧 / 损伤矩形），软光栅走 RGBA。
 *
 * ★ 不是 Metal 直贴（deps 包未开 Ganesh）；省掉的是 `read_pixels` 的逐像素
 *   swizzle 与 4MB PHP 字符串。桥内用持久帧缓冲 + 一张 CGImage：整帧复制整幅、
 *   局部帧只复制损伤行并 `setNeedsDisplayInRect:` 重画那一块（首次 / 尺寸变化 /
 *   缓冲缺失时桥内退化为整帧，见 A317）。
 *
 * @internal 平台实现
 */
final class MacosPresenter extends RgbaPresenter
{
    protected function presentNative(int $windowHandle, int $native): void
    {
        drift_macos_present_skia($windowHandle, $native);
    }

    protected function presentNativeRect(int $windowHandle, int $native, Rect $damage): void
    {
        drift_macos_present_skia_rect(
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
        drift_macos_present($windowHandle, $rgba, $width, $height);
    }
}
