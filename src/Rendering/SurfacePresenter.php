<?php
declare(strict_types=1);

namespace Drift\Rendering;

use Drift\Geometry\Rect;

/**
 * 贴屏端口：一帧画布画完后，怎么变成屏幕像素由平台回答。
 *
 * ★ 与"造哪种画布"正交：`CanvasSurface` 只管生命周期，后端决定画布，平台决定贴屏。
 * ★ 画布归设备所有，presenter 不释放它。
 *
 * @internal 平台实现；应用只认 `RenderSurface`
 */
interface SurfacePresenter
{
    /**
     * @param int $width 物理像素宽
     * @param int $height 物理像素高
     * @param ?Rect $damage 物理像素损伤矩形；`null` = 整帧；零面积 = 不贴
     */
    public function present(
        int $windowHandle,
        SurfaceCanvas $canvas,
        int $width,
        int $height,
        ?Rect $damage = null,
    ): void;
}
