<?php
declare(strict_types=1);

namespace Drift\Rendering;

/**
 * RGBA 贴屏的共用路径：Win32 软光栅 / X11 / macOS 的软光栅都走这一份。
 *
 * ★ 只抽"取像素 → 交给桥 → 释放画布"这条链；`presentRgba()` 留给平台，
 *   下个平台只写一行桥调用，不再抄一遍尺寸与失效判断。
 * ★ 有没有直贴路径由 `SurfaceCanvas::nativeHandle()` 回答，本类只兜 RGBA 上传。
 *
 * @internal 平台实现
 */
abstract class RgbaPresenter implements SurfacePresenter
{
    public function present(int $windowHandle, SurfaceCanvas $canvas, int $width, int $height): void
    {
        if ($width <= 0 || $height <= 0 || !$canvas->isValid()) {
            $canvas->dispose();

            return;
        }

        $this->presentRgba($windowHandle, $canvas->toRgba(), $width, $height);
        $canvas->dispose();
    }

    /** 平台桥：把一整块 RGBA 贴到窗口 */
    abstract protected function presentRgba(int $windowHandle, string $rgba, int $width, int $height): void;
}
