<?php
declare(strict_types=1);

namespace Drift\Input;

use Drift\Geometry\Axis;

/**
 * 一次滚轮事件。
 *
 * ★ 是 `PointerEvent` 的兄弟事件而非变体：滚轮无相位、不参与焦点与光标命中，
 *   只回答"光标下的容器该滚多少"；同坐标系以便复用同一次 `hitTest`。
 * ★ 单位是"格"不是像素：平台量化（`WHEEL_DELTA/120`），一格多少 px 由框架策略换算。
 * ★ 轴是"用户要哪根"而非"容器有哪根"：修饰键在壳里翻译成轴，容器支持与否由
 *   `Scrollable::scrollByAxis()` 回答。
 * ★ `delta` 正 = 沿轴正向滚；纵向取反在壳里（与系统默认手感相反）。
 *
 * @api
 */
final readonly class ScrollEvent implements InputEvent
{
    /**
     * @param float $x     光标 x（逻辑单位，视口坐标）
     * @param float $y     光标 y（逻辑单位，视口坐标）
     * @param float $delta 滚动量（"格"，WHEEL_DELTA=120 为一格；正 = 往正方向看）
     * @param Axis  $axis  要滚哪根轴（缺省纵向 —— 绝大多数滚轮都是纵向）
     */
    private function __construct(
        public float $x,
        public float $y,
        public float $delta,
        public Axis $axis,
    ) {
    }

    /**
     * @param null|Axis $axis `null` = 纵向。**不用 `Axis::Vertical` 当默认值**：
     *   enum 常量作默认参数在 AOT 侧没有先例，`?Axis + ??` 是既有的稳写法。
     */
    public static function make(float $x, float $y, float $delta, ?Axis $axis = null): self
    {
        return new self($x, $y, $delta, $axis ?? Axis::Vertical);
    }
}
