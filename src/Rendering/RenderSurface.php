<?php

declare(strict_types=1);

namespace Drift\Rendering;

use Drift\Geometry\DamageRegion;

/**
 * 渲染表面：每窗口一个，抽象 swapchain / present。
 *
 * 表面与 RenderObject 树互不认识：测试里手搓 `RasterCanvas` 就能跑完整渲染。
 *
 * @api platform
 */
interface RenderSurface
{
    /** 物理像素尺寸 + dpr（量化只在这里发生） */
    public function resize(int $width, int $height, float $dpr): void;

    /**
     * 设置每帧清屏的底色（默认白）。
     *
     * ★ 底色改的是"画出来是什么像素"，归表面；整窗 alpha / 背后材质改的是合成器
     *   怎么合成已画好的像素，归 `WindowMaterial`。挪进窗口抽象会让"后端可换"漏掉。
     * ★ 允许运行中改（主题切换 / 拖透明度滑杆）：实现必须每帧生效，不能只在构造时读一次。
     */
    public function setBackground(Color $color): void;

    /** 表面能力表（录制 Scene 时就要知道，不能等 beginFrame 之后） */
    public function capabilities(): CapabilityTable;

    /**
     * 本帧能否按损伤局部重绘：跨帧保留像素的表面为 true；
     * 无状态测试面，或设备下一帧必须整帧重建（resize / 换底色 / 丢弃后）为 false。
     */
    public function supportsDamage(): bool;

    /**
     * 返回本帧画布；`timestampMs` 由 `FrameClock` 注入，不读环境时钟。
     * `$damage` 为窗口逻辑坐标的损伤区；`null` = 整帧（清全屏、整帧重放）。
     */
    public function beginFrame(float $timestampMs, ?DamageRegion $damage = null): Canvas;

    /** present */
    public function endFrame(): void;

    /**
     * 丢弃本帧：不贴屏，只释放画布资源。
     *
     * ★ 绘制途中抛异常时由帧循环调用。不能改调 `endFrame()` —— 那会把半帧贴出去。
     * ★ 与 `endFrame()` 互斥且幂等：本帧没画过或已收尾 ⇒ 空操作。
     */
    public function discardFrame(): void;

    /**
     * 释放表面持有的原生资源与光栅缓存（窗口销毁时由壳调用）。
     *
     * 幂等；释放后再 `beginFrame()` 会重建画布并整帧重画。
     */
    public function release(): void;
}
