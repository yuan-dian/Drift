<?php
declare(strict_types=1);

namespace Drift\Rendering;

/**
 * 软光栅路径缓存：设备空间扫描线跨度表（每行已排序、互不相交），与颜色 / 渐变 / 裁剪无关。
 *
 * 每项 `[yMin, yMax, rows]`：`rows` 是 `y => list<[x0, x1]>`（未裁到当前裁剪 / 画布；
 * 绘制时再夹到当前裁剪与画布，所以换裁剪仍可命中同一几何）。
 *
 * @internal
 */
final class PathGeometry implements DeviceResource
{
    /**
     * @param list<array{int, int, array<int, list<array{int, int}>>}> $ops
     */
    public function __construct(public readonly array $ops)
    {
    }

    public function bytes(): int
    {
        $bytes = 64;
        foreach ($this->ops as $op) {
            $bytes += 16;
            foreach ($op[2] as $spans) {
                $bytes += 8 + \count($spans) * 16;
            }
        }

        return $bytes;
    }

    public function release(): void
    {
    }
}
