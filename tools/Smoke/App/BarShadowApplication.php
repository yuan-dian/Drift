<?php
declare(strict_types=1);

namespace Drift\Dev\Smoke\App;

use Drift\App\Application;
use Drift\Layout\RenderScrollView;
use Drift\Widget\Column;
use Drift\Widget\Element;
use Drift\Widget\ScrollView;
use Drift\Widget\SizedBox;
use Drift\Widget\Text;
use Drift\Widget\Widget;

/**
 * 滚动条被内层**挡住**的夹具：内层装得下（没有条），却整条盖在外层的条上。
 *
 * ```text
 * ScrollView（外层，长）              ← 唯一真画条的那根
 *   Column
 *     SizedBox 300×120
 *       ScrollView（2 行，装得下）     ← 盖住外层右缘 120px，自己一条都没有
 *     60 行填充
 * ```
 *
 * ★ 存在理由：条命中若只问**最近**一个 `Scrollable`，答的是"这里没有条" ——
 *   而屏幕上明明画着外层那根。这个夹具让"最近一个没有条"与"外层有条"同时成立，
 *   单层夹具下两者表现一样（都只有一根条），测不出区别。
 *
 * @internal 测试夹具
 */
final class BarShadowApplication extends Application
{
    /** 填充行数：远多于视口 ⇒ 外层 maxScroll 恒 > 0 */
    private const ROWS = 60;

    public function buildRoot(): Widget
    {
        $children = [
            SizedBox::make(ScrollView::make(Column::make()->children([
                Text::make('short 0'),
                Text::make('short 1'),
            ])))->size(300.0, 120.0),
        ];

        for ($i = 0; $i < self::ROWS; ++$i) {
            $children[] = Text::make('row ' . $i);
        }

        return ScrollView::make(Column::make()->children($children));
    }

    /** 外层（有条的那根） */
    public function outerBox(): ?RenderScrollView
    {
        return $this->boxes()[0] ?? null;
    }

    /** 内层（装得下、没有条，但挡在外层条前面） */
    public function innerBox(): ?RenderScrollView
    {
        return $this->boxes()[1] ?? null;
    }

    /**
     * @return list<RenderScrollView> 树序里的全部滚动盒
     *
     * ★ 按身份去重：`effectiveBox()` 沿途每层都会拿到同一个盒（`ScrollView` 的
     *   Element 自己没有盒，向下沉到子层的 `RenderScrollView`）。
     */
    public function boxes(): array
    {
        $found = [];
        $seen = [];
        if ($this->root() !== null) {
            $this->collect($this->root(), $found, $seen);
        }

        return $found;
    }

    /**
     * @param list<RenderScrollView> $found
     * @param array<int, true> $seen
     */
    private function collect(Element $element, array &$found, array &$seen): void
    {
        $box = $element->effectiveBox();
        if ($box instanceof RenderScrollView) {
            $id = \spl_object_id($box);
            if (!isset($seen[$id])) {
                $seen[$id] = true;
                $found[] = $box;
            }
        }

        $element->visitChildren(function (Element $child) use (&$found, &$seen): void {
            $this->collect($child, $found, $seen);
        });
    }
}
