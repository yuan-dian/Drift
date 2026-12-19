<?php
declare(strict_types=1);

namespace Drift\Platform\Macos;

use Drift\Geometry\Rect;
use Drift\Rendering\RgbaPresenter;
use Drift\Rendering\SurfaceCanvas;

use function drift_macos_present;
use function drift_macos_present_skia;

/**
 * macOS 贴屏：Skia 直读位图指针，软光栅走 RGBA。
 *
 * ★ 不是 Metal 直贴（deps 包未开 Ganesh）；省掉的是 `read_pixels` 的逐像素
 *   swizzle 与 4MB PHP 字符串，`view.image` 仍由桥复制一份长期持有。
 * ★ 画布由 `CanvasSurface` 按后端造，这里只负责把像素交给 `NSWindow`。
 *
 * @internal 平台实现
 */
final class MacosPresenter extends RgbaPresenter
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
        if ($damage !== null && ($damage->width <= 0.0 || $damage->height <= 0.0)) {
            return;
        }

        if ($width > 0 && $height > 0) {
            $native = $canvas->nativeHandle();
            if ($native !== null) {
                // macOS 仍整帧更新 view.image（损伤裁剪留待 NSView 局部重绘）
                drift_macos_present_skia($windowHandle, $native);

                return;
            }
        }

        parent::present($windowHandle, $canvas, $width, $height, $damage);
    }

    protected function presentRgba(int $windowHandle, string $rgba, int $width, int $height): void
    {
        drift_macos_present($windowHandle, $rgba, $width, $height);
    }
}
