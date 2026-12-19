<?php
declare(strict_types=1);

namespace Drift\Rendering;

/**
 * 可上屏画布的资源与呈现契约：表面每帧造一张，Presenter 只认这份契约。
 *
 * ★ 与 `Canvas` 分开：`RecordingCanvas` 是命令录制器，没有原生资源、也不上屏。
 * ★ `nativeHandle()` 返回非 null 时走平台零拷贝直贴；否则用 `toRgba()` 整块上传。
 * ★ `dispose()` 幂等：Presenter 正常路径与表面兜底都会调用，重复调用无副作用。
 *
 * @api extension
 */
interface SurfaceCanvas extends Canvas
{
    /** 原生资源可用吗；`false` ⇒ 本帧不贴屏，直接释放 */
    public function isValid(): bool;

    /** 原生呈现句柄；`null` = 没有直贴路径，走 RGBA 上传 */
    public function nativeHandle(): ?int;

    /** 原始 RGBA 字节流（行优先，每像素 4 字节） */
    public function toRgba(): string;

    /** 释放原生资源（幂等） */
    public function dispose(): void;
}
