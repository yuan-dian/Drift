<?php
declare(strict_types=1);

namespace Drift\Rendering;

use Drift\Geometry\Matrix2D;
use Drift\Geometry\Rect;

/**
 * 变换层：子层位置偏移（父坐标里的 `offsetX/offsetY`）、合成平移（`dx/dy`）
 * 与仿射矩阵。全为恒等时直接回放子层，不多一条画布命令。
 *
 * @api
 */
final class TransformLayer extends Layer
{
    public function __construct(
        public Layer $child,
        public float $offsetX = 0.0,
        public float $offsetY = 0.0,
        public ?Matrix2D $matrix = null,
        public float $dx = 0.0,
        public float $dy = 0.0,
    ) {
    }

    public function bounds(): ?Rect
    {
        $b = $this->child->bounds();
        if ($b === null) {
            return null;
        }
        // 与 replay() 同序：先父坐标偏移，再矩阵，最后合成平移
        if ($this->offsetX !== 0.0 || $this->offsetY !== 0.0) {
            $b = $b->translate($this->offsetX, $this->offsetY);
        }
        if ($this->matrix !== null) {
            $b = $this->matrix->applyRect($b);
        }
        if ($this->dx !== 0.0 || $this->dy !== 0.0) {
            $b = $b->translate($this->dx, $this->dy);
        }

        return $b;
    }

    public function replay(Canvas $canvas): void
    {
        if ($this->matrix === null
            && $this->dx === 0.0 && $this->dy === 0.0
            && $this->offsetX === 0.0 && $this->offsetY === 0.0
        ) {
            $this->child->replay($canvas);

            return;
        }

        $canvas->save();
        if ($this->offsetX !== 0.0 || $this->offsetY !== 0.0) {
            $canvas->translate($this->offsetX, $this->offsetY);
        }
        if ($this->matrix !== null) {
            $canvas->transform($this->matrix);
        }
        if ($this->dx !== 0.0 || $this->dy !== 0.0) {
            $canvas->translate($this->dx, $this->dy);
        }
        $this->child->replay($canvas);
        $canvas->restore();
    }

    public function isEmpty(): bool
    {
        return $this->child->isEmpty();
    }

    private function isIdentity(): bool
    {
        return $this->matrix === null
            && $this->dx === 0.0 && $this->dy === 0.0
            && $this->offsetX === 0.0 && $this->offsetY === 0.0;
    }

    public function containsOp(int $op, int $depth = 0): bool
    {
        if (!$this->isIdentity()) {
            if ($op === DisplayList::OP_SAVE || $op === DisplayList::OP_RESTORE) {
                return true;
            }
            if ($op === DisplayList::OP_TRANSLATE
                && ($this->offsetX !== 0.0 || $this->offsetY !== 0.0 || $this->dx !== 0.0 || $this->dy !== 0.0
                    || ($this->matrix !== null && $this->matrix->isTranslationOnly()))
            ) {
                return true;
            }
            if ($op === DisplayList::OP_TRANSFORM
                && $this->matrix !== null && !$this->matrix->isTranslationOnly()
            ) {
                return true;
            }
        }

        return $this->child->containsOp($op, $depth + 1);
    }

    public function countOp(int $op, int $depth = 0): int
    {
        $n = 0;
        if (!$this->isIdentity()) {
            if ($op === DisplayList::OP_SAVE || $op === DisplayList::OP_RESTORE) {
                $n = 1;
            } elseif ($op === DisplayList::OP_TRANSLATE) {
                if ($this->offsetX !== 0.0 || $this->offsetY !== 0.0) {
                    $n++;
                }
                if ($this->dx !== 0.0 || $this->dy !== 0.0) {
                    $n++;
                }
                if ($this->matrix !== null && $this->matrix->isTranslationOnly()) {
                    $n++;
                }
            } elseif ($op === DisplayList::OP_TRANSFORM) {
                if ($this->matrix !== null && !$this->matrix->isTranslationOnly()) {
                    $n = 1;
                }
            }
        }

        return $n + $this->child->countOp($op, $depth + 1);
    }
}
