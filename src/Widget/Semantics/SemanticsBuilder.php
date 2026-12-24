<?php
declare(strict_types=1);

namespace Drift\Widget\Semantics;

use Drift\Geometry\Axis;
use Drift\Input\SemanticsNode;
use Drift\Input\SemanticsTree;
use Drift\Layout\RenderBox;
use Drift\Widget\Element;
use Drift\Widget\Key;
use Drift\Widget\Widget;

/**
 * 语义树构建器。
 *
 * ★★ **唯一的构建入口，且"没人调就不建"** —— 只在 UIA 请求 / 语义操作时按需
 *   构建，不进每帧；零开销靠这个前提保证，比"默认关"的布尔开关更难被误打开。
 *   （每帧遍历整棵树是纯增开销，而语义在绝大多数应用里没有消费者。）
 *
 * ★★ **走 Element 树，不走渲染树** —— 一个控件可能产出多个盒（装饰 / 手势包装），
 *   走渲染树会**重复**命中同一个控件；走 Element 树则"声明了角色的控件恰好贡献
 *   一个节点"，天然去重。
 *
 * ★★ **收的是森林，不是一棵树** —— 浮层是第二棵渲染树（菜单 / 下拉 / 模态 / 通知），
 *   它们的控件在 Element 树上够不着主树。各根的 `parent` 都是 `-1`、`depth` 都从 0
 *   起算：它们本来就并排挂在窗口下，伪造一个虚拟根只会让 UIA 多一个无控件对应的节点。
 *
 * ★ **几何向渲染树要**：`Element::renderObject()` 对 Stateless/Stateful 会转发到
 *   子盒，那正是"这个控件实际占据的盒"；绝对原点走
 *   `RenderBox::absoluteOrigin()`（与绘制 / 命中测试同源 —— **别**沿 Element 链
 *   自己累加，Element 不持 offset，盒才持）。浮层根盒的 `base` 就是它的落点，
 *   `absoluteOrigin()` 遇 `hasBase()` 即停 ⇒ 不用减浮层偏移。
 *
 * ★ **只收有声明的控件**：`semanticsSpec() === null` 的节点既不建对象也不算几何
 *   ⇒ "没接语义的应用"建一棵空树是 O(n) 次空判断。
 *
 * @api
 */
final class SemanticsBuilder
{
    /** @internal 不允许实例化（全部静态） */
    private function __construct()
    {
    }

    /**
     * @param list<Element> $roots 语义树的根，**按绘制顺序**：主树在前，浮层按栈序在后
     *   （顺序即前序，`hitTest()` 靠它判"谁在最上面"）
     * @param ?Element $focused 焦点元素（`FocusManager::focused()`；null ⇒ 无节点持焦点）
     * @param ?array<int, int> $focusable 可聚焦表（`spl_object_id` ⇒ 1）；
     *   null ⇒ 视为"框架没给这份事实" ⇒ 全部报不可聚焦（纯单测的默认降级）
     */
    public static function build(array $roots, ?Element $focused = null, ?array $focusable = null): SemanticsTree
    {
        $tree = new SemanticsTree();
        foreach ($roots as $root) {
            self::descend($root, $tree, -1, 0, $focused, false, false, $focusable);
        }

        return $tree;
    }

    /**
     * 按语义 id 反查 Element —— 平台动作（`SetValue` / `Expand` / `Scroll`）要控件本体。
     *
     * ★ **不走坐标命中**：命中只看主树，浮层里的节点会解析成它**下面**那个控件，
     *   于是"改值"改到了别人的控件上。id 挂在 Element 上，反查与根无关。
     * ★ **不剪枝**：id 只发给进过树的元素（`descend()` 里发号），调用方先确认 id
     *   在当前树里 ⇒ 找到的那个必然就是建树时那一个。
     */
    public static function elementById(array $roots, int $id): ?Element
    {
        if ($id <= 0) {
            return null;
        }
        foreach ($roots as $root) {
            $found = self::scanById($root, $id);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /** `elementById()` 的递归体：命中即返回，不遍历完剩下的兄弟。 */
    private static function scanById(Element $el, int $id): ?Element
    {
        if ($el->semanticsId === $id) {
            return $el;
        }

        $count = $el->childCount();
        for ($i = 0; $i < $count; $i++) {
            $child = $el->childAt($i);
            if ($child === null) {
                continue;
            }
            $found = self::scanById($child, $id);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * 前序遍历（父在子前 ⇒ 节点即前序，`hitTest()` 靠"最后一个包含该点"取最上面那个）。
     *
     * ★ 用 `childCount()/childAt()` 而**不是闭包 visitChildren** —— 递归里递闭包
     *   在 AOT 下多一层不可见的调用，能用索引循环就别递函数。
     */
    private static function descend(
        Element $el,
        SemanticsTree $tree,
        int $parentIdx,
        int $depth,
        ?Element $focused,
        bool $disabled,
        bool $hidden,
        ?array $focusable
    ): void {
        // ★ 惰性子树对辅助技术不存在：整棵跳过、一个节点都不建。转场期退场的旧页
        //   还画着，但读屏去念它就是在念一份历史 —— 与 `FocusManager` 同一条判据。
        if ($hidden) {
            return;
        }

        $spec = $el->widget()->semanticsSpec();

        // ★ `disabled()` 是**子树级**（与 `hitTest()` / `FocusManager::walk()` 同一条）：
        //   禁用容器里的按钮，语义上也是不可用的 —— 读屏必须念出来。
        $off = $disabled || $el->widget()->mods()->disabled();
        $hide = $el->widget()->mods()->inert();
        $cur = $parentIdx;
        $nextDepth = $depth;

        if ($spec !== null) {
            $w = $el->widget();
            $n = new SemanticsNode();
            // 节点 id 挂在 Element 上（不是每次现发）—— 平台按它寻址，跨推送必须不变。
            if ($el->semanticsId === 0) {
                // 发号器归节点所属的管线：多窗口交错时不会把号发到别的窗口账上。
                $el->semanticsId = $el->pipelineOf()->nextSemanticsId();
            }
            $n->id = $el->semanticsId;
            // 12 个声明字段的映射只在 `SemanticsSpec::fill()` 一处。
            $spec->fill($n, $off);
            $n->type = self::shortClass($w);
            $n->key = self::keyText($w->identity());
            $n->focused = $focused !== null && $el === $focused;
            // 禁用的控件在 UIA 里也不可聚焦（否则读屏会让用户 Tab 到一个死控件上）。
            $n->focusable = !$off && $focusable !== null && isset($focusable[spl_object_id($el)]);
            $n->parent = $parentIdx;
            $n->depth = $depth;

            // 滚动容器（IScrollProvider）：指标在 State 上（`ScrollMetrics`），
            // 构建期现读 —— 滚动不重建语义树也能拿到最新偏移。
            $metrics = $el->semanticsScrollMetrics();
            if ($metrics !== null) {
                $vp = $metrics->viewportExtent();
                $n->scrollViewportW = $vp->width;
                $n->scrollViewportH = $vp->height;

                foreach ($metrics->scrollAxes() as $axis) {
                    if ($axis === Axis::Horizontal) {
                        $n->scrollAxes |= 1;
                        $n->scrollOffsetH = $metrics->offsetOn(Axis::Horizontal) ?? 0.0;
                        $n->scrollMaxH = $metrics->maxOffsetOn(Axis::Horizontal) ?? 0.0;
                    } else {
                        $n->scrollAxes |= 2;
                        $n->scrollOffsetV = $metrics->offsetOn(Axis::Vertical) ?? 0.0;
                        $n->scrollMaxV = $metrics->maxOffsetOn(Axis::Vertical) ?? 0.0;
                    }
                }
            }

            // ★★ 用 `effectiveBox()`（自己的盒，没有就往下找第一个有盒的子孙），
            //   **不是** `renderObject()`。语义只声明在控件上，而"组合型"控件的盒
            //   在**子元素**上：`Button extends BoxWidget` 自己产盒（有几何），
            //   但 `TextField` / `ScrollView extends StatefulWidget` 的 `build()`
            //   返回 `TextFieldBox` / `ScrollViewBox` ⇒ `renderObject()` 是 null ⇒
            //   几何恒为 0 ⇒ UIA 侧 `BoundingRectangle` 变成 `Rect.Empty`（读屏
            //   无法高亮/命中）。2026-10-25 真机实测：`搜索`(Edit) 与 `列表`(List)
            //   两个节点没有包围盒，其余按钮都有。
            $box = $el->effectiveBox();
            if ($box !== null && $box->hasSize()) {
                [$ox, $oy] = RenderBox::absoluteOrigin($box);
                $n->x = (int) $ox;
                $n->y = (int) $oy;
                $n->w = (int) $box->size()->width;
                $n->h = (int) $box->size()->height;
            }

            $cur = $tree->add($n);
            $nextDepth = $depth + 1;
        }

        $count = $el->childCount();
        for ($i = 0; $i < $count; $i++) {
            $child = $el->childAt($i);
            if ($child !== null) {
                self::descend($child, $tree, $cur, $nextDepth, $focused, $off, $hide, $focusable);
            }
        }
    }

    /** 类名短名（去命名空间）：`Drift\Widget\Button` → `Button` */
    private static function shortClass(Widget $w): string
    {
        $cn = get_class($w);
        $bs = strrpos($cn, '\\');
        if ($bs !== false) {
            $cn = substr($cn, $bs + 1);
        }

        return $cn;
    }

    /**
     * Key 的字符串形式（`Key::$value` 是 `string|int` 联合 ⇒ 先落局部再判，
     * 避免 AOT 把分支推成 `Variant`）。
     */
    private static function keyText(?Key $key): string
    {
        if ($key === null) {
            return '';
        }
        $v = $key->value;

        return is_string($v) ? $v : (string) $v;
    }
}
