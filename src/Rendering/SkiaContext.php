<?php
declare(strict_types=1);

namespace Drift\Rendering;

use function drift_skia_context_create;
use function drift_skia_context_destroy;

/**
 * Skia 渲染上下文：一张表面（窗口）的设备级句柄宿主。
 *
 * 画布槽位、表面复用缓存与路径 / 图像 / 层图资源表都归上下文，窗口之间互不共享；
 * `CanvasSurface` 懒建一份、`release()` 时释放（连同名下画布与资源）。单独
 * `new SkiaCanvas(...)` 不传上下文时由画布自建一份并在 `dispose()` 释放。
 *
 * @internal 平台实现；应用只认 `RenderSurface`
 */
final class SkiaContext
{
    /** 0 = 创建失败（与画布句柄同约定：后续调用静默跳过，不是应用该崩） */
    private int $handle;

    private function __construct(int $handle)
    {
        $this->handle = $handle;
    }

    public static function create(): self
    {
        return new self(drift_skia_context_create());
    }

    public function handle(): int
    {
        return $this->handle;
    }

    public function isValid(): bool
    {
        return $this->handle !== 0;
    }

    /** 释放上下文（连同名下画布与资源）。幂等。 */
    public function dispose(): void
    {
        if ($this->handle !== 0) {
            drift_skia_context_destroy($this->handle);
            $this->handle = 0;
        }
    }
}
