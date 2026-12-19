<?php
declare(strict_types=1);

namespace Drift\Rendering;

use Drift\Geometry\Rect;

/**
 * 路径裁剪层：子层按 `$path` 裁剪（与 `Canvas::pushClipPath()` 同语义）。
 *
 * @api
 */
final class ClipPathLayer extends Layer
{
    public function __construct(
        public Layer $child,
        public Path $path,
    ) {
    }

    public function replay(Canvas $canvas): void
    {
        $canvas->save();
        $canvas->pushClipPath($this->path);
        $this->child->replay($canvas);
        $canvas->popClip();
        $canvas->restore();
    }

    /** 保守取子层外接框（不求路径外接框：宁可大，缓存范围不裁墨） */
    public function bounds(): ?Rect
    {
        return $this->child->bounds();
    }

    public function containsOp(int $op, int $depth = 0): bool
    {
        if ($op === DisplayList::OP_SAVE || $op === DisplayList::OP_RESTORE
            || $op === DisplayList::OP_PUSH_CLIP_PATH || $op === DisplayList::OP_POP_CLIP
        ) {
            return true;
        }

        return $this->child->containsOp($op, $depth + 1);
    }

    public function countOp(int $op, int $depth = 0): int
    {
        $n = ($op === DisplayList::OP_SAVE || $op === DisplayList::OP_RESTORE
            || $op === DisplayList::OP_PUSH_CLIP_PATH || $op === DisplayList::OP_POP_CLIP) ? 1 : 0;

        return $n + $this->child->countOp($op, $depth + 1);
    }
}
