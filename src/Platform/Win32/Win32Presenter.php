<?php
declare(strict_types=1);

namespace Drift\Platform\Win32;

use Drift\Rendering\Canvas;
use Drift\Rendering\RgbaPresenter;
use Drift\Rendering\SkiaCanvas;

use function drift_win_present;
use function drift_win_present_skia;

/**
 * Win32 贴屏：Skia 走表面直贴（零 readback），软光栅走 RGBA 整块上传。
 *
 * ★ 直贴是 Win32 的快路：壳直接读 Skia 表面，像素不进 PHP；不要为了"统一"
 *   改成 RGBA 往返（多两次 swizzle + 4MB 跨界）。
 * ★ 顺序固定：先贴、后 dispose —— 壳取的是表面指针，贴完才能释放。
 *
 * @internal 平台实现
 */
final class Win32Presenter extends RgbaPresenter
{
    public function present(int $windowHandle, Canvas $canvas, int $width, int $height): void
    {
        if ($width <= 0 || $height <= 0) {
            parent::present($windowHandle, $canvas, $width, $height);

            return;
        }

        if ($canvas instanceof SkiaCanvas) {
            if (!$canvas->isValid()) {
                $canvas->dispose();

                return;
            }

            drift_win_present_skia($windowHandle, $canvas->handle());
            $canvas->dispose();

            return;
        }

        parent::present($windowHandle, $canvas, $width, $height);
    }

    protected function presentRgba(int $windowHandle, string $rgba, int $width, int $height): void
    {
        drift_win_present($windowHandle, $rgba, $width, $height);
    }
}
