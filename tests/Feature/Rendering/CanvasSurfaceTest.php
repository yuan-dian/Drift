<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Rendering;

use Drift\Dev\Bench\FrameTaxApp;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Errors;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\DamageRegion;
use Drift\Geometry\Rect;
use Drift\Geometry\Size;
use Drift\Rendering\CanvasSurface;
use Drift\Rendering\PathGeometry;
use Drift\Rendering\RasterCanvas;
use Drift\Rendering\RenderBackend;
use Drift\Rendering\SkiaCanvas;
use Drift\Rendering\SurfaceCanvas;
use Drift\Rendering\SurfacePresenter;
use Drift\Widget\SizedBox;
use Drift\Widget\Widget;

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
        check('CanvasSurface · discardFrame 保留上下文（下次建画布复用资源表）', skiaContextDestroyCount() === 0, (string) skiaContextDestroyCount());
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

    public function testReleaseDisposesCanvasAndClearsRasterCache(): void
    {
        skiaBridgeReset();
        $surface = new CanvasSurface(11, RenderBackend::Skia, new RecordingPresenter());
        $surface->resize(64, 32, 1.0);
        $canvas = $surface->beginFrame(0.0);
        \assert($canvas instanceof SkiaCanvas);
        $surface->endFrame();
        $surface->rasterCache()->storePathGeometry('probe', new PathGeometry([]));

        $surface->release();
        check('CanvasSurface · release 释放 Skia 画布', !$canvas->isValid(), 'still valid');
        check('CanvasSurface · release 清空光栅缓存', $surface->rasterCache()->count() === 0, (string) $surface->rasterCache()->count());
        check('CanvasSurface · release 释放 Skia 上下文（资源表随窗口释放）', skiaContextDestroyCount() === 1, (string) skiaContextDestroyCount());

        $surface->release();
        check(
            'CanvasSurface · release 幂等（第二次不再释放）',
            \count(\array_keys(skiaCallOps(), 'destroy', true)) === 1 && skiaContextDestroyCount() === 1,
            \implode(',', skiaCallOps()),
        );
        $rebuilt = $surface->beginFrame(16.0, DamageRegion::full());
        check('CanvasSurface · release 后再 beginFrame 重建画布', $rebuilt instanceof SkiaCanvas && $rebuilt !== $canvas);
        $surface->endFrame();
        $surface->release();
        check('CanvasSurface · 重建后再次 release 释放新上下文', skiaContextDestroyCount() === 2, (string) skiaContextDestroyCount());
    }

    public function testContextCreateFailureRetriesOnNextFrame(): void
    {
        skiaBridgeReset();
        $GLOBALS['DRIFT_SMOKE_SKIA_FAIL_CONTEXT_CREATE'] = true;
        $surface = new CanvasSurface(13, RenderBackend::Skia, new RecordingPresenter());
        $surface->resize(64, 32, 1.0);

        $failed = $surface->beginFrame(0.0);
        check(
            'CanvasSurface · 上下文建失败时画布无效（不崩）',
            $failed instanceof SkiaCanvas && !$failed->isValid(),
            $failed instanceof SkiaCanvas && $failed->isValid() ? 'valid' : 'not skia',
        );
        check('CanvasSurface · 上下文建失败记一次尝试', skiaContextCreateCount() === 1, (string) skiaContextCreateCount());
        $surface->endFrame();

        $diagHits = static function (): int {
            $n = 0;
            foreach (Errors::recentDiagnostics() as $message) {
                if (\str_contains($message, '[DX] render/skia-context-failed')) {
                    $n++;
                }
            }

            return $n;
        };
        check('CanvasSurface · 上下文建失败留一条 [DX] render/skia-context-failed', $diagHits() === 1, 'hits=' . $diagHits());

        $failed2 = $surface->beginFrame(8.0);
        check(
            'CanvasSurface · 连续失败仍重试、不缓存失败，且只报一次',
            $failed2 instanceof SkiaCanvas && !$failed2->isValid()
                && skiaContextCreateCount() === 2 && $diagHits() === 1,
            'creates=' . skiaContextCreateCount() . ' hits=' . $diagHits(),
        );
        $surface->endFrame();

        unset($GLOBALS['DRIFT_SMOKE_SKIA_FAIL_CONTEXT_CREATE']);
        $recovered = $surface->beginFrame(16.0);
        check(
            'CanvasSurface · 下一帧重试上下文并恢复画布',
            $recovered instanceof SkiaCanvas && $recovered->isValid() && $recovered !== $failed,
            $recovered instanceof SkiaCanvas && $recovered->isValid() ? 'same canvas' : 'not valid',
        );
        check('CanvasSurface · 重试成功只多建一个上下文', skiaContextCreateCount() === 3, (string) skiaContextCreateCount());

        $surface->release();
        check('CanvasSurface · 恢复后的上下文随 release 释放', skiaContextDestroyCount() === 1, (string) skiaContextDestroyCount());
    }

    public function testWindowDestroyReleasesSurface(): void
    {
        skiaBridgeReset();
        $surface = new CanvasSurface(12, RenderBackend::Skia, new RecordingPresenter());
        $surface->resize(64, 32, 1.0);
        $app = new FrameTaxApp(static fn(): Widget => SizedBox::make()->size(20.0, 20.0));
        $tight = BoxConstraints::tight(new Size(64.0, 32.0));
        $app->attach($surface, $tight);
        $app->frame(0.0, $tight);
        $before = \in_array('destroy', skiaCallOps(), true);

        $app->willDestroy();
        check(
            'CanvasSurface · 关窗销毁释放表面画布',
            !$before && \in_array('destroy', skiaCallOps(), true),
            \implode(',', skiaCallOps()),
        );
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
