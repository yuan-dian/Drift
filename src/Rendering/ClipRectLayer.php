<?php
declare(strict_types=1);

namespace Drift\Rendering;

use Drift\Geometry\Rect;

/**
 * 矩形裁剪层：子层按 `$rect`（当前坐标系下的逻辑矩形）裁剪。
 *
 * @api
 */
final class ClipRectLayer extends Layer
{
    public function __construct(
        public Layer $child,
        public Rect $rect,
    ) {
    }

    public function replay(Canvas $canvas): void
    {
        $canvas->save();
        $canvas->pushClip($this->rect);
        $this->child->replay($canvas);
        $canvas->popClip();
        $canvas->restore();
    }

    public function bounds(): ?Rect
    {
        $b = $this->child->bounds();
        if ($b === null) {
            return null;
        }
        $rect = $this->rect;
        $clipped = $b->intersect($rect);

        return $clipped->isEmpty() ? null : $clipped;
    }

    public function isEmpty(): bool
    {
        return $this->rect->isEmpty() || $this->child->isEmpty();
    }

    public function containsOp(int $op, int $depth = 0): bool
    {
        if ($op === DisplayList::OP_SAVE || $op === DisplayList::OP_RESTORE
            || $op === DisplayList::OP_PUSH_CLIP || $op === DisplayList::OP_POP_CLIP
        ) {
            return true;
        }

        return $this->child->containsOp($op, $depth + 1);
    }

    public function countOp(int $op, int $depth = 0): int
    {
        $n = ($op === DisplayList::OP_SAVE || $op === DisplayList::OP_RESTORE
            || $op === DisplayList::OP_PUSH_CLIP || $op === DisplayList::OP_POP_CLIP) ? 1 : 0;

        return $n + $this->child->countOp($op, $depth + 1);
    }
}
