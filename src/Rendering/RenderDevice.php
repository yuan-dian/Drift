<?php
declare(strict_types=1);

namespace Drift\Rendering;

use Drift\Geometry\DamageRegion;

/**
 * 渲染设备：后端资源与帧生命周期的宿主。
 *
 * CPU 档 = 持久后缓冲 + 能力协商 + 按损伤清屏/呈现；GPU 档后续实现同一契约。
 * 帧节奏归壳的帧时钟，设备只回答 begin/end/discard。
 *
 * @api extension
 */
interface RenderDevice
{
    /** 当前执行档位（`skia-cpu` / `soft-raster` / 将来 GPU 档） */
    public function profile(): string;

    public function capabilities(): CapabilityTable;

    /** 物理像素尺寸 + dpr；尺寸或 dpr 变化会丢弃后缓冲，下帧整帧重画 */
    public function resize(int $width, int $height, float $dpr): void;

    public function setBackground(Color $color): void;

    /** 下一帧是否必须整帧重建（resize / 换底色 / 丢弃后重建） */
    public function needsFullFrame(): bool;

    /** 开始一帧：按损伤区清底色（`null` = 整帧），返回持久画布 */
    public function beginFrame(float $timestampMs, ?DamageRegion $damage): SurfaceCanvas;

    /** 结束一帧：把损伤区交给平台贴屏 */
    public function endFrame(): void;

    /** 丢弃本帧：不贴屏，释放后缓冲（下帧重建并整帧重画） */
    public function discardFrame(): void;

    /** 设备丢失（CPU 档恒 false；GPU 档在上下文丢失后置位） */
    public function isLost(): bool;

    /** 释放设备资源（窗口关闭） */
    public function release(): void;
}
