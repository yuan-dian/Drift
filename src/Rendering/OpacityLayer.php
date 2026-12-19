<?php
declare(strict_types=1);

namespace Drift\Rendering;

use Drift\Geometry\Rect;

/**
 * 不透明度层：整棵子层先离屏合成一次，再按 `opacity` 与下层混合（真组不透明度）。
 *
 * @api
 */
final class OpacityLayer extends Layer
{
    public function __construct(
        public Layer $child,
        public float $opacity = 1.0,
    ) {
    }

    public function bounds(): ?Rect
    {
        if ($this->opacity <= 0.0) {
            return null;
        }

        return $this->child->bounds();
    }

    public function replay(Canvas $canvas): void
    {
        $alpha = $this->opacity;
        if ($alpha >= 1.0) {
            $this->child->replay($canvas);

            return;
        }
        if ($alpha <= 0.0) {
            return;
        }

        $canvas->save();
        $canvas->pushLayer($alpha);
        $this->child->replay($canvas);
        $canvas->popLayer();
        $canvas->restore();
    }

    public function isEmpty(): bool
    {
        return $this->opacity <= 0.0 || $this->child->isEmpty();
    }

    public function containsOp(int $op, int $depth = 0): bool
    {
        $alpha = $this->opacity;
        if ($alpha <= 0.0) {
            return false;
        }
        if ($alpha < 1.0
            && ($op === DisplayList::OP_LAYER_PUSH || $op === DisplayList::OP_LAYER_POP
                || $op === DisplayList::OP_SAVE || $op === DisplayList::OP_RESTORE)
        ) {
            return true;
        }

        return $this->child->containsOp($op, $depth + 1);
    }

    public function countOp(int $op, int $depth = 0): int
    {
        $alpha = $this->opacity;
        if ($alpha <= 0.0) {
            return 0;
        }
        $n = 0;
        if ($alpha < 1.0
            && ($op === DisplayList::OP_LAYER_PUSH || $op === DisplayList::OP_LAYER_POP
                || $op === DisplayList::OP_SAVE || $op === DisplayList::OP_RESTORE)
        ) {
            $n = 1;
        }

        return $n + $this->child->countOp($op, $depth + 1);
    }
}
