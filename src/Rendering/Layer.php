<?php
declare(strict_types=1);

namespace Drift\Rendering;

use Drift\Geometry\Rect;

/**
 * 场景图层节点：保留式图层树的节点。属性可变（改属性不重录画面），
 * 内容只在脏时重录；回放按本层属性作用于画布后递归子层。
 *
 * @api
 */
abstract class Layer
{
    abstract public function replay(Canvas $canvas): void;

    public function isEmpty(): bool
    {
        return false;
    }

    /**
     * 本层内容在自身局部坐标里的保守外接框；`null` = 空层或定不了界。
     * 光栅缓存与命令流外接框用它定界；变换 / 裁剪层按自身语义换算。
     */
    public function bounds(): ?Rect
    {
        return null;
    }

    /** 命令流（含子层）里有没有某种 op */
    public function containsOp(int $op, int $depth = 0): bool
    {
        return false;
    }

    /** 命令流（含子层）里某种 op 的条数 */
    public function countOp(int $op, int $depth = 0): int
    {
        return 0;
    }
}
