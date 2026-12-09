<?php
declare(strict_types=1);

namespace Drift\Platform\Macos;

use Drift\Platform\SurfaceProvider;
use Drift\Rendering\RenderSurface;

/**
 * macOS 表面提供者：同窗口只造一个表面，后端恒为软光栅。
 *
 * ★ 这里没有 `function_exists('drift_skia_canvas_create')` 那条运行期分支
 *   （Win32 / X11 有）：那两个平台各有一份 Skia 产物，macOS 没有。
 *   写成"有就用"只会造出一个永远走不到的分支 —— 不是可移植性，是噪音。
 * ★ 创建时按当前客户区给一次尺寸：`attach()` 的同步首帧跑在 resize 事件之前，
 *   不先定尺寸就是 0×0 画布、`present()` 整段跳过 —— 真实应用首帧空白。
 *   尺寸来源与 `MacosScreen::viewport()` 同为 `MacosWindowHost::clientSize()`（单点）。
 *
 * @internal 平台实现；应用只认 Drift\Platform\SurfaceProvider
 */
final class MacosSurfaceProvider implements SurfaceProvider
{
    private ?RenderSurface $surface = null;

    public function __construct(
        private readonly int $windowHandle,
        private readonly ?MacosWindowHost $windows = null,
    ) {
    }

    public function surface(): RenderSurface
    {
        if ($this->surface !== null) {
            return $this->surface;
        }

        $surface = new MacosRasterSurface($this->windowHandle);
        $size = ($this->windows ?? new MacosWindowHost())->clientSize($this->windowHandle);
        $surface->resize((int) $size->width, (int) $size->height, 1.0);

        return $this->surface = $surface;
    }
}
