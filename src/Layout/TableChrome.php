<?php
declare(strict_types=1);

namespace Drift\Layout;

use Drift\Geometry\Rect;
use Drift\Rendering\Color;

/**
 * 表格绘制配置（一帧快照）：行高、行底色（斑马 / 悬停 / 选中）、配色、焦点框。
 *
 * ★ 与几何分开：几何变要换盒，这里全是绘制量 —— `RenderTable::setChrome()` 就地替换。
 *   悬停行 / 焦点框再由 `withHoverRow()` / `withFocusRects()` 单独改，不重建控件树。
 *
 * @internal 应用只认 `Table`
 */
final readonly class TableChrome
{
    /**
     * @param array<int, true> $selectedRows 整行选中的绝对行号集（O(1) 查）
     */
    public function __construct(
        public float $rowHeight,
        public bool $striped,
        public array $selectedRows,
        public ?int $hoverRow,
        public Color $paneInk,
        public Color $headerInk,
        public Color $borderInk,
        public Color $focusInk,
        public Color $stripeInk,
        public Color $hoverInk,
        public Color $selectedInk,
        public ?Rect $focusRect,
        public ?Rect $headerFocusRect,
    ) {
    }

    public function withHoverRow(?int $row): self
    {
        return new self(
            $this->rowHeight,
            $this->striped,
            $this->selectedRows,
            $row,
            $this->paneInk,
            $this->headerInk,
            $this->borderInk,
            $this->focusInk,
            $this->stripeInk,
            $this->hoverInk,
            $this->selectedInk,
            $this->focusRect,
            $this->headerFocusRect,
        );
    }

    public function withFocusRects(?Rect $focus, ?Rect $headerFocus): self
    {
        return new self(
            $this->rowHeight,
            $this->striped,
            $this->selectedRows,
            $this->hoverRow,
            $this->paneInk,
            $this->headerInk,
            $this->borderInk,
            $this->focusInk,
            $this->stripeInk,
            $this->hoverInk,
            $this->selectedInk,
            $focus,
            $headerFocus,
        );
    }

    /** 值等价：重建后配置没变就不重绘 */
    public function equals(self $other): bool
    {
        return $this->rowHeight === $other->rowHeight
            && $this->striped === $other->striped
            && $this->selectedRows === $other->selectedRows
            && $this->hoverRow === $other->hoverRow
            && $this->paneInk->equals($other->paneInk)
            && $this->headerInk->equals($other->headerInk)
            && $this->borderInk->equals($other->borderInk)
            && $this->focusInk->equals($other->focusInk)
            && $this->stripeInk->equals($other->stripeInk)
            && $this->hoverInk->equals($other->hoverInk)
            && $this->selectedInk->equals($other->selectedInk)
            && (($this->focusRect === null && $other->focusRect === null)
                || ($this->focusRect !== null && $other->focusRect !== null && $this->focusRect->equals($other->focusRect)))
            && (($this->headerFocusRect === null && $other->headerFocusRect === null)
                || ($this->headerFocusRect !== null && $other->headerFocusRect !== null
                    && $this->headerFocusRect->equals($other->headerFocusRect)));
    }
}
