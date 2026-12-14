<?php
declare(strict_types=1);

namespace Drift\Rendering;

use Drift\Errors;

/**
 * RGBA 贴屏的共用路径：Win32 软光栅 / X11 / macOS 的软光栅都走这一份。
 *
 * ★ 只抽"取像素 → 交给桥 → 释放原生画布"这条链；`presentRgba()` 留给平台，
 *   下个平台只写一行桥调用，不再抄一遍尺寸与失效判断。
 * ★ Skia 走各平台自己的直贴（`X11Presenter` / `MacosPresenter` / `Win32Presenter`），
 *   本类只兜软光栅与"未知画布"两种情形。
 * ★ Skia 的 N32 画布要显式 `dispose()`；Raster 没有原生资源，`instanceof` 分派。
 *
 * @internal 平台实现
 */
abstract class RgbaPresenter implements SurfacePresenter
{
    /** 未知画布类型只报一次：每帧报会把日志刷掉（与字体缺字的处理同款） */
    private bool $unknownWarned = false;

    public function present(int $windowHandle, Canvas $canvas, int $width, int $height): void
    {
        if ($width <= 0 || $height <= 0) {
            $this->dispose($canvas);

            return;
        }

        if ($canvas instanceof SkiaCanvas) {
            if (!$canvas->isValid()) {
                $canvas->dispose();

                return;
            }
            $rgba = $canvas->toRgba();
        } elseif ($canvas instanceof RasterCanvas) {
            $rgba = $canvas->toRgba();
        } else {
            // 静默 return 会让第三方画布的原生资源永远不释放（`Canvas` 是 @api extension）
            if (!$this->unknownWarned) {
                $this->unknownWarned = true;
                Errors::report(
                    \sprintf('RGBA 贴屏不认识画布类型 %s ⇒ 这一帧不贴屏、不释放', \get_class($canvas)),
                    Errors::DIAGNOSTIC,
                );
            }

            return;
        }

        $this->presentRgba($windowHandle, $rgba, $width, $height);
        $this->dispose($canvas);
    }

    /** 平台桥：把一整块 RGBA 贴到窗口 */
    abstract protected function presentRgba(int $windowHandle, string $rgba, int $width, int $height): void;

    private function dispose(Canvas $canvas): void
    {
        if ($canvas instanceof SkiaCanvas) {
            $canvas->dispose();
        }
    }
}
