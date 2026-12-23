<?php
declare(strict_types=1);

namespace Drift\Widget\Table;

use Drift\Layout\RenderBox;
use Drift\Layout\RenderTable;
use Drift\Layout\TableChrome;
use Drift\Rendering\Color;
use Drift\Widget\BuildContext;
use Drift\Widget\Element;
use Drift\Widget\RenderBoxWidget;
use Drift\Widget\Widget;

/**
 * `Table` 的盒（§13.2 的 Widget → RenderBox 构造契约）。
 *
 * ★ 存在理由同 `ScrollViewBox`：`Table` 要持滚动偏移与滚动条淡出（纯 UI 态）
 *   ⇒ 只能是 `StatefulWidget`；而它**有子**（表头 + 行区）⇒ 走不了
 *   `createRenderObjectFromState()` 的叶子路径。三段分工：
 *   `Table`（声明）/ `TableState`（持偏移 + 算窗口）/ `TableBox`（产盒）。
 *
 * ★ **两个孩子**由 `TableElement::adoptBoxes()` 挂：`RenderTable` 不是
 *   `RenderProxyBox`（单子），`ProxyElement` 的 `setChild()` 挂不上第二个 ——
 *   所以本控件有自己的 Element。这是"子有名字"的那个形态（无名的多子走
 *   `MultiChildElement`）。
 *
 * ★ 几何不变时复用旧盒（`updateRenderObject()`）：悬停 / 选中 / 焦点框只是绘制量，
 *   就地换 `TableChrome` 即可，不丢重排边界与层缓存。
 *
 * @internal 应用只认 `Table`
 */
final class TableBox extends RenderBoxWidget
{
    private function __construct(
        private readonly float $offsetX,
        private readonly float $offsetY,
        private readonly float $contentWidth,
        private readonly float $headerHeight,
        private readonly float $contentHeight,
        private readonly float $sliceOrigin,
        private readonly Widget $headerChild,
        private readonly Widget $bodyChild,
        private readonly float $barOpacity,
        private readonly Color $thumb,
        private readonly TableChrome $chrome,
    ) {
        parent::__construct();
    }

    /** @internal 由 `TableState::build()` 调 */
    public static function make(
        float $offsetX,
        float $offsetY,
        float $contentWidth,
        float $headerHeight,
        float $contentHeight,
        float $sliceOrigin,
        Widget $headerChild,
        Widget $bodyChild,
        float $barOpacity,
        Color $thumb,
        TableChrome $chrome,
    ): self {
        return new self(
            $offsetX,
            $offsetY,
            $contentWidth,
            $headerHeight,
            $contentHeight,
            $sliceOrigin,
            $headerChild,
            $bodyChild,
            $barOpacity,
            $thumb,
            $chrome,
        );
    }

    /** 表头（固定 y）+ 行区（窗），顺序与 `RenderTable::visitChildren()` 一致 */
    #[\Override]
    public function expandChildren(): array
    {
        return [$this->headerChild, $this->bodyChild];
    }

    public function createRenderObject(BuildContext $context): RenderBox
    {
        return new RenderTable(
            $this->offsetX,
            $this->offsetY,
            $this->contentWidth,
            $this->headerHeight,
            $this->contentHeight,
            $this->sliceOrigin,
            $this->thumb,
            $this->barOpacity,
            $this->chrome,
        );
    }

    /**
     * 几何一像素没变 ⇒ 复用旧盒，只把纯绘制配置写进去；否则换盒重排。
     * 颜色由 `TableBuilder` 按主题解析好递进来，盒不找主题（§13.2 契约）。
     */
    #[\Override]
    public function updateRenderObject(RenderBox $box, BuildContext $context): bool
    {
        if (!$box instanceof RenderTable) {
            return false;
        }

        if (!$box->matchesGeometry(
            $this->offsetX,
            $this->offsetY,
            $this->contentWidth,
            $this->headerHeight,
            $this->contentHeight,
            $this->sliceOrigin,
            $this->chrome->rowHeight,
        )) {
            return false;
        }

        $box->setThumb($this->thumb);
        $box->setBarOpacity($this->barOpacity);
        $box->setChrome($this->chrome);

        return true;
    }

    #[\Override]
    public function createElement(): Element
    {
        return new TableElement($this);
    }
}
