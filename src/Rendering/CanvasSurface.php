<?php
declare(strict_types=1);

namespace Drift\Rendering;

use Drift\Geometry\DamageRegion;

/**
 * 渲染表面的平台适配：把 resize / 底色 / 帧生命周期委托给 `RenderDevice`。
 *
 * 平台只装配后端、设备与 `SurfacePresenter`，不再各写一份清屏/呈现。
 * 释放由设备统一负责（`SurfaceCanvas::dispose()` 幂等）。
 *
 * @internal 平台实现；应用只认 `RenderSurface`
 */
final class CanvasSurface implements RenderSurface
{
    private readonly RenderDevice $device;

    public function __construct(
        int $windowHandle,
        private readonly RenderBackend $backend,
        SurfacePresenter $presenter,
    ) {
        $this->device = new CpuRenderDevice($windowHandle, $backend, $presenter);
    }

    /** 解析后的后端（探针与诊断用） */
    public function backend(): RenderBackend
    {
        return $this->backend;
    }

    /** @internal 设备（诊断与测试用） */
    public function device(): RenderDevice
    {
        return $this->device;
    }

    public function resize(int $width, int $height, float $dpr): void
    {
        $this->device->resize($width, $height, $dpr);
    }

    public function setBackground(Color $color): void
    {
        $this->device->setBackground($color);
    }

    public function capabilities(): CapabilityTable
    {
        return $this->device->capabilities();
    }

    public function supportsDamage(): bool
    {
        return !$this->device->needsFullFrame();
    }

    public function beginFrame(float $timestampMs, ?DamageRegion $damage = null): SurfaceCanvas
    {
        return $this->device->beginFrame($timestampMs, $damage);
    }

    public function endFrame(): void
    {
        $this->device->endFrame();
    }

    public function discardFrame(): void
    {
        $this->device->discardFrame();
    }
}
