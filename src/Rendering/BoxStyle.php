<?php
declare(strict_types=1);

namespace Drift\Rendering;

/**
 * 盒样式：只管"画成什么样"，不管几何。
 *
 * 语义颜色走主题角色、盒绘制样式走这里、文本样式走文本族、宽高间距走几何面。
 * `null` 字段 = 该项不绘制。
 *
 * @api
 */
final readonly class BoxStyle
{
    public function __construct(
        public ?Color $background = null,
        public ?Color $borderColor = null,
        public float $borderWidth = 0.0,   // 0 = 无边框
        public float $radius = 0.0,        // 0 = 直角
        /**
         * 底色渐变（盒内比例坐标，画时调 `resolvedTo()`）。与 `background` 并存时渐变赢。
         * 不合并成 `?Color|?Gradient`：联合类型在 tpc 下退化成 `php::Var`；
         * 拆成两个可空字段由 `hasBackground()` 统一表达，不构成两份状态。
         */
        public ?Gradient $backgroundGradient = null,
        /**
         * 边框虚线图案（`null` = 实线）。只影响那一次描边，没有边框时什么也不做。
         * 用 `?DashPattern` 而非两个 float：图案有 `phase`，散开就是同一维度的两份状态。
         * ★ 真机（Skia）画真虚线，软光栅降级为实线 ⇒ 效果只能真机看图验，golden 抓不到。
         */
        public ?DashPattern $borderDash = null,
        /**
         * 边框渐变（盒内比例坐标，与 `backgroundGradient` 同口径）。与 `borderColor` 并存时渐变赢。
         * 拆两个字段而不是联合类型：理由同 `backgroundGradient`（tpc 下联合退化成 `php::Var`）。
         */
        public ?Gradient $borderGradient = null,
    ) {
    }

    public static function none(): self
    {
        return new self();
    }

    /**
     * 逐字段 with-改写。
     * 不做带默认值的 `copyWith`：那需要哨兵区分"没传"与"传 null"。
     */
    public function withBackground(Color $color): self
    {
        return new self($color, $this->borderColor, $this->borderWidth, $this->radius, $this->backgroundGradient, $this->borderDash, $this->borderGradient);
    }

    /** 底色换成渐变（`Gradient::vertical()` 这类盒内比例的形态） */
    public function withBackgroundGradient(Gradient $gradient): self
    {
        return new self($this->background, $this->borderColor, $this->borderWidth, $this->radius, $gradient, $this->borderDash, $this->borderGradient);
    }

    /** 清掉渐变（若有实色底，它重新生效） */
    public function withoutBackgroundGradient(): self
    {
        if ($this->backgroundGradient === null) {
            return $this;
        }

        return new self($this->background, $this->borderColor, $this->borderWidth, $this->radius, null, $this->borderDash, $this->borderGradient);
    }

    public function withBorder(Color $color, float $width): self
    {
        return new self($this->background, $color, $width, $this->radius, $this->backgroundGradient, $this->borderDash, $this->borderGradient);
    }

    /**
     * 边框换成渐变（盒内比例坐标，与 `backgroundGradient` 同口径）。
     *
     * 与 `withBorder()` 的关系：渐变赢（`borderPaint()` 先看渐变），实色只在
     * 渐变被清掉后回画面 —— 传 `null` 可无损回退。
     */
    public function withBorderGradient(?Gradient $gradient, float $width): self
    {
        return new self($this->background, $this->borderColor, $width, $this->radius, $this->backgroundGradient, $this->borderDash, $gradient);
    }

    /** 清掉边框渐变（回退到 `withBorder()` 设的实色，若有） */
    public function withoutBorderGradient(): self
    {
        if ($this->borderGradient === null) {
            return $this;
        }

        return new self($this->background, $this->borderColor, $this->borderWidth, $this->radius, $this->backgroundGradient, $this->borderDash, null);
    }

    public function withRadius(float $radius): self
    {
        return new self($this->background, $this->borderColor, $this->borderWidth, $radius, $this->backgroundGradient, $this->borderDash, $this->borderGradient);
    }

    /**
     * 边框改虚线（`null` = 回到实线）。
     *
     * ★ 只改图案、**不动颜色与宽度** —— 调用方通常写成
     *   `->border(色, 2)->borderDash(DashPattern::dashed(6, 4))`，
     *   两个方法各自只负责一维。
     */
    public function withBorderDash(?DashPattern $dash): self
    {
        return new self($this->background, $this->borderColor, $this->borderWidth, $this->radius, $this->backgroundGradient, $dash, $this->borderGradient);
    }

    /** 有底（实色或渐变）—— 判据统一在这里，画的地方不用各写一遍 */
    public function hasBackground(): bool
    {
        return $this->background !== null || $this->backgroundGradient !== null;
    }

    public function hasBorder(): bool
    {
        return $this->borderWidth > 0.0
            && ($this->borderColor !== null || $this->borderGradient !== null);
    }

    /** 什么也不画 ⇒ 渲染层可以整个跳过（零成本路径） */
    public function isNone(): bool
    {
        return !$this->hasBackground() && !$this->hasBorder();
    }

    /**
     * **一个样式字段都没设过** —— 与 `isNone()` 是两件事，别互换。
     *
     * ★ 差别只在"设了但不画"的组合：只设了圆角（无底无边）、或只设了边框色而宽度
     *   为 0。那些情况 `isNone()` 为真（画面确实一样），但**声明确实发生过** ——
     *   `Modifier::isDefault()` 与 `withoutBoxVisual()` 要的正是"发生过没有"：
     *   前者决定"声明了修饰却无处可去"要不要响亮失败，后者决定要不要剥。
     *   拿 `isNone()` 当这个判据 ⇒ `->radius(4)` 会被当成"没声明"，静默丢掉。
     */
    public function isBlank(): bool
    {
        return $this->background === null
            && $this->backgroundGradient === null
            && $this->borderColor === null
            && $this->borderGradient === null
            && $this->radius === 0.0
            // ★ 只设了虚线也算"设过"：它确实会改变画面（一旦有边框），
            //   漏这一项 ⇒ `->borderDash(...)` 被当成"没声明"、静默丢掉。
            && $this->borderDash === null;
    }

    /**
     * 底色的画笔（渐变比例坐标在这里按盒尺寸落成绝对像素）。
     *
     * 收口成一个方法：三个自绘 chrome 的渲染盒各自写"有底就 Paint::fill"时，
     * 加渐变要各改一遍，漏一处静默不生效。
     * `null` = 没有底。只有渐变时 base color 取第一个色标 —— 它的 alpha 参与
     * "能不能走不透明快路"，取色标才不会把半透明渐变错当成不透明。
     */
    public function backgroundPaint(float $width, float $height): ?Paint
    {
        if ($this->backgroundGradient !== null) {
            $base = $this->background ?? $this->backgroundGradient->colors[0];

            return Paint::fill($base)->withGradient($this->backgroundGradient->resolvedTo($width, $height));
        }

        if ($this->background !== null) {
            return Paint::fill($this->background);
        }

        return null;
    }

    /**
     * 边框的画笔（渐变比例坐标在这里按盒尺寸落成绝对像素）。
     *
     * 与 `backgroundPaint()` 同一个理由：收口一处，加渐变时不会漏某个 chrome。
     * 只有渐变时 base color 取第一个色标（alpha 参与不透明快路径）。
     * `null` = 没有边框。
     */
    public function borderPaint(float $width, float $height): ?Paint
    {
        if (!$this->hasBorder()) {
            return null;
        }

        $gradient = $this->borderGradient;
        $color = $this->borderColor;
        if ($color === null) {
            if ($gradient === null) {
                return null; // hasBorder() 已挡，防御
            }
            $color = $gradient->colors[0];
        }

        $paint = Paint::stroke($color, $this->borderWidth);
        if ($gradient !== null) {
            $paint = $paint->withGradient($gradient->resolvedTo($width, $height));
        }

        return $this->borderDash !== null ? $paint->withDash($this->borderDash) : $paint;
    }

    /**
     * 用户盒叠在主题盒上：用户设了的整组赢，没设的取主题。
     *
     * 收成一个方法：逐字段手写时每加一个字段要改所有调用点，漏一处静默丢能力
     * （`AppBar` 的 `borderDash` 就这么丢的）。边框四件（色 / 宽 / 图案 / 渐变）
     * 整组取一边 —— 只设颜色不设宽度时不该和主题宽度拼成一半。
     * `radius` 的哨兵是 0 而不是 `null`（历史口径）。
     */
    public function mergedOver(BoxStyle $theme): self
    {
        $border = $this->hasBorder();

        return new self(
            $this->background ?? $theme->background,
            $border ? $this->borderColor : $theme->borderColor,
            $border ? $this->borderWidth : $theme->borderWidth,
            $this->radius > 0.0 ? $this->radius : $theme->radius,
            $this->backgroundGradient ?? $theme->backgroundGradient,
            $border ? $this->borderDash : $theme->borderDash,
            $border ? $this->borderGradient : $theme->borderGradient,
        );
    }

    /**
     * 两份样式的插值（`Modifier::lerp()` 唯一消费者）。
     *
     * ★ `null` 底 / 边按**全透明**插值 ⇒ 底色能淡入淡出，而不是"到点才跳出来"。
     * ★ 渐变 / 虚线**不插值**：图案没有中间态，插出来的东西谁都没声明过 ⇒ 取目标。
     *
     * @api
     */
    public static function lerp(self $from, self $to, float $t): self
    {
        if ($t >= 1.0) {
            return $to;
        }

        return new self(
            self::mixColor($from->background, $to->background, $t),
            self::mixColor($from->borderColor, $to->borderColor, $t),
            $from->borderWidth + ($to->borderWidth - $from->borderWidth) * $t,
            $from->radius + ($to->radius - $from->radius) * $t,
            $to->backgroundGradient,
            $to->borderDash,
            $to->borderGradient,
        );
    }

    /** `null` 当全透明：两端都空 ⇒ 仍空（不白造一个透明色对象） */
    private static function mixColor(?Color $a, ?Color $b, float $t): ?Color
    {
        if ($a === null && $b === null) {
            return null;
        }

        return Color::lerp($a ?? Color::transparent(), $b ?? Color::transparent(), $t);
    }

    public function equals(BoxStyle $other): bool
    {
        return $this->sameColor($this->background, $other->background)
            && $this->sameColor($this->borderColor, $other->borderColor)
            && $this->borderWidth === $other->borderWidth
            && $this->borderGradient == $other->borderGradient
            && $this->radius === $other->radius
            // 渐变是值对象 ⇒ `==`（同构不同实例仍是"同一样式"）
            && $this->backgroundGradient == $other->backgroundGradient
            // 虚线同理（`DashPattern` 没有 `equals()`，三个 float 字段用 `==` 足够）
            && $this->borderDash == $other->borderDash;
    }

    private function sameColor(?Color $a, ?Color $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }
        return $a->equals($b);
    }
}
