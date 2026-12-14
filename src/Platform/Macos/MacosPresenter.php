<?php
declare(strict_types=1);

namespace Drift\Platform\Macos;

use Drift\Rendering\Canvas;
use Drift\Rendering\RgbaPresenter;
use Drift\Rendering\SkiaCanvas;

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
    public function present(int $windowHandle, Canvas $canvas, int $width, int $height): void
    {
        if ($width <= 0 || $height <= 0) {
            parent::present($windowHandle, $canvas, $width, $height);

            return;
        }

        if ($canvas instanceof SkiaCanvas && $canvas->isValid()) {
            drift_macos_present_skia($windowHandle, $canvas->handle());
            $canvas->dispose();

            return;
        }

        parent::present($windowHandle, $canvas, $width, $height);
    }

    protected function presentRgba(int $windowHandle, string $rgba, int $width, int $height): void
    {
        drift_macos_present($windowHandle, $rgba, $width, $height);
    }
}
