<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\Layout;

use Drift\Rendering\Canvas;

/**
 * 夹具：**该响**。手写了「平移后画子盒」那四行（收口前 10 处逐字重复的形状）。
 *
 * ★ 这条夹具存在的理由与规则本身一致：收口之后**它会再长回来** —— 下一个写
 *   容器的人（或下一个 AI）复制邻近容器的 `paintContent()` 是最自然的动作，
 *   而复制出来的东西看起来完全正确（`php -l` 过、测试过、画面也对，
 *   直到有人写反 `save`/`translate` 的顺序）。
 */
final class PaintShiftBad extends RenderBox
{
    /** @var list<RenderBox> */
    private array $children = [];

    public function addChild(RenderBox $child): void
    {
        $this->children[] = $child;
        $this->adoptChild($child);
    }

    public function visitChildren(callable $visitor): void
    {
        foreach ($this->children as $child) {
            $visitor($child);
        }
    }

    protected function paintContent(Canvas $canvas): void
    {
        foreach ($this->children as $child) {
            $canvas->save();
            $canvas->translate($child->offsetX(), $child->offsetY());
            $child->paintComposed($canvas);
            $canvas->restore();
        }
    }
}
