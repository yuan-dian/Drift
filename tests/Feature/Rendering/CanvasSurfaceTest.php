<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Rendering;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\Rect;
use Drift\Rendering\CanvasSurface;
use Drift\Rendering\RasterCanvas;
use Drift\Rendering\RenderBackend;
use Drift\Rendering\SkiaCanvas;
use Drift\Rendering\SurfaceCanvas;
use Drift\Rendering\SurfacePresenter;

/**
 * CanvasSurface 的唯一生命周期：resize 记尺寸 → beginFrame 按后端造画布 →
 * endFrame 把画布与尺寸交给 presenter。
 *
 * ★ 这是拆掉六个 surface 类后**唯一**该被钉住的地方：平台差异只剩"造哪种画布"
 *   和"怎么贴屏"，生命周期若再分叉，N×M 会从后门长回来。
 */
final class CanvasSurfaceTest extends SmokeTestCase
{
    public function testSoftBackendPassesCanvasAndSize(): void
    {
        $presenter = new RecordingPresenter();
        $surface = new CanvasSurface(7, RenderBackend::Soft, $presenter);
        $surface->resize(320, 200, 1.5);

        $canvas = $surface->beginFrame(0.0);
        check('CanvasSurface · Soft 造 RasterCanvas', $canvas instanceof RasterCanvas, \get_class($canvas));

        $surface->endFrame();
        check('CanvasSurface · endFrame 恰好交给 presenter 一次', $presenter->calls === 1, 'calls=' . $presenter->calls);
        check(
            'CanvasSurface · presenter 收到物理尺寸',
            $presenter->width === 320 && $presenter->height === 200,
            $presenter->width . 'x' . $presenter->height,
        );
        check('CanvasSurface · presenter 收到同一张画布', $presenter->canvas === $canvas, 'not same');
        check('CanvasSurface · backend() 回答解析后的后端', $surface->backend() === RenderBackend::Soft, $surface->backend()->value);
    }

    public function testSkiaBackendCreatesSkiaCanvas(): void
    {
        skiaBridgeReset();
        $presenter = new RecordingPresenter();
        $surface = new CanvasSurface(8, RenderBackend::Skia, $presenter);
        $surface->resize(64, 32, 1.0);

        $canvas = $surface->beginFrame(0.0);
        check('CanvasSurface · Skia 造 SkiaCanvas', $canvas instanceof SkiaCanvas, \get_class($canvas));

        $surface->endFrame();
        check('CanvasSurface · Skia 画布也交给 presenter', $presenter->canvas === $canvas, 'not same');
    }

    public function testDiscardFrameReleasesSkiaCanvas(): void
    {
        skiaBridgeReset();
        $surface = new CanvasSurface(9, RenderBackend::Skia, new RecordingPresenter());
        $surface->resize(64, 32, 1.0);
        $canvas = $surface->beginFrame(0.0);
        \assert($canvas instanceof SkiaCanvas);

        $surface->discardFrame();
        check('CanvasSurface · discardFrame 释放 Skia 画布', \in_array('destroy', skiaCallOps(), true), \implode(',', skiaCallOps()));
        check('CanvasSurface · 丢弃后 handle 归零', !$canvas->isValid(), 'still valid');

        $surface->discardFrame();
        check(
            'CanvasSurface · discardFrame 幂等（第二次不再释放）',
            \count(\array_keys(skiaCallOps(), 'destroy', true)) === 1,
            \implode(',', skiaCallOps()),
        );
    }

    public function testEndFrameReleasesWhenPresenterThrows(): void
    {
        skiaBridgeReset();
        $surface = new CanvasSurface(10, RenderBackend::Skia, new ThrowingPresenter());
        $surface->resize(64, 32, 1.0);
        $canvas = $surface->beginFrame(0.0);
        \assert($canvas instanceof SkiaCanvas);

        $thrown = false;
        try {
            $surface->endFrame();
        } catch (\RuntimeException) {
            $thrown = true;
        }

        check('CanvasSurface · presenter 抛异常照常上抛', $thrown, 'not thrown');
        check('CanvasSurface · 上抛后画布仍被释放', !$canvas->isValid(), 'leaked');
    }
}

/** @internal 贴屏时抛异常（X11 桥失败 / 取像素 OOM 的形状） */
final class ThrowingPresenter implements SurfacePresenter
{
    public function present(int $windowHandle, SurfaceCanvas $canvas, int $width, int $height, ?Rect $damage = null): void
    {
        throw new \RuntimeException('present failed');
    }
}

/** @internal 只记录传给 presenter 的参数 */
final class RecordingPresenter implements SurfacePresenter
{
    public int $calls = 0;

    public ?SurfaceCanvas $canvas = null;

    public int $width = 0;

    public int $height = 0;

    public ?Rect $damage = null;

    public bool $hasDamageArg = false;

    public function present(int $windowHandle, SurfaceCanvas $canvas, int $width, int $height, ?Rect $damage = null): void
    {
        ++$this->calls;
        $this->canvas = $canvas;
        $this->width = $width;
        $this->height = $height;
        $this->damage = $damage;
        $this->hasDamageArg = \func_num_args() >= 5;
    }
}
