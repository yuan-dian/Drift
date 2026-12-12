<?php
declare(strict_types=1);

namespace Drift\Platform\Win32;

use Drift\Platform\SurfaceProvider;
use Drift\Rendering\CanvasSurface;
use Drift\Rendering\RenderBackend;
use Drift\Rendering\RenderSurface;

/**
 * Win32 的表面提供者。
 *
 * ★ 同一窗口只造一个 surface：`Application` 持有它每帧调用，每次 new 会让 `resize()`
 *   设的尺寸丢掉，表现为"窗口拉大后画面还是原大小"。
 * ★ 句柄只作为身份（数组键 / 传给 surface），不解引用 —— 解引用在桥里。
 * ★ 后端选择走 `RenderBackend`（偏好 + 桥可用性），与 X11 / macOS 同一份。
 *
 * @internal 平台实现；应用只认 `Drift\Platform\SurfaceProvider`
 */
final class Win32SurfaceProvider implements SurfaceProvider
{
    private ?RenderSurface $surface = null;

    /** @param RenderBackend|null $renderer 见 `RenderBackend::resolve()` */
    public function __construct(
        private readonly int $windowHandle,
        private readonly ?RenderBackend $renderer = null,
    ) {
    }

    public function surface(): RenderSurface
    {
        return $this->surface ??= $this->create();
    }

    private function create(): RenderSurface
    {
        return new CanvasSurface(
            $this->windowHandle,
            RenderBackend::resolve($this->renderer),
            new Win32Presenter(),
        );
    }
}
