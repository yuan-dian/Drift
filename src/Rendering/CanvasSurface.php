<?php
declare(strict_types=1);

namespace Drift\Rendering;

use Drift\Diagnostics;
use Drift\Geometry\DamageRegion;
use Drift\Geometry\Rect;
use Drift\Geometry\Scale;

/**
 * CPU 档渲染表面：一张跨帧复用的后缓冲 + 设备级光栅资源表，按损伤清屏并呈现。
 *
 * 局部帧只清损伤区，未清区域保留上一帧像素；整帧（首帧 / resize / 换底色 /
 * 丢弃后重建 / 布局帧）清全屏。呈现给 Presenter 的损伤矩形是**物理像素**。
 * 窗口销毁时由 `AppShell::willDestroy()` 调 `release()` 释放画布与缓存。
 *
 * @internal 平台实现；应用只认 `RenderSurface`
 */
final class CanvasSurface implements RenderSurface
{
    private int $width = 0;

    private int $height = 0;

    private float $dpr = 1.0;

    private Color $background;

    private ?SurfaceCanvas $canvas = null;

    private ?CapabilityTable $caps = null;

    private ?DamageRegion $frameDamage = null;

    private bool $needsFull = true;

    /** 光栅缓存：层瓦片 / 字形掩码 / 图像 / 路径跨帧复用（随表面释放，不归进程） */
    private readonly RasterCache $rasterCache;

    /** Skia 渲染上下文：懒建（首次造画布），`release()` 随表面释放 */
    private ?SkiaContext $skiaContext = null;

    public function __construct(
        private readonly int $windowHandle,
        private readonly RenderBackend $backend,
        private readonly SurfacePresenter $presenter,
    ) {
        $this->background = Color::white();
        $this->rasterCache = new RasterCache();
    }

    /** 解析后的后端（探针与诊断用） */
    public function backend(): RenderBackend
    {
        return $this->backend;
    }

    /** @internal 光栅缓存（量具 / 测试读命中与淘汰；应用不直接碰） */
    public function rasterCache(): RasterCache
    {
        return $this->rasterCache;
    }

    public function resize(int $width, int $height, float $dpr): void
    {
        $width = \max(0, $width);
        $height = \max(0, $height);
        $dpr = $dpr > 0.0 ? $dpr : 1.0;
        if ($width === $this->width && $height === $this->height && $dpr === $this->dpr) {
            return;
        }
        $this->width = $width;
        $this->height = $height;
        $this->dpr = $dpr;
        $this->releaseCanvas();
    }

    public function setBackground(Color $color): void
    {
        if ($this->background->equals($color)) {
            return;
        }
        $this->background = $color;
        $this->needsFull = true;
    }

    public function capabilities(): CapabilityTable
    {
        $profile = $this->backend === RenderBackend::Skia
            ? CanvasCapabilities::PROFILE_SKIA_CPU
            : CanvasCapabilities::PROFILE_SOFT_RASTER;

        return $this->caps ??= CanvasCapabilities::forProfile($profile);
    }

    public function supportsDamage(): bool
    {
        return !$this->needsFull;
    }

    public function beginFrame(float $timestampMs, ?DamageRegion $damage = null): SurfaceCanvas
    {
        $fresh = false;
        if ($this->canvas === null || !$this->canvas->isValid()) {
            $this->canvas = $this->createCanvas();
            $fresh = true;
            $this->needsFull = true;
        }
        $canvas = $this->canvas;

        $full = $this->needsFull || $damage === null || $damage->isFull() || $damage->isEmpty();
        if ($full) {
            if (!$fresh) {
                $canvas->clearRegion($this->fullRect(), $this->background);
            }
            $this->frameDamage = null;
        } else {
            foreach ($damage->rects as $rect) {
                $canvas->clearRegion($rect, $this->background);
            }
            $this->frameDamage = $damage;
        }
        $this->needsFull = false;

        return $canvas;
    }

    public function endFrame(): void
    {
        $canvas = $this->canvas;
        if ($canvas === null) {
            return;
        }
        $damage = $this->deviceDamage($this->frameDamage);
        $this->frameDamage = null;
        try {
            $this->presenter->present($this->windowHandle, $canvas, $this->width, $this->height, $damage);
        } catch (\Throwable $e) {
            $this->releaseCanvas();
            throw $e;
        }
    }

    public function discardFrame(): void
    {
        $this->frameDamage = null;
        $this->releaseCanvas();
    }

    public function release(): void
    {
        $this->frameDamage = null;
        $this->releaseCanvas();
        $this->rasterCache->clear();
        $context = $this->skiaContext;
        $this->skiaContext = null;
        if ($context !== null) {
            $context->dispose();
        }
    }

    private function releaseCanvas(): void
    {
        $canvas = $this->canvas;
        $this->canvas = null;
        $this->needsFull = true;
        if ($canvas !== null) {
            $canvas->dispose();
        }
    }

    private function createCanvas(): SurfaceCanvas
    {
        $scale = Scale::of($this->dpr);

        if ($this->backend === RenderBackend::Skia) {
            $context = $this->skiaContext;
            if ($context === null || !$context->isValid()) {
                // 上下文建失败（句柄 0）不留成粘性状态：下一帧再试一次，别让一次 OOM 把窗口永久画不出来
                $context = SkiaContext::create();
                $this->skiaContext = $context;
                if (!$context->isValid()) {
                    Diagnostics::degraded(
                        'render/skia-context-failed',
                        'Skia 上下文创建失败（桥返回句柄 0）；下一帧重试，不缓存失败。',
                    );
                }
            }

            return new SkiaCanvas($this->width, $this->height, $this->background, $scale, $this->rasterCache, $context);
        }

        return new RasterCanvas($this->width, $this->height, $this->background, $scale, $this->rasterCache);
    }

    private function fullRect(): Rect
    {
        return new Rect(0.0, 0.0, (float) $this->width / $this->dpr, (float) $this->height / $this->dpr);
    }

    /** 损伤外接框 → 物理像素（外扩取整 + 夹进表面）；空框返回 zero（presenter 跳过贴屏） */
    private function deviceDamage(?DamageRegion $damage): ?Rect
    {
        if ($damage === null || $damage->isFull()) {
            return null;
        }
        $bounds = $damage->bounds();
        if ($bounds === null) {
            return Rect::zero();
        }
        $device = Scale::of($this->dpr)->outwardRect($bounds);
        $left = \max(0.0, $device->left);
        $top = \max(0.0, $device->top);
        $right = \min((float) $this->width, $device->right());
        $bottom = \min((float) $this->height, $device->bottom());
        if ($right <= $left || $bottom <= $top) {
            return Rect::zero();
        }

        return Rect::fromLtrb($left, $top, $right, $bottom);
    }
}
