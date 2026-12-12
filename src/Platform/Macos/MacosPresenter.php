<?php
declare(strict_types=1);

namespace Drift\Platform\Macos;

use Drift\Rendering\RgbaPresenter;

use function drift_macos_present;

/**
 * macOS 贴屏：取回 RGBA 后整块过桥。
 *
 * ★ 与 X11 同一条统一路（A171 的选择）；DrawMetal 未接，不做伪直贴。
 * ★ 画布由 `CanvasSurface` 按后端造，这里只负责把像素交给 `NSWindow`。
 *
 * @internal 平台实现
 */
final class MacosPresenter extends RgbaPresenter
{
    protected function presentRgba(int $windowHandle, string $rgba, int $width, int $height): void
    {
        drift_macos_present($windowHandle, $rgba, $width, $height);
    }
}
