<?php
declare(strict_types=1);

namespace Drift\Rendering;

use function drift_skia_release_layer_image;

/**
 * 一张已光栅化的命令流位图（设备像素，预乘 RGBA）。
 *
 * 软光栅持像素串，Skia 持桥侧 image id —— 两边同一份账本，画布自己解释自己的载荷。
 *
 * @internal 只由 `RasterCache` 与两个画布的 `drawPicture()` 使用
 */
final class RasterTile implements DeviceResource
{
    public function __construct(
        public readonly int $width,
        public readonly int $height,
        /** 全不透明（软光栅可整行拷贝，跳过逐像素混合） */
        public readonly bool $opaque,
        /** 软光栅：预乘 RGBA 串；Skia 为空串 */
        public readonly string $pixels,
        /** Skia：桥侧 image id；软光栅 0 */
        public readonly int $image,
        /** Skia：所属上下文句柄（释放层位图用）；软光栅 0 */
        public readonly int $context = 0,
    ) {
    }

    public function bytes(): int
    {
        return $this->width * $this->height * 4;
    }

    public function release(): void
    {
        if ($this->context !== 0 && $this->image !== 0 && \function_exists('drift_skia_release_layer_image')) {
            drift_skia_release_layer_image($this->context, $this->image);
        }
    }
}
