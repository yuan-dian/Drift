<?php
declare(strict_types=1);

namespace Drift\Platform\Macos;

use Drift\Platform\SurfaceProvider;
use Drift\Rendering\CanvasSurface;
use Drift\Rendering\RenderBackend;
use Drift\Rendering\RenderSurface;

/**
 * macOS 表面提供者：同窗口只造一个表面。
 *
 * ★ 后端走 `RenderBackend`（偏好 + 桥可用性），与 Win32 / X11 同一份。
 * ★ 创建时按当前客户区给一次尺寸：`attach()` 的同步首帧跑在 resize 事件之前，
 *   不先定尺寸就是 0×0 画布、`present()` 整段跳过 —— 真实应用首帧空白。
 *   尺寸来源与 `MacosScreen::viewport()` 同为 `MacosWindowHost::clientSize()`（单点）。
 * ★ DPR 取实际 backing scale：Retina 上按逻辑像素分配会让首帧小一圈，
 *   下一帧 resize 才修正，肉眼是"打开时画面跳一下"。X11 恒 1.0 是因为那里没有这一层。
 *
 * @internal 平台实现；应用只认 Drift\Platform\SurfaceProvider
 */
final class MacosSurfaceProvider implements SurfaceProvider
{
    private ?RenderSurface $surface = null;

    /** @param RenderBackend|null $renderer 见 `RenderBackend::resolve()` */
    public function __construct(
        private readonly int $windowHandle,
        private readonly ?MacosWindowHost $windows = null,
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
            new MacosPresenter(),
        );
        $size = ($this->windows ?? new MacosWindowHost())->clientSize($this->windowHandle);
        $surface->resize(
            (int) $size->width,
            (int) $size->height,
            MacosDpr::of($this->windowHandle),
        );

        return $this->surface = $surface;
    }
}
