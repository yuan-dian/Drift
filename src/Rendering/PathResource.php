<?php
declare(strict_types=1);

namespace Drift\Rendering;

use function drift_skia_release_path;

/**
 * Skia 侧已建好的 `SkPath` 句柄。
 *
 * @internal
 */
final class PathResource implements DeviceResource
{
    public function __construct(
        public readonly int $pathId,
        public readonly int $bytes,
    ) {
    }

    public function bytes(): int
    {
        return $this->bytes;
    }

    public function release(): void
    {
        if ($this->pathId !== 0 && \function_exists('drift_skia_release_path')) {
            drift_skia_release_path($this->pathId);
        }
    }
}
