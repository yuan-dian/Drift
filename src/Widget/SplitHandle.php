<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Geometry\Axis;

/**
 * 可拖动的分隔把手（`SplitView` 的内件，也可单用）。
 *
 * ```php
 * SplitHandle::make(Axis::Horizontal)->onDrag(fn (float $dx) => $this->widen($dx));
 * ```
 *
 * ★ **为什么是独立控件，不是 `SplitView` 里的一段坐标判据**：光标与悬停高亮在
 *   Drift 里按**控件**解析（`cursor()` 静态声明、`hover()` 只给进/出），盒内部
 *   按坐标分段给不出「只在分隔条上变手」—— `Table` 的列宽把手同理。
 * ★ 回调给**本次位移**而不是绝对坐标：换算成比例要夹下限，那是布局知识，不该
 *   让每个调用点各写一份。
 * ★ 可拖区默认 6px、可见线 1px：1px 的线好看但点不中，6px 是「看起来一条线、
 *   抓得住」的常用值。
 *
 * @api
 */
final class SplitHandle extends StatefulWidget
{
    private Axis $axis = Axis::Horizontal;
    private float $thickness = 6.0;
    private float $lineThickness = 1.0;
    private ?\Closure $onDrag = null;
    private ?\Closure $onDragEnd = null;

    private function __construct()
    {
        parent::__construct();
    }

    public static function make(Axis $axis = Axis::Horizontal): self
    {
        $handle = new self();
        $handle->axis = $axis;

        return $handle;
    }

    /** 可拖区厚度（主轴方向的像素）—— 小于 2 会点不中，夹到 2 */
    public function thickness(float $value): static
    {
        $this->mutate();
        $this->thickness = $value > 2.0 ? $value : 2.0;

        return $this;
    }

    /** 可见线厚度（0 = 只有可拖区，不画线） */
    public function lineThickness(float $value): static
    {
        $this->mutate();
        $this->lineThickness = $value > 0.0 ? $value : 0.0;

        return $this;
    }

    /**
     * 拖动中的位移回调。
     *
     * @param callable(float): void $handler 本次位移（像素，带符号）
     */
    public function onDrag(callable $handler): static
    {
        $this->mutate();
        $this->onDrag = \Closure::fromCallable($handler);

        return $this;
    }

    /**
     * 拖动结束（抬起 / 指针离开）。用来把拖动期的临时值交回受控值。
     *
     * @param callable(): void $handler
     */
    public function onDragEnd(callable $handler): static
    {
        $this->mutate();
        $this->onDragEnd = \Closure::fromCallable($handler);

        return $this;
    }

    public function axisValue(): Axis
    {
        return $this->axis;
    }

    public function thicknessValue(): float
    {
        return $this->thickness;
    }

    public function lineThicknessValue(): float
    {
        return $this->lineThickness;
    }

    public function dragHandler(): ?\Closure
    {
        return $this->onDrag;
    }

    public function dragEndHandler(): ?\Closure
    {
        return $this->onDragEnd;
    }

    public function createState(): State
    {
        return new SplitHandleState();
    }
}
