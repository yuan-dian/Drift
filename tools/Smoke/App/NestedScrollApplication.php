<?php
declare(strict_types=1);

namespace Drift\Dev\Smoke\App;

use Drift\App\Application;
use Drift\Layout\RenderScrollView;
use Drift\Widget\Button;
use Drift\Widget\Column;
use Drift\Widget\Element;
use Drift\Widget\ScrollView;
use Drift\Widget\SizedBox;
use Drift\Widget\Text;
use Drift\Widget\Widget;

/**
 * 嵌套滚动夹具：外层长页面里放三个内层滚动盒，**四种"能不能滚"各占一格**。
 *
 * ```text
 * ScrollView（外层，长）            ← ① 真能滚
 *   Column
 *     ScrollView（2 行，装得下）     ← ② maxScroll == 0
 *     SizedBox 300×80
 *       ScrollView（40 行）         ← ③ 真能滚
 *     30 行填充                     ← 把 ④ 推到折叠线下
 *     SizedBox 300×80
 *       ScrollView（首行是 Button）  ← ④ 真能滚，且在视口外
 *     20 行填充
 * ```
 *
 * ★ 存在理由：滚动链的判据要一棵**内外两层都真命中**的树。单层夹具下
 *   "内层不动就换外层"与"内层根本不存在"表现完全一样，测不出区别。
 * ★ ② 按内容高铺开（无界主轴里的 `ScrollView` 装得下 ⇒ `maxScroll == 0`），
 *   ③④ 放进 `SizedBox` 拿有界高（否则它们也按内容高铺开，永远不溢出）。
 * ★ ④ 的作用是让"焦点显现"有活干：它在折叠线下，Tab 进去必须由**外层**
 *   把它带进视口 —— 只滚最近一层的话焦点框画在屏幕外。
 *
 * @internal 测试夹具
 */
final class NestedScrollApplication extends Application
{
    /** 内层长列表行数（远多于 80 高的视口 ⇒ maxScroll 恒 > 0，不赌字模） */
    private const INNER_ROWS = 40;

    /** 推到折叠线下的填充行数（远多于 200 高的视口装得下的） */
    private const PUSH_DOWN = 30;

    /** 外层尾部填充：让外层在滚动后仍有内容可滚 */
    private const TAIL = 20;

    public function buildRoot(): Widget
    {
        $children = [
            Text::make('top'),
            // ② 装得下：收到滚轮也动不了
            ScrollView::make(self::rows('short', 2)),
            // ③ 有界高 ⇒ 真能滚
            SizedBox::make(ScrollView::make(self::rows('tall', self::INNER_ROWS)))->size(300.0, 80.0),
        ];

        for ($i = 0; $i < self::PUSH_DOWN; ++$i) {
            $children[] = Text::make('push ' . $i);
        }

        // ④ 折叠线下的长列表，首行可聚焦 —— 焦点显现的落点
        $deep = [Button::make('deep')];
        for ($i = 0; $i < self::INNER_ROWS; ++$i) {
            $deep[] = Text::make('deep ' . $i);
        }
        $children[] = SizedBox::make(ScrollView::make(Column::make()->children($deep)))->size(300.0, 80.0);

        for ($i = 0; $i < self::TAIL; ++$i) {
            $children[] = Text::make('tail ' . $i);
        }

        return ScrollView::make(Column::make()->children($children));
    }

    private static function rows(string $prefix, int $count): Column
    {
        $rows = [];
        for ($i = 0; $i < $count; ++$i) {
            $rows[] = Text::make($prefix . ' ' . $i);
        }

        return Column::make()->children($rows);
    }

    /** 外层滚动盒（整棵树的第一个） */
    public function outerBox(): ?RenderScrollView
    {
        return $this->scrollBoxes()[0] ?? null;
    }

    /** ② 装得下的内层（`maxScroll` 恒 0） */
    public function shortBox(): ?RenderScrollView
    {
        return $this->scrollBoxes()[1] ?? null;
    }

    /** ③ 近处的长列表（真能滚） */
    public function tallBox(): ?RenderScrollView
    {
        return $this->scrollBoxes()[2] ?? null;
    }

    /** ④ 折叠线下的长列表（焦点显现要外层把它带进视口） */
    public function deepBox(): ?RenderScrollView
    {
        return $this->scrollBoxes()[3] ?? null;
    }

    /**
     * @return list<RenderScrollView> 树序里的全部滚动盒
     *
     * ★ 按身份去重：`effectiveBox()` 沿途每层都会拿到同一个盒（`ScrollView` 的
     *   Element 自己没有盒，向下沉到子层的 `RenderScrollView`）。
     */
    public function scrollBoxes(): array
    {
        $found = [];
        $seen = [];
        if ($this->root() !== null) {
            $this->collectBoxes($this->root(), $found, $seen);
        }

        return $found;
    }

    /**
     * @param list<RenderScrollView> $found
     * @param array<int, true> $seen
     */
    private function collectBoxes(Element $element, array &$found, array &$seen): void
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
            $this->collectBoxes($child, $found, $seen);
        });
    }
}
