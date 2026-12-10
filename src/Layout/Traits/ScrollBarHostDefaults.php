<?php
declare(strict_types=1);

namespace Drift\Layout\Traits;

use Drift\Geometry\Axis;
use Drift\Geometry\Rect;
use Drift\Layout\RenderBox;
use Drift\Layout\ScrollBarGeometry;
use Drift\Rendering\Canvas;

/**
 * `ScrollBarHost` 的默认实现：协议里**与内容形状无关**的那几件。
 *
 * ★ 三个宿主（视口 / 表格 / 多行输入）曾各抄一遍 `setBarOpacity` / `canScrollBy` /
 *   `thumbRectInRoot`，`thumbRect` / `thumbTravel` / `paintScrollbar` 也几乎逐字；
 *   公式全在 `ScrollBarGeometry`，这里只负责把宿主的轴数据递过去。
 * ★ **不持字段**（同 `TextInputConfig` 纪律）：`$barOpacity` / `$thumb` 留宿主，
 *   淡出动画的写入口仍只有宿主一处。
 * ★ 轴不适用 ⇒ `null` / `0.0`，与接口纪律一致。单轴宿主不需要先判
 *   `$axis !== $this->axis()`：它自己的 `maxScroll()` 对别的轴返 0，
 *   而 `ScrollBarGeometry::thumbRect()` 在 `maxScroll <= 0` 时早退（也避开 0/0）。
 *
 * @internal 只给 `ScrollBarHost` 的实现
 */
trait ScrollBarHostDefaults
{
    public function thumbRect(Axis $axis): ?Rect
    {
        $size = $this->size;
        if ($size === null) {
            return null;
        }

        return ScrollBarGeometry::thumbRect($size, $this->maxScroll($axis), $this->appliedOffset($axis), $axis);
    }

    /** 事件命中用：thumb 在渲染树根坐标里的矩形 */
    public function thumbRectInRoot(Axis $axis): ?Rect
    {
        $bar = $this->thumbRect($axis);
        if ($bar === null) {
            return null;
        }

        [$originX, $originY] = RenderBox::absoluteOrigin($this);

        return new Rect($originX + $bar->left, $originY + $bar->top, $bar->width, $bar->height);
    }

    /** thumb 在轨道里可走的距离（拖动映射的分母） */
    public function thumbTravel(Axis $axis): float
    {
        $size = $this->size;
        if ($size === null) {
            return 0.0;
        }

        return ScrollBarGeometry::travel(ScrollBarGeometry::extent($size, $axis), $this->maxScroll($axis));
    }

    /**
     * 三态不是洁癖：滚轮路由靠 `false` 往上层找下一个容器。
     * 没排过时 `maxScroll` 恒 0，是"还不知道"而不是"装得下" ⇒ 必须答 `null`。
     */
    public function canScrollBy(Axis $axis, float $delta): ?bool
    {
        if (!$this->hasSize()) {
            return null;
        }
        $applied = $this->appliedOffset($axis);

        return $delta > 0.0 ? $applied < $this->maxScroll($axis) : $applied > 0.0;
    }

    /** @internal `ScrollBarFade` 每帧推值（不重建、不重排；**但必须标重绘**） */
    public function setBarOpacity(float $value): void
    {
        if ($this->barOpacity === $value) {
            return;
        }

        $this->barOpacity = $value;

        // 淡出是"不重建不重排"通道 ⇒ 两条判据都拦不住；不标就"该消失的条一直挂着"。
        $this->markPaintChanged();
    }

    /** 画一根轴上的条（纯视觉层；几何与绘制都在 `ScrollBarGeometry`） */
    private function paintScrollbar(Canvas $canvas, Axis $axis): void
    {
        $bar = $this->thumbRect($axis);
        if ($bar === null) {
            return;
        }

        ScrollBarGeometry::paint($canvas, $bar, $this->thumb, $this->barOpacity);
    }
}
