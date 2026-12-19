<?php
declare(strict_types=1);

namespace Drift\Rendering;

use Drift\Geometry\Rect;

/**
 * 画面叶子层：持有录好的 `DisplayList`。重录时只替换 `$picture`，层对象身份不变。
 *
 * @api
 */
final class PictureLayer extends Layer
{
    public function __construct(
        public DisplayList $picture,
    ) {
    }

    public function replay(Canvas $canvas): void
    {
        $canvas->drawPicture($this->picture);
    }

    public function bounds(): ?Rect
    {
        return $this->picture->bounds();
    }

    public function isEmpty(): bool
    {
        return $this->picture->count() === 0;
    }

    public function containsOp(int $op, int $depth = 0): bool
    {
        return $this->picture->containsOp($op, $depth);
    }

    public function countOp(int $op, int $depth = 0): int
    {
        return $this->picture->countOp($op, $depth);
    }
}
