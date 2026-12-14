<?php
declare(strict_types=1);

namespace Drift\Layout;

use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;

/**
 * 两栏布局：第一块按比例、分隔条固定、第二块吃剩余。
 *
 * 三个子：`[first, handle, second]`。分隔条是**子控件**而不是本盒画的一条线 ——
 * 光标与悬停高亮在 Drift 里按控件解析（`cursor()` 静态声明、`hover()` 只给进/出），
 * 盒内部按坐标分段给不出"只在分隔条上变手"。
 *
 * ★ **fraction 不是配置**：配置变了要造新盒，比例变了只需重排。它走
 *   `setFraction()`（`updateRenderObject` 在配置全同时调），与 `RenderSlider`
 *   的 `value` 同一条分家 —— 否则拖动每帧造新盒，捕获的指针立刻断。
 * ★ 拖动期的临时比例住本盒（`$dragFraction`）：受控值要等应用写回，直接读它
 *   会让每帧从旧值起步。
 * ★ 主轴无界（放进 `ScrollView`）时比例没有分母 ⇒ 两块各按自然尺寸排。
 *
 * @api
 */
final class RenderSplitView extends RenderBox implements ChildContainer
{
    use MultiChildBox;

    /** @var list<RenderBox> */
    private array $children = [];

    /** 拖动期的临时比例；`null` = 不在拖动 */
    private ?float $dragFraction = null;

    /** 上次 layout 的可用主轴量（已扣分隔条）；`0` = 无界或还没排过 */
    private float $available = 0.0;

    public function __construct(
        // ★ AOT：会被继承的类字段不能 `private`（tpc 按运行时类型查属性表）
        protected readonly bool $vertical,
        protected readonly float $divider,
        protected readonly float $minFirst,
        protected readonly float $minSecond,
        protected float $fraction,
    ) {
    }

    /**
     * 新配置与本盒**完全等价**吗？只比几何配置，**不比 `fraction`**。
     *
     * 比例是值不是配置：比了它，拖动期每帧都判"配置变了" ⇒ 造新盒 ⇒
     * `ownsPress` 建立的捕获断在旧盒上 ⇒ 拖一下就停。
     */
    public function matchesConfiguration(bool $vertical, float $divider, float $minFirst, float $minSecond): bool
    {
        return $this->vertical === $vertical
            && $this->divider === $divider
            && $this->minFirst === $minFirst
            && $this->minSecond === $minSecond;
    }

    /** 受控值更新（配置全同时由 `updateRenderObject` 调） */
    public function setFraction(float $value): void
    {
        $clamped = $value < 0.0 ? 0.0 : ($value > 1.0 ? 1.0 : $value);
        if ($this->fraction === $clamped) {
            return;
        }

        $this->fraction = $clamped;
        $this->markNeedsLayout();
    }

    /**
     * 拖动位移（像素）⇒ 新比例；**没变就返回 `null`**（调用方据此跳过通知应用）。
     *
     * ★ 夹取用**像素下限**而不是比例下限：`minFirst` 是"侧栏至少 180px"，
     *   换成比例会随窗口宽度漂移。
     * ★ 无界主轴（`$available = 0`）时比例没有分母 ⇒ 不动、不通知。
     */
    public function nudge(float $delta): ?float
    {
        $available = $this->available;
        if ($available <= 0.0 || $delta === 0.0) {
            return null;
        }

        $current = $this->dragFraction ?? $this->fraction;
        $lo = \min($this->minFirst / $available, 1.0);
        $hi = \max($lo, 1.0 - $this->minSecond / $available);
        $next = \min(\max($current + $delta / $available, $lo), $hi);

        if ($next === $current) {
            return null;
        }

        $this->dragFraction = $next;
        $this->markNeedsLayout();

        return $next;
    }

    /** 松手：临时比例交回受控值 */
    public function endDrag(): void
    {
        if ($this->dragFraction === null) {
            return;
        }

        $this->dragFraction = null;
        $this->markNeedsLayout();
    }

    /** 当前生效的比例（拖动期是临时值） */
    public function effectiveFraction(): float
    {
        return $this->dragFraction ?? $this->fraction;
    }

    /**
     * 比例 → 第一块的主轴像素。
     *
     * 下限先夹到可用量内，再由第二块的下限倒推上限：窗口比两个下限之和还小时，
     * 比例让位（第一块保住下限、第二块被压），不报溢出 —— 拖小窗口是合法状态。
     */
    public static function splitMain(float $fraction, float $available, float $minFirst, float $minSecond): float
    {
        $lo = \min($minFirst, $available);
        $hi = \max($lo, $available - $minSecond);

        return \min(\max($fraction * $available, $lo), $hi);
    }

    protected function performLayout(BoxConstraints $constraints): Size
    {
        $count = \count($this->children);
        if ($count < 3) {
            // 子还没挂上（首帧 / 被跳过）：零尺寸占位，不猜
            return $constraints->constrain(new Size(0.0, 0.0));
        }

        $first = $this->children[0];
        $handle = $this->children[1];
        $second = $this->children[2];

        $bounded = $this->vertical
            ? $constraints->hasBoundedHeight()
            : $constraints->hasBoundedWidth();
        $mainMax = $this->vertical ? $constraints->maxHeight : $constraints->maxWidth;
        $crossMax = $this->vertical ? $constraints->maxWidth : $constraints->maxHeight;

        $handleMain = $this->divider;

        if ($bounded) {
            $available = \max(0.0, $mainMax - $handleMain);
            $this->available = $available;

            $firstMain = self::splitMain(
                $this->effectiveFraction(),
                $available,
                $this->minFirst,
                $this->minSecond,
            );
            $secondMain = \max(0.0, $available - $firstMain);

            $first->layout($this->tight($firstMain, $crossMax));
            $second->layout($this->tight($secondMain, $crossMax));
            $handle->layout($this->tight($handleMain, $crossMax));

            $main = $firstMain + $handleMain + $secondMain;
        } else {
            // 主轴无界：比例没有分母 ⇒ 两块按自然尺寸，总长由内容决定
            $this->available = 0.0;

            $loose = $this->loose($crossMax);
            $first->layout($loose);
            $second->layout($loose);
            $handle->layout($this->tight($handleMain, $crossMax));

            $main = ($this->vertical ? $first->size()->height : $first->size()->width)
                + $handleMain
                + ($this->vertical ? $second->size()->height : $second->size()->width);
        }

        $cross = $this->maxCross($crossMax);
        $this->place($first, $handle, $second, $handleMain);

        return $constraints->constrain(
            $this->vertical ? new Size($cross, $main) : new Size($main, $cross),
        );
    }

    /** 子盒约束：主轴紧、交叉轴铺满（两侧同高 / 同宽是分隔条贯通的前提） */
    private function tight(float $main, float $cross): BoxConstraints
    {
        if (\is_infinite($cross)) {
            return $this->vertical
                ? new BoxConstraints(0.0, \INF, $main, $main)
                : new BoxConstraints($main, $main, 0.0, \INF);
        }

        return $this->vertical
            ? new BoxConstraints($cross, $cross, $main, $main)
            : new BoxConstraints($main, $main, $cross, $cross);
    }

    /** 无界主轴时给子的约束：主轴放开、交叉轴到上限 */
    private function loose(float $cross): BoxConstraints
    {
        $c = \is_infinite($cross) ? \INF : $cross;

        return $this->vertical
            ? new BoxConstraints(0.0, $c, 0.0, \INF)
            : new BoxConstraints(0.0, \INF, 0.0, $c);
    }

    private function maxCross(float $crossMax): float
    {
        $max = 0.0;
        foreach ($this->children as $child) {
            $value = $this->vertical ? $child->size()->width : $child->size()->height;
            if ($value > $max) {
                $max = $value;
            }
        }

        return \is_infinite($crossMax) ? $max : \min($max, $crossMax);
    }

    private function place(RenderBox $first, RenderBox $handle, RenderBox $second, float $handleMain): void
    {
        if ($this->vertical) {
            $first->setOffset(0.0, 0.0);
            $handle->setOffset(0.0, $first->size()->height);
            $second->setOffset(0.0, $first->size()->height + $handleMain);

            return;
        }

        $first->setOffset(0.0, 0.0);
        $handle->setOffset($first->size()->width, 0.0);
        $second->setOffset($first->size()->width + $handleMain, 0.0);
    }

    protected function contentIntrinsicWidth(float $height): float
    {
        $count = \count($this->children);
        if ($count < 3) {
            return 0.0;
        }

        if ($this->vertical) {
            return \max(
                $this->children[0]->intrinsicWidth($height),
                $this->children[2]->intrinsicWidth($height),
            );
        }

        return $this->children[0]->intrinsicWidth($height)
            + $this->divider
            + $this->children[2]->intrinsicWidth($height);
    }

    protected function contentIntrinsicHeight(float $width): float
    {
        $count = \count($this->children);
        if ($count < 3) {
            return 0.0;
        }

        if (!$this->vertical) {
            return \max(
                $this->children[0]->intrinsicHeight($width),
                $this->children[2]->intrinsicHeight($width),
            );
        }

        return $this->children[0]->intrinsicHeight($width)
            + $this->divider
            + $this->children[2]->intrinsicHeight($width);
    }
}
