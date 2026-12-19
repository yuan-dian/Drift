<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Rendering;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\DamageRegion;
use Drift\Geometry\Rect;
use Drift\Rendering\CanvasSurface;
use Drift\Rendering\Color;
use Drift\Rendering\Paint;
use Drift\Rendering\RasterCanvas;
use Drift\Rendering\RenderBackend;
use Drift\Rendering\SurfaceCanvas;
use Drift\Rendering\SurfacePresenter;

/**
 * CPU 档设备：持久后缓冲 + 按损伤清屏 + 呈现给 Presenter 的物理损伤矩形。
 *
 * ★ 判据落在像素与呈现参数两侧：只验"damage 非空"会奖励清屏仍整幅的实现；
 *   只验像素会放过"损伤没交给平台"。
 */
final class CpuRenderDeviceTest extends SmokeTestCase
{
    public function testPartialFrameClearsOnlyDamageAndPreservesRest(): void
    {
        $presenter = new DamageCapturingPresenter();
        $surface = new CanvasSurface(11, RenderBackend::Soft, $presenter);
        $surface->resize(100, 100, 1.0);

        check('CpuRenderDevice · 首帧前必须整帧', !$surface->supportsDamage());

        $canvas = $surface->beginFrame(0.0, DamageRegion::full());
        $canvas->drawRect(new Rect(0.0, 0.0, 100.0, 100.0), Paint::fill(Color::fromRgb(255, 0, 0)));
        $surface->endFrame();
        check('CpuRenderDevice · 整帧呈现 damage 为 null', $presenter->lastDamage === null && $presenter->calls === 1);
        check('CpuRenderDevice · 整帧后支持损伤', $surface->supportsDamage());

        $canvas = $surface->beginFrame(16.0, DamageRegion::of(new Rect(10.0, 10.0, 20.0, 20.0)));
        check('CpuRenderDevice · 局部帧复用同一张持久画布', $canvas === $presenter->lastCanvas);
        check('CpuRenderDevice · Soft 后端产出 RasterCanvas', $canvas instanceof RasterCanvas);
        if ($canvas instanceof RasterCanvas) {
            check(
                'CpuRenderDevice · 损伤区已清成底色',
                $this->isColor($canvas->pixelAt(15, 15), 255, 255, 255),
                $this->fmt($canvas->pixelAt(15, 15)),
            );
            check(
                'CpuRenderDevice · 损伤区外保留上一帧像素',
                $this->isColor($canvas->pixelAt(50, 50), 255, 0, 0),
                $this->fmt($canvas->pixelAt(50, 50)),
            );
        }
        $surface->endFrame();
        check(
            'CpuRenderDevice · 局部帧把损伤矩形交给 Presenter',
            $presenter->lastDamage !== null
                && $presenter->lastDamage->left === 10.0 && $presenter->lastDamage->top === 10.0
                && $presenter->lastDamage->width === 20.0 && $presenter->lastDamage->height === 20.0,
            $presenter->lastDamage === null ? 'null' : $this->fmt($presenter->lastDamage),
        );
    }

    public function testDeviceDamageScalesOutwardAndClampsToSurface(): void
    {
        $presenter = new DamageCapturingPresenter();
        $surface = new CanvasSurface(12, RenderBackend::Soft, $presenter);
        $surface->resize(100, 100, 2.0);

        $surface->beginFrame(0.0, DamageRegion::full());
        $surface->endFrame();

        // 逻辑 (10,10,5,5) × dpr 2 = 物理 (20,20,10,10)
        $surface->beginFrame(16.0, DamageRegion::of(new Rect(10.0, 10.0, 5.0, 5.0)));
        $surface->endFrame();
        $d = $presenter->lastDamage;
        check(
            'CpuRenderDevice · 逻辑损伤外扩到物理像素',
            $d !== null && $d->left === 20.0 && $d->top === 20.0 && $d->width === 10.0 && $d->height === 10.0,
            $d === null ? 'null' : $this->fmt($d),
        );

        // 越过表面边界的损伤被夹进物理表面（100×100）
        $surface->beginFrame(32.0, DamageRegion::of(new Rect(40.0, 40.0, 30.0, 30.0)));
        $surface->endFrame();
        $d = $presenter->lastDamage;
        check(
            'CpuRenderDevice · 越界损伤夹进表面',
            $d !== null && $d->left === 80.0 && $d->top === 80.0 && $d->right() === 100.0 && $d->bottom() === 100.0,
            $d === null ? 'null' : $this->fmt($d),
        );
    }

    public function testBackgroundResizeAndDiscardForceFullFrame(): void
    {
        $presenter = new DamageCapturingPresenter();
        $surface = new CanvasSurface(13, RenderBackend::Soft, $presenter);
        $surface->resize(60, 60, 1.0);
        $first = $surface->beginFrame(0.0, DamageRegion::full());
        $surface->endFrame();
        check('CpuRenderDevice · 首帧建立画布', $first instanceof RasterCanvas);

        $surface->setBackground(Color::fromRgb(10, 20, 30));
        check('CpuRenderDevice · 换底色后下一帧必须整帧', !$surface->supportsDamage());
        $canvas = $surface->beginFrame(16.0, DamageRegion::of(new Rect(0.0, 0.0, 5.0, 5.0)));
        $surface->endFrame();
        check('CpuRenderDevice · 换底色呈现整帧', $presenter->lastDamage === null);
        check(
            'CpuRenderDevice · 换底色整幅清成新底色',
            $canvas instanceof RasterCanvas && $this->isColor($canvas->pixelAt(50, 50), 10, 20, 30),
            $canvas instanceof RasterCanvas ? $this->fmt($canvas->pixelAt(50, 50)) : 'n/a',
        );

        $surface->resize(80, 60, 1.0);
        check('CpuRenderDevice · resize 后下一帧必须整帧', !$surface->supportsDamage());
        $canvas = $surface->beginFrame(32.0, DamageRegion::of(new Rect(0.0, 0.0, 5.0, 5.0)));
        $surface->endFrame();
        check(
            'CpuRenderDevice · resize 重建画布且整帧呈现',
            $presenter->lastDamage === null && $canvas !== $first
                && $canvas instanceof RasterCanvas && $canvas->width() === 80 && $canvas->height() === 60,
        );

        $surface->beginFrame(48.0, DamageRegion::full());
        $surface->discardFrame();
        check('CpuRenderDevice · discardFrame 后下一帧必须整帧', !$surface->supportsDamage());
        $rebuilt = $surface->beginFrame(64.0, DamageRegion::full());
        $surface->endFrame();
        check('CpuRenderDevice · discardFrame 释放后重建新画布', $rebuilt !== $canvas);
    }

    private function isColor(Color $c, int $r, int $g, int $b): bool
    {
        return $c->r === $r && $c->g === $g && $c->b === $b && $c->a === 255;
    }

    private function fmt(object $rect): string
    {
        if ($rect instanceof Rect) {
            return \sprintf('%g,%g,%g,%g', $rect->left, $rect->top, $rect->width, $rect->height);
        }
        if ($rect instanceof Color) {
            return \sprintf('%d,%d,%d,%d', $rect->r, $rect->g, $rect->b, $rect->a);
        }

        return \get_class($rect);
    }
}

/** @internal 记录每次呈现的画布 / 损伤矩形 */
final class DamageCapturingPresenter implements SurfacePresenter
{
    public int $calls = 0;

    public ?SurfaceCanvas $lastCanvas = null;

    public ?Rect $lastDamage = null;

    public function present(int $windowHandle, SurfaceCanvas $canvas, int $width, int $height, ?Rect $damage = null): void
    {
        ++$this->calls;
        $this->lastCanvas = $canvas;
        $this->lastDamage = $damage;
    }
}
