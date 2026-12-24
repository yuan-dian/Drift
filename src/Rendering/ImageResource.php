<?php
declare(strict_types=1);

namespace Drift\Rendering;

use function drift_skia_release_image;

/**
 * Skia 侧已上传的 `SkImage` 句柄（设备资源表拥有，逐出即释放）。
 *
 * @internal
 */
final class ImageResource implements DeviceResource
{
    public function __construct(
        public readonly int $context,
        public readonly int $imageId,
        public readonly int $width,
        public readonly int $height,
    ) {
    }

    public function bytes(): int
    {
        return $this->width * $this->height * 4;
    }

    public function release(): void
    {
        if ($this->context !== 0 && $this->imageId !== 0 && \function_exists('drift_skia_release_image')) {
            drift_skia_release_image($this->context, $this->imageId);
        }
    }
}
