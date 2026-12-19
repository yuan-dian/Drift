<?php
declare(strict_types=1);

namespace Drift\Rendering;

/**
 * 软光栅图像缓存：按目标设备尺寸最近邻采样后的紧凑 RGBA（未预乘）。
 *
 * @internal
 */
final class ImageTile implements DeviceResource
{
    public function __construct(
        public readonly int $width,
        public readonly int $height,
        public readonly string $pixels,
        public readonly bool $opaque,
    ) {
    }

    public function bytes(): int
    {
        return $this->width * $this->height * 4;
    }

    public function release(): void
    {
    }
}
