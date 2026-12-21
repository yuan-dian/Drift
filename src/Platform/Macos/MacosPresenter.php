<?php
declare(strict_types=1);

namespace Drift\Platform\Macos;

use Drift\Rendering\RgbaPresenter;

use function drift_macos_present;
use function drift_macos_present_skia;

/**
 * macOS 贴屏：Skia 直读位图指针，软光栅走 RGBA。
 *
 * ★ 不是 Metal 直贴（deps 包未开 Ganesh）；省掉的是 `read_pixels` 的逐像素
 *   swizzle 与 4MB PHP 字符串，`view.image` 仍由桥复制一份长期持有。
 * ★ 仍整帧更新 view.image（损伤裁剪留待 NSView 局部重绘）。
 *
 * @internal 平台实现
 */
final class MacosPresenter extends RgbaPresenter
{
    protected function presentNative(int $windowHandle, int $native): void
    {
        drift_macos_present_skia($windowHandle, $native);
    }

    protected function presentRgba(int $windowHandle, string $rgba, int $width, int $height): void
    {
        drift_macos_present($windowHandle, $rgba, $width, $height);
    }
}
