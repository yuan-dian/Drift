<?php
declare(strict_types=1);

namespace Drift\Widget;

/**
 * 多子控件的形状分类："我有一组无名字的子节点，顺序即布局顺序"。
 *
 * 与 `SingleChildRenderObjectWidget` / `NullableChildRenderObjectWidget` 并列，三者是控件形状全集。
 * 子从哪来由子类的 `buildChildren()` 决定 —— 这是唯一的扩展点。用方法而非统一的 `children()`
 * 字段，是因为五个多子控件的子来源本就不同（构造参数 / `title`+`actions` 拼装 / `items`），
 * 统一字段只会让其中几个先造临时数组再赋进去。
 *
 * 子盒由 {@see MultiChildElement} 统一挂（`clearChildren()` + 逐个 `addChild()`）。
 * 不覆写 `Widget::expandChildren()`：那个钩子只服务 `ProxyElement`（单子控件），
 * 多子控件走 `MultiChildElement`，两套并存只会让"子从哪来"有两个答案。
 *
 * @api
 */
abstract class MultiChildRenderObjectWidget extends RenderBoxWidget
{
    /**
     * 子层（顺序即布局与绘制顺序）。
     *
     * ★ 收 `BuildContext`：子描述在展开期现造，内置文案要读语境值（locale / 消息表）。
     *   与 `StatelessWidget::build()` / `State::build()` 同一形状 —— 三者都是
     *   "产生子描述的地方"，都必须看得见自己所在的环境。
     *
     * @return list<Widget>
     */
    abstract public function buildChildren(BuildContext $context): array;

    #[\Override]
    final public function createElement(): Element
    {
        return new MultiChildElement($this);
    }
}
