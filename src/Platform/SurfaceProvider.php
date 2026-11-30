<?php
declare(strict_types=1);

namespace Drift\Platform;

use Drift\Rendering\RenderSurface;

/**
 * 渲染表面的提供者。
 *
 * ★ 多这层 indirection 是为了在类型层面区分"平台没有渲染能力"（`null`）与
 *   "有能力但表面还没建好"（provider 在、surface 未 resize）。
 * ★ 表面与应用解耦：平台按窗口给 provider，`Application` 持 surface，
 *   `RenderObject` 树不认识 surface ⇒ 测试手搓 `RasterCanvas` 就能跑完整渲染。
 *
 * @api platform
 */
interface SurfaceProvider
{
    /**
     * 本窗口的渲染表面。同一 provider 重复调用返回**同一个** surface 实例
     * （`Application` 在 `attach()` 里持它，每帧调 `beginFrame()` / `endFrame()`）。
     */
    public function surface(): RenderSurface;
}
