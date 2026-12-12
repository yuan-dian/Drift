<?php
declare(strict_types=1);

namespace Drift\Platform\X11;

use Drift\Platform\SurfaceProvider;
use Drift\Rendering\CanvasSurface;
use Drift\Rendering\RenderBackend;
use Drift\Rendering\RenderSurface;

/**
 * X11 表面提供者：同窗口只造一个表面。
 *
 * ★ 后端走 `RenderBackend`（偏好 + 桥可用性），与 Win32 / macOS 同一份。
 * ★ 创建时按当前客户区给一次尺寸：`attach()` 的同步首帧跑在 resize 事件之前，
 *   不先定尺寸就是 0×0 画布、`present()` 整段跳过 —— 真实应用首帧空白。
 *   尺寸来源与 `X11Screen::viewport()` 同为 `X11WindowHost::clientSize()`（单点）。
 *
 * @internal 平台实现；应用只认 Drift\Platform\SurfaceProvider
 */
final class X11SurfaceProvider implements SurfaceProvider
{
    private ?RenderSurface $surface = null;

    /** @param RenderBackend|null $renderer 见 `RenderBackend::resolve()` */
    public function __construct(
        private readonly int $windowHandle,
        private readonly ?X11WindowHost $windows = null,
        private readonly ?RenderBackend $renderer = null,
    ) {
    }

    public function surface(): RenderSurface
    {
        if ($this->surface !== null) {
            return $this->surface;
        }

        $surface = new CanvasSurface(
            $this->windowHandle,
            RenderBackend::resolve($this->renderer),
            new X11Presenter(),
        );
        $size = ($this->windows ?? new X11WindowHost())->clientSize($this->windowHandle);
        $surface->resize((int) $size->width, (int) $size->height, 1.0);

        return $this->surface = $surface;
    }
}
