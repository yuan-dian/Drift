<?php
declare(strict_types=1);

namespace Drift\Rendering;

use Drift\Geometry\Rect;

/**
 * 容器层：按序回放子层（子层之间不共享状态）。
 *
 * @api
 */
final class GroupLayer extends Layer
{
    /** @var list<Layer> */
    public array $children;

    /** @param list<Layer> $children */
    public function __construct(array $children = [])
    {
        $this->children = $children;
    }

    public function replay(Canvas $canvas): void
    {
        foreach ($this->children as $child) {
            $child->replay($canvas);
        }
    }

    public function bounds(): ?Rect
    {
        $acc = null;
        foreach ($this->children as $child) {
            $b = $child->bounds();
            if ($b === null) {
                return null;
            }
            $acc = $acc === null ? $b : $acc->union($b);
        }

        return $acc;
    }

    public function isEmpty(): bool
    {
        foreach ($this->children as $child) {
            if (!$child->isEmpty()) {
                return false;
            }
        }

        return true;
    }

    public function containsOp(int $op, int $depth = 0): bool
    {
        if ($depth > 32) {
            return false;
        }
        foreach ($this->children as $child) {
            if ($child->containsOp($op, $depth + 1)) {
                return true;
            }
        }

        return false;
    }

    public function countOp(int $op, int $depth = 0): int
    {
        if ($depth > 32) {
            return 0;
        }
        $n = 0;
        foreach ($this->children as $child) {
            $n += $child->countOp($op, $depth + 1);
        }

        return $n;
    }
}
