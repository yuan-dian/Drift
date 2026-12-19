<?php
declare(strict_types=1);

namespace Drift\Rendering;

/**
 * 贴屏端口：一帧画布画完后，怎么变成屏幕像素由平台回答。
 *
 * ★ 与"造哪种画布"正交：`CanvasSurface` 只管生命周期，后端决定画布，平台决定贴屏。
 *   否则 3 平台 × 2 后端 = 6 个表面类，每个都把 resize / 底色 / 清屏抄一遍。
 *
 * @internal 平台实现；应用只认 `RenderSurface`
 */
interface SurfacePresenter
{
    /**
     * @param int $width 物理像素宽（由表面在 resize 时记下）
     * @param int $height 物理像素高
     */
    public function present(int $windowHandle, SurfaceCanvas $canvas, int $width, int $height): void;
}
