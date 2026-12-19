<?php
declare(strict_types=1);

namespace Drift\Rendering;

use Drift\Geometry\Rect;

/**
 * 可上屏画布的资源与呈现契约：设备持有一张持久画布（跨帧复用），Presenter 只认这份契约。
 *
 * ★ 与 `Canvas` 分开：`RecordingCanvas` 是命令录制器，没有原生资源、也不上屏。
 * ★ `nativeHandle()` 返回非 null 时走平台零拷贝直贴；否则用 `toRgba()` 整块上传。
 * ★ `dispose()` 幂等，归设备调用（resize / 丢弃 / 释放），Presenter 不再释放。
 *
 * @api extension
 */
interface SurfaceCanvas extends Canvas
{
    /**
     * 把逻辑矩形区域重置为底色（替换而非混合，不受当前裁剪影响）。
     * 局部帧只清损伤区，未清区域保留上一帧像素。
     */
    public function clearRegion(Rect $rect, Color $color): void;

    /** 原生资源可用吗；`false` ⇒ 本帧不贴屏，直接释放 */
    public function isValid(): bool;

    /** 原生呈现句柄；`null` = 没有直贴路径，走 RGBA 上传 */
    public function nativeHandle(): ?int;

    /** 原始 RGBA 字节流（行优先，每像素 4 字节） */
    public function toRgba(): string;

    /** 释放原生资源（幂等） */
    public function dispose(): void;
}
