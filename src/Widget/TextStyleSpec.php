<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Geometry\TextDirection;
use Drift\Rendering\Color;
use Drift\Rendering\ColorToken;
use Drift\Text\FontSlant;
use Drift\Text\FontWeight;
use Drift\Text\FontWidth;
use Drift\Text\TextRole;
use Drift\Text\TextAlign;
use Drift\Text\TextStyle;

/**
 * 文本外观的声明：角色 + 基线 + 逐轴覆盖，整份不可变。
 *
 * ★ 每一轴都用 `null` 表示"没设"，只在设过时才落地。反面是"非空字段 + 隐含
 *   默认值"（`maxLines = 0` / `ellipsize = false`）：那不是覆盖，是**第二份基线**，
 *   `style()` 里带的行数会被它无条件盖掉 —— 同一个语义在不同轴上表现不同。
 * ★ 不可变 ⇒ 整体替换、可共享。`ReactiveText` 转交给内部 `Text` 直接传指针，
 *   不必逐轴 replay（那种复写在加轴时必然漂移）。
 * ★ {@see applyTo()} 是纯函数：逐轴矩阵不碰 `BuildContext`，一张表就能判完。
 * ★ 应用不直接传它：公开面只有 `TextStyleSetters` 的链式方法（A165），本类
 *   只是它们的载体 —— 再开一个"传整份 spec"的入口就是同一件事的第二种写法。
 *
 * @internal
 */
final class TextStyleSpec
{
    private function __construct(
        /** `null` = 未设置（由主题按 `Unset` 决定） */
        public readonly ?TextRole $role = null,
        /** `style()` 的整份替换基线；`null` = 用角色的 */
        public readonly ?TextStyle $base = null,
        public readonly ?float $size = null,
        public readonly ?bool $bold = null,
        public readonly ?FontWeight $weight = null,
        public readonly ?FontSlant $slant = null,
        public readonly ?FontWidth $width = null,
        /** @var array<string, bool>|null OpenType 特性开关；`null` = 没设 */
        public readonly ?array $features = null,
        /** @var array<string, float>|null 可变字体轴坐标；`null` = 没设 */
        public readonly ?array $variations = null,
        /** `0` 是合法值（不限行）；`null` 才是"没设" */
        public readonly ?int $maxLines = null,
        public readonly ?bool $ellipsize = null,
        /** 硬色：不随主题变 */
        public readonly ?Color $color = null,
        /** token 色：随主题；与 `color` 同给时 `color` 赢 */
        public readonly ?ColorToken $tone = null,
        /** 显式书写方向；`null` = 跟随 `Directionality` 语境 */
        public readonly ?TextDirection $direction = null,
        /** 内容盒内的水平对齐（需有界宽；`INF` 宽度不生效） */
        public readonly ?TextAlign $align = null,
    ) {
    }

    /** 空声明（什么都没设） */
    public static function blank(): self
    {
        return new self();
    }

    public function withRole(TextRole $role): self
    {
        return $this->copy(['role' => $role]);
    }

    public function withBase(TextStyle $base): self
    {
        return $this->copy(['base' => $base]);
    }

    public function withSize(float $size): self
    {
        return $this->copy(['size' => $size]);
    }

    public function withBold(bool $bold): self
    {
        return $this->copy(['bold' => $bold]);
    }

    public function withWeight(FontWeight $weight): self
    {
        return $this->copy(['weight' => $weight]);
    }

    public function withSlant(FontSlant $slant): self
    {
        return $this->copy(['slant' => $slant]);
    }

    public function withWidth(FontWidth $width): self
    {
        return $this->copy(['width' => $width]);
    }

    /** @param array<string, bool> $features */
    public function withFeatures(array $features): self
    {
        return $this->copy(['features' => $features]);
    }

    /** @param array<string, float> $variations */
    public function withVariations(array $variations): self
    {
        return $this->copy(['variations' => $variations]);
    }

    public function withMaxLines(int $maxLines): self
    {
        return $this->copy(['maxLines' => $maxLines]);
    }

    public function withEllipsize(bool $ellipsize): self
    {
        return $this->copy(['ellipsize' => $ellipsize]);
    }

    public function withColor(Color $color): self
    {
        return $this->copy(['color' => $color]);
    }

    public function withTone(ColorToken $tone): self
    {
        return $this->copy(['tone' => $tone]);
    }

    public function withDirection(TextDirection $direction): self
    {
        return $this->copy(['direction' => $direction]);
    }

    public function withAlign(TextAlign $align): self
    {
        return $this->copy(['align' => $align]);
    }

    /**
     * 逐轴覆盖：**只落"设过的"**（`0` / `false` 也是设过）。
     *
     * ★ 矩阵只有这一处 —— 加一根轴 = 这里一条 `if` + 一个 `with*` + 一个 setter。
     *   轴住 Widget 层是刻意的：轴列表是最易变的东西，不该让它去 `Theme` 里改。
     * ★ 主题相关的那两步（基线取谁、`tone` 解析成什么色）在
     *   `Traits\TextStyleResolution::resolvedStyle()` 里，那里才有 `ThemeData` ——
     *   `Widget` 不依赖 `Theme`（§4.3，唯一例外是 `BuildContext`）。
     */
    public function applyTo(TextStyle $style): TextStyle
    {
        if ($this->size !== null) {
            $style = $style->withSize($this->size);
        }

        if ($this->maxLines !== null) {
            $style = $style->withMaxLines($this->maxLines);
        }

        if ($this->ellipsize !== null) {
            $style = $style->withEllipsize($this->ellipsize);
        }

        if ($this->bold !== null) {
            $style = $style->withWeight($this->bold ? FontWeight::Bold : FontWeight::Regular);
        }

        if ($this->weight !== null) {
            $style = $style->withWeight($this->weight);
        }

        if ($this->slant !== null) {
            $style = $style->withSlant($this->slant);
        }

        if ($this->width !== null) {
            $style = $style->withWidth($this->width);
        }

        if ($this->features !== null) {
            $style = $style->withFeatures($this->features);
        }

        if ($this->variations !== null) {
            $style = $style->withVariations($this->variations);
        }

        if ($this->color !== null) {
            $style = $style->withArgb($this->color->toArgb());
        }

        if ($this->direction !== null) {
            $style = $style->withDirection($this->direction);
        }

        if ($this->align !== null) {
            $style = $style->withAlign($this->align);
        }

        return $style;
    }

    /**
     * 声明只增不改 ⇒ 不会用 `null` 清字段，`??` 合并足够（同 `TextStyle::copy`）。
     *
     * @param array<string, mixed> $changes
     */
    private function copy(array $changes): self
    {
        return new self(
            $changes['role'] ?? $this->role,
            $changes['base'] ?? $this->base,
            $changes['size'] ?? $this->size,
            $changes['bold'] ?? $this->bold,
            $changes['weight'] ?? $this->weight,
            $changes['slant'] ?? $this->slant,
            $changes['width'] ?? $this->width,
            $changes['features'] ?? $this->features,
            $changes['variations'] ?? $this->variations,
            $changes['maxLines'] ?? $this->maxLines,
            $changes['ellipsize'] ?? $this->ellipsize,
            $changes['color'] ?? $this->color,
            $changes['tone'] ?? $this->tone,
            $changes['direction'] ?? $this->direction,
            $changes['align'] ?? $this->align,
        );
    }
}
