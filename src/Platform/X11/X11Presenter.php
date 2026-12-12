<?php
declare(strict_types=1);

namespace Drift\Platform\X11;

use Drift\Rendering\RgbaPresenter;

use function drift_x11_present;

/**
 * X11 贴屏：取回 RGBA 后一次 `XPutImage`。
 *
 * ★ Xlib 没有 Win32 那种零拷贝直贴；像素只过一次界，不为对称硬造快路。
 * ★ 画布由 `CanvasSurface` 按后端造，这里不关心 Skia / Raster，只管把像素贴上去。
 *
 * @internal 平台实现
 */
final class X11Presenter extends RgbaPresenter
{
    protected function presentRgba(int $windowHandle, string $rgba, int $width, int $height): void
    {
        drift_x11_present($windowHandle, $rgba, $width, $height);
    }
}
