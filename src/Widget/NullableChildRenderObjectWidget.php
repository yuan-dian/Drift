<?php
declare(strict_types=1);

namespace Drift\Widget;

/**
 * 可空子的单子控件：子可以不给。
 *
 * 与 `SingleChildRenderObjectWidget` 只差两处 —— 字段是 `?Widget`、`expandChildren()`
 * 按 null 分流。两类的读口因此形状不同（`?Widget` vs `Widget`），但**一个概念一个词**：
 * 读都叫 `child()`，写都只发生在构造期。
 *
 * ★ 不提供 fluent 换子入口。本仓结构不可变（`Widget` 重建时整体换新，§13.2），
 *   兄弟类的字段就是 `readonly`。曾有过 `child(Widget): static` 这个写口，只服务 1 处
 *   调用，却占掉了 `child` 这个名字 —— PHP 无重载 ⇒ getter 只能退让成另一套词，
 *   于是一个概念长出四种表达（A225）。
 *
 * ★ 合成一个类就得把"子必填"的返回类型降级成 `?Widget`，那等于把必填 / 可空
 *   这个真实语义差别从类型里抹掉。两处小重复换契约不动，是划算的。
 *
 * @api
 */
abstract class NullableChildRenderObjectWidget extends RenderBoxWidget
{
    /** 唯一子节点；`null` = 没有子 */
    protected ?Widget $child = null;

    /**
     * ★ 构造器**不强制收子**：这些控件的子是在 `make()` 里直接赋的（各自的构造
     *   参数是布局参数，不是子）。收成必填参数会把工厂方法全部改写。
     */
    protected function __construct(?Widget $child = null)
    {
        $this->child = $child;

        parent::__construct();
    }

    /** 取子；`null` = 没有子 */
    public function child(): ?Widget
    {
        return $this->child;
    }

    #[\Override]
    final public function expandChildren(): array
    {
        return $this->child === null ? [] : [$this->child];
    }

    #[\Override]
    final public function createElement(): Element
    {
        return new ProxyElement($this);
    }
}
