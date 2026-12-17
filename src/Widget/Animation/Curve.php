<?php
declare(strict_types=1);

namespace Drift\Widget\Animation;

/**
 * 缓动曲线 —— 把**线性进度**映射成**缓动进度**（定义域与值域都是 `0..1`）。
 *
 * ```php
 * $c = AnimationController::make(240.0)->curve(Curve::easeOut());
 * ```
 *
 * ★ **端点必须不动**：`map(0) === 0.0`、`map(1) === 1.0`。这条不是审美 ——
 *   动画跑完停在 `1.0` 时若曲线给了 `0.9997`，控件就永远差那 0.3% 到不了终点
 *   （现象是"动画结束后元素还偏一像素"，且**没有任何报错**）。
 *
 * ★ **为什么是 `int $kind` + `switch` 而不是每根曲线一个类**：tpc 会把只有一个
 *   实现的虚方法**去虚化**（§24.2 #31），而"曲线"天然是**纯函数表**，没有多态
 *   需求。同 `ToggleBase` 的裁决：行为走 `int` 分支，形态才用继承。
 *
 * ★ **只用闭式多项式**（二次 / 三次 / 五次，一律连乘），不用 cubic-bezier、
 *   不用 `pow()`：`pow()` 在不同 libm 下末位有差异，会破坏 §14.1 的"同一棵树
 *   两个后端像素一致"（与 `RenderSpinner` 禁 `cos/sin` 同一条纪律）。连乘是
 *   IEEE 754 精确舍入，同一份代码两个后端逐位相同。cubic-bezier 要数值求解，
 *   等有真消费者再议。
 *
 * @api
 */
final class Curve
{
    /** @internal 线性：`map(t) = t`（默认曲线 —— 不给曲线时行为可预测） */
    public const int LINEAR = 0;

    /** @internal 慢起快收：`t²`（"东西开始动了"） */
    public const int EASE_IN = 1;

    /** @internal 快起慢收：`1-(1-t)²`（"东西停下来了" —— 交互反馈的默认手感） */
    public const int EASE_OUT = 2;

    /** @internal 两头慢中间快（"从 A 到 B"） */
    public const int EASE_IN_OUT = 3;

    /** @internal 三次慢起快收：`t³`（比 `EASE_IN` 更"拖"的起步） */
    public const int EASE_IN_CUBIC = 4;

    /** @internal 三次快起慢收：`1-(1-t)³`（转场淡入的默认手感，比二次更"干脆地停"） */
    public const int EASE_OUT_CUBIC = 5;

    /** @internal 三次两头慢中间快（Material standard 的闭式近似） */
    public const int EASE_IN_OUT_CUBIC = 6;

    /** @internal 五次快起慢收：`1-(1-t)⁵`（强调型收尾 —— 一上来就冲，末尾几乎停住） */
    public const int EASE_OUT_QUINT = 7;

    private function __construct(private readonly int $kind)
    {
    }

    public static function linear(): self
    {
        return new self(self::LINEAR);
    }

    public static function easeIn(): self
    {
        return new self(self::EASE_IN);
    }

    public static function easeOut(): self
    {
        return new self(self::EASE_OUT);
    }

    public static function easeInOut(): self
    {
        return new self(self::EASE_IN_OUT);
    }

    public static function easeInCubic(): self
    {
        return new self(self::EASE_IN_CUBIC);
    }

    public static function easeOutCubic(): self
    {
        return new self(self::EASE_OUT_CUBIC);
    }

    public static function easeInOutCubic(): self
    {
        return new self(self::EASE_IN_OUT_CUBIC);
    }

    public static function easeOutQuint(): self
    {
        return new self(self::EASE_OUT_QUINT);
    }

    /** @internal 调试与夹具用（`Curve` 是不可变值，比较 kind 即比较曲线） */
    public function kind(): int
    {
        return $this->kind;
    }

    /**
     * 线性进度 ⇒ 缓动进度。
     *
     * ★ 入参**夹取**而不报错（同 `Progress` 的裁决）：帧时间戳抖动可能给出
     *   `1.0000001`，为它 Fatal 不值得；曲线是纯函数，夹取是它的定义域边界。
     */
    public function map(float $t): float
    {
        if ($t <= 0.0) {
            return 0.0;
        }

        if ($t >= 1.0) {
            return 1.0;
        }

        $inv = 1.0 - $t;
        $kind = $this->kind;

        // ★★ **不用 `switch`**：本仓 `src/` 此前零处 `switch`，而 tpc 给
        //   `switch ($this->kind)` 生成的属性读**不加 `php::toInt()`** ⇒
        //   `php::Int tmp = this_.attr(...)` ⇒ **C2440**（Variant → Int），
        //   只有 T2 构建看得见（解释器 smoke 全绿）。按 `ToggleBase` 的既有
        //   写法用 `===` 比较链 —— 那是已经被 AOT 编过的形状。
        if ($kind === self::EASE_IN) {
            return $t * $t;
        }

        if ($kind === self::EASE_OUT) {
            return 1.0 - $inv * $inv;
        }

        if ($kind === self::EASE_IN_OUT) {
            if ($t < 0.5) {
                return 2.0 * $t * $t;
            }

            return 1.0 - 2.0 * $inv * $inv;
        }

        // ★ 以下三次 / 五次一律连乘（左结合），与上面 `2.0 * $t * $t` 同形状：
        //   4 是 2 的幂，`4.0 * $t * ...` 的缩放精确、不舍入，故与 `4*(t*t*t)`
        //   逐位相同；换成 `pow()` 才会在不同 libm 下漂末位。
        if ($kind === self::EASE_IN_CUBIC) {
            return $t * $t * $t;
        }

        if ($kind === self::EASE_OUT_CUBIC) {
            return 1.0 - $inv * $inv * $inv;
        }

        if ($kind === self::EASE_IN_OUT_CUBIC) {
            if ($t < 0.5) {
                return 4.0 * $t * $t * $t;
            }

            return 1.0 - 4.0 * $inv * $inv * $inv;
        }

        if ($kind === self::EASE_OUT_QUINT) {
            return 1.0 - $inv * $inv * $inv * $inv * $inv;
        }

        return $t;
    }
}
