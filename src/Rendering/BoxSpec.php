<?php
declare(strict_types=1);

namespace Drift\Rendering;

/**
 * 盒样式**声明**：用户经 `->background()` / `->border()` / `->radius()` 说的那几句。
 *
 * 与 {@see BoxStyle} 的分工是本类存在的理由：`BoxStyle` 是**已解析值**（每根轴都有值，
 * 没有"没设"），本类是**声明**（每根轴都能是"没设"）。两者混成一个类型时，"没设"只能
 * 借 `0.0` / `null` 兼职 ⇒ `->radius(0)` 表达不出直角（被当成没设、静默回退主题值），
 * `->radius(12)` 又会把底与边一起顶掉。三态分家后，两条都不成立。
 *
 * 轴的口径（**每根轴都能表达"没设"**）：
 *   - `null` = 没设 ⇒ 取主题基线；非 null = 明确值。
 *   - `borderWidth = 0.0` / `radius = 0.0` 是**明确值**（无边框 / 直角），不是"没设"。
 *   - 底是**一维**（{@see BoxStyle::hasBackground()} 已把实色与渐变合成一维）⇒ 声明任一
 *     即整维替换，否则"主题有渐变 + 用户设实色"会让实色静默看不见。
 *   - "明确无底"用 `Color::transparent()`，不另开一个布尔 —— 透明底与没底在画面上等价，
 *     而多一个布尔就是同一维的第二份状态。
 *   - ★ 虚线轴只有两态（没设 / 图案）：`DashPattern` 拒绝零长度，造不出"实线"值对象。
 *     主题样式族（`Card` / `AppBar` / `Button`）从不设虚线 ⇒ `null` 落到主题仍是实线。
 *     将来主题若设虚线，这里要补第三态，否则"改回实线"静默失效。
 *
 * @internal 只给 `Modifier` 与控件解析路径用；应用侧写 `BoxStyle`（值）或修饰符（声明）
 */
final readonly class BoxSpec
{
    public function __construct(
        public ?Color $background = null,
        public ?Color $borderColor = null,
        public ?float $borderWidth = null,
        public ?float $radius = null,
        public ?Gradient $backgroundGradient = null,
        public ?DashPattern $borderDash = null,
        public ?Gradient $borderGradient = null,
    ) {
    }

    /** 一个轴都没声明（等同"没有这份声明"） */
    public static function none(): self
    {
        return new self();
    }

    /** 一个轴都没声明 ⇒ 解析结果恒等于主题基线 */
    public function isBlank(): bool
    {
        return $this->background === null
            && $this->borderColor === null
            && $this->borderWidth === null
            && $this->radius === null
            && $this->backgroundGradient === null
            && $this->borderDash === null
            && $this->borderGradient === null;
    }

    public function withBackground(Color $color): self
    {
        return new self($color, $this->borderColor, $this->borderWidth, $this->radius, $this->backgroundGradient, $this->borderDash, $this->borderGradient);
    }

    public function withBackgroundGradient(Gradient $gradient): self
    {
        return new self($this->background, $this->borderColor, $this->borderWidth, $this->radius, $gradient, $this->borderDash, $this->borderGradient);
    }

    /** 撤掉渐变声明（实色若也在，它重新算数） */
    public function withoutBackgroundGradient(): self
    {
        if ($this->backgroundGradient === null) {
            return $this;
        }

        return new self($this->background, $this->borderColor, $this->borderWidth, $this->radius, null, $this->borderDash, $this->borderGradient);
    }

    /** 颜色与宽度一起设：`border(Color, float)` 是唯一入口，所以不会出现"半条边" */
    public function withBorder(Color $color, float $width): self
    {
        return new self($this->background, $color, $width, $this->radius, $this->backgroundGradient, $this->borderDash, $this->borderGradient);
    }

    public function withBorderGradient(Gradient $gradient, float $width): self
    {
        return new self($this->background, $this->borderColor, $width, $this->radius, $this->backgroundGradient, $this->borderDash, $gradient);
    }

    public function withoutBorderGradient(): self
    {
        if ($this->borderGradient === null) {
            return $this;
        }

        return new self($this->background, $this->borderColor, $this->borderWidth, $this->radius, $this->backgroundGradient, $this->borderDash, null);
    }

    /** 只改图案，不动颜色与宽度（两维各有各的入口，顺序无关） */
    public function withBorderDash(?DashPattern $dash): self
    {
        return new self($this->background, $this->borderColor, $this->borderWidth, $this->radius, $this->backgroundGradient, $dash, $this->borderGradient);
    }

    public function withRadius(float $radius): self
    {
        return new self($this->background, $this->borderColor, $this->borderWidth, $radius, $this->backgroundGradient, $this->borderDash, $this->borderGradient);
    }

    /**
     * 声明叠在主题基线上 ⇒ 解析值。**全仓唯一的盒样式合并点**。
     *
     * 逐轴 `??`：没设取基线，设了就整轴替换。没有"组"的概念 —— `withBorder()` 一次写
     * 颜色与宽度，`withBorderDash()` 只写图案，所以不存在"用户只设了半个边框"要和基线
     * 拼的情况（旧 `BoxStyle::mergedOver()` 的整组取边就是在补这个，已删）。
     */
    public function resolve(BoxStyle $theme): BoxStyle
    {
        $hasBackground = $this->background !== null || $this->backgroundGradient !== null;

        return new BoxStyle(
            $hasBackground ? $this->background : $theme->background,
            $this->borderColor ?? $theme->borderColor,
            $this->borderWidth ?? $theme->borderWidth,
            $this->radius ?? $theme->radius,
            $hasBackground ? $this->backgroundGradient : $theme->backgroundGradient,
            $this->borderDash ?? $theme->borderDash,
            $this->borderGradient ?? $theme->borderGradient,
        );
    }
}
