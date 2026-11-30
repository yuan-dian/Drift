<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Input\SemanticsRole;

/**
 * 可滚动视口。
 *
 * ★ 它自己不是盒：偏移是纯 UI 态（跨 build 活、只影响这棵子树，Element 不回收），
 *   而 `StatefulWidget` 不产盒 ⇒ 三段分工：`ScrollView` 声明 / `ScrollViewState`
 *   持偏移 / `ScrollViewBox` 产盒。
 * ★ 偏移进坐标链：布局期写进子盒 `offset`（不是 paint 期 translate）⇒
 *   命中区与绘制区永远一致。
 * ★ 滚轮由平台翻译为 `ScrollEvent`，`Application` 沿命中链找最近的
 *   `ScrollViewState` 调 `scrollBy()` —— 应用无需接线，停在哪个视口就滚哪个。
 *
 * @api
 */
final class ScrollView extends StatefulWidget
{
    private ?ScrollController $controller = null;

    private function __construct(
        private readonly Widget $child,
        private readonly bool $vertical = true,
    ) {
        parent::__construct();
        $this->semantics(SemanticsRole::Scroll);
    }

    /** 唯一入口：`$child` 是被滚动的内容，`$vertical` 默认纵向滚动 */
    public static function make(Widget $child, bool $vertical = true): self
    {
        return new self($child, $vertical);
    }

    /** 外部句柄：读偏移 / 滚到底（不传 ⇒ 只由滚轮与焦点驱动） */
    public function controller(ScrollController $value): static
    {
        $this->mutate();
        $this->controller = $value;

        return $this;
    }

    public function controllerValue(): ?ScrollController
    {
        return $this->controller;
    }

    /** 被滚动的内容（原样挂进 `ScrollViewBox`，不进包装） */
    public function child(): Widget
    {
        return $this->child;
    }

    /** true = 纵向滚动（内容沿 y 平移） */
    public function isVertical(): bool
    {
        return $this->vertical;
    }

    public function createState(): State
    {
        return new ScrollViewState();
    }
}
