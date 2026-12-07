<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Geometry\Axis;
use Drift\Geometry\Size;

/**
 * 滚动容器的**位置读数 + 绝对定位**（`ScrollController` 挂载时认的就是它）。
 *
 * ★ 与 `Scrollable` 分开：那个只承诺"收到 Δ 怎么办"，不承诺偏移存在哪
 *   （`ScrollView` 住 State、`Table` 外置到 Store）。本接口反过来说"有绝对偏移"。
 * ★ **四个滚动容器都实现它**（`ScrollView` / `LazyList` / `Table` / `TextArea`）：
 *   判据是"有没有绝对位置"，不是"是不是滚动视图"。少一个就有一条路对它静默缺席
 *   （读屏 `IScrollProvider`、`ScrollController`、翻页键兜底都只认这个接口）。
 * ★ **读数按轴取**：位置是**每根轴**的属性，不是容器的属性。单轴容器一根轴，
 *   `Table` 两根（竖 + 横）。省略 `$axis` 一律读主轴 —— 现有调用点不用改；
 *   认不得的轴返回 0 / 空操作（同 `RenderScrollView::maxScroll()` 的纪律）。
 *
 * @api
 */
interface ScrollMetrics
{
    /**
     * 本容器支持哪几根轴（至少一根；**首个是主轴**）。
     *
     * ★ 结构性判据，不是"当前是否溢出"：`Table` 恒两根轴，装得下只是
     *   `maxOffset($axis) == 0`。读屏按它决定报几个方向的可滚性。
     *
     * @return list<Axis>
     */
    public function scrollAxes(): array;

    /**
     * 主轴（`ScrollView` 可以横向 ⇒ 调用方不能假设是竖的）。
     *
     * ★ 存在的理由：`PageUp` / `PageDown` 要按**这个容器自己的**方向翻页。
     *   让调用方猜"是竖的" ⇒ 横向容器里翻页键静默变成空操作（`scrollByAxis()`
     *   问错轴什么都不做），那正是"按了没反应"里最难查的一种。
     */
    public function scrollAxis(): Axis;

    /** 当前偏移（`$axis` 省略 = 主轴；认不得的轴 ⇒ 0） */
    public function offset(?Axis $axis = null): float;

    /** 内容能滚到的最大偏移（`0` = 内容装得下 / 盒还没挂；同上） */
    public function maxOffset(?Axis $axis = null): float;

    /** 滚到绝对偏移（同上；越界由盒按本次布局夹，不报错） */
    public function scrollTo(float $offset, ?Axis $axis = null): void;

    /**
     * 动画滚到绝对偏移：摊成 `$durationMs` 帧序列，每帧仍走 `scrollTo` 那条夹取路。
     *
     * ★ 不把 `scrollTo` 改成动画：thumb 拖动 / `ensureVisible` / 判据都要"调完就到"。
     *   两条入口分工见 `Scrollable::glideByAxis()` 的同类裁决。
     */
    public function animateTo(float $offset, float $durationMs, Curve $curve, ?Axis $axis = null): void;

    /**
     * 视口尺寸（逻辑像素，两轴）。
     *
     * - 翻页键要**主轴那一维**当步长。读盒而不是读 Widget 声明：视口高由布局
     *   决定（`Expanded` / `lines(n)` 都会改它）。
     * - 面积用来在「焦点为空」时认出**主视口**：一页里侧栏往往也是滚动容器，
     *   但它是窄条（见 `KeyboardScroll::target()`）。
     * - 盒没挂 ⇒ `Size::zero()`：调用方据此当成"没有可翻的内容"，不吞键。
     */
    public function viewportExtent(): Size;
}
