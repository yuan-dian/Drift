<?php
declare(strict_types=1);

namespace Drift\Platform\Macos;

use Drift\Platform\SurfaceProvider;
use Drift\Rendering\RenderSurface;

/**
 * macOS 表面提供者：同窗口只造一个表面；有 Skia 桥就用 Skia 光栅，否则退回软光栅。
 *
 * ★ 运行期探测而不是编译期二选一：纯 PHP 单测没有 C++ 桥，AOT 产物有。
 *   `function_exists()` 两边都成立，不需要给测试塞假实现。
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

        $surface = \function_exists('drift_skia_canvas_create')
            ? new MacosSkiaSurface($this->windowHandle)
            : new MacosRasterSurface($this->windowHandle);
        $size = ($this->windows ?? new MacosWindowHost())->clientSize($this->windowHandle);
        $surface->resize(
            (int) $size->width,
            (int) $size->height,
            MacosDpr::of($this->windowHandle),
        );

        return $this->surface = $surface;
    }
}
