<?php
declare(strict_types=1);

namespace Drift\Widget\Traits;

use Drift\Geometry\TextDirection;
use Drift\Rendering\Color;
use Drift\Rendering\ColorToken;
use Drift\Text\FontSlant;
use Drift\Text\FontWeight;
use Drift\Text\FontWidth;
use Drift\Text\TextAlign;
use Drift\Text\TextRole;
use Drift\Text\TextStyle;
use Drift\Widget\TextStyleSpec;

/**
 * 文本外观的写侧：链式 setter，落到一份 {@see TextStyleSpec}。
 *
 * ★ 声明只存一份（`$textSpec`），派生只在一处（`TextStyleSpec::resolve()`）⇒
 *   "加一根轴要改 5 个地方"退化成两处：这里加一个 setter、spec 里加一个 `with*`。
 * ★ 字段住 trait 而不是 `Widget`：`Row` / `Column` 不该为一个指针付费
 *   （同 `InteractionSpec` 的理由）；常规文本不调这些 setter 时 `$textSpec` 恒 `null`。
 * ★ 链式统一 `mutate()` 开头、`return $this` 收尾（§15.2）。
 *
 * @internal
 */
trait TextStyleSetters
{
    private ?TextStyleSpec $textSpec = null;

    public function title(): static { return $this->edit(static fn (TextStyleSpec $s): TextStyleSpec => $s->withRole(TextRole::Title)); }
    public function heading(): static { return $this->edit(static fn (TextStyleSpec $s): TextStyleSpec => $s->withRole(TextRole::Heading)); }
    public function body(): static { return $this->edit(static fn (TextStyleSpec $s): TextStyleSpec => $s->withRole(TextRole::Body)); }
    public function caption(): static { return $this->edit(static fn (TextStyleSpec $s): TextStyleSpec => $s->withRole(TextRole::Caption)); }
    public function error(): static { return $this->edit(static fn (TextStyleSpec $s): TextStyleSpec => $s->withRole(TextRole::Error)); }

    public function size(float $pt): static { return $this->edit(static fn (TextStyleSpec $s): TextStyleSpec => $s->withSize($pt)); }
    public function bold(bool $v = true): static { return $this->edit(static fn (TextStyleSpec $s): TextStyleSpec => $s->withBold($v)); }
    public function weight(FontWeight $weight): static { return $this->edit(static fn (TextStyleSpec $s): TextStyleSpec => $s->withWeight($weight)); }
    public function slant(FontSlant $slant): static { return $this->edit(static fn (TextStyleSpec $s): TextStyleSpec => $s->withSlant($slant)); }
    /** 字宽（与盒子的 `width(float)` 区分，故带 `font` 前缀） */
    public function fontWidth(FontWidth $width): static { return $this->edit(static fn (TextStyleSpec $s): TextStyleSpec => $s->withWidth($width)); }

    /** @param array<string, bool> $features OpenType 特性开关（tag => 启用） */
    public function features(array $features): static { return $this->edit(static fn (TextStyleSpec $s): TextStyleSpec => $s->withFeatures($features)); }

    /** @param array<string, float> $variations 可变字体轴坐标（tag => 值） */
    public function variations(array $variations): static { return $this->edit(static fn (TextStyleSpec $s): TextStyleSpec => $s->withVariations($variations)); }
    public function maxLines(int $n): static { return $this->edit(static fn (TextStyleSpec $s): TextStyleSpec => $s->withMaxLines($n)); }
    public function ellipsize(bool $v = true): static { return $this->edit(static fn (TextStyleSpec $s): TextStyleSpec => $s->withEllipsize($v)); }

    /** 整份替换角色样式（逃生口）；未带颜色时仍继承角色色 */
    public function style(TextStyle $style): static { return $this->edit(static fn (TextStyleSpec $s): TextStyleSpec => $s->withBase($style)); }

    /** 硬色：不随主题变（品牌色 / 反白）；跟随主题请用 `tone()` */
    public function color(Color $color): static { return $this->edit(static fn (TextStyleSpec $s): TextStyleSpec => $s->withColor($color)); }

    /** token 色：随主题解析；与 `color()` 同时给时 `color()` 优先 */
    public function tone(ColorToken $token): static { return $this->edit(static fn (TextStyleSpec $s): TextStyleSpec => $s->withTone($token)); }

    /** 显式书写方向（默认跟随 `Directionality` 语境） */
    public function direction(TextDirection $direction): static { return $this->edit(static fn (TextStyleSpec $s): TextStyleSpec => $s->withDirection($direction)); }

    /** 内容盒内的水平对齐；需有界宽（如 `->width(W)`），`INF` 宽度不生效 */
    public function align(TextAlign $align): static { return $this->edit(static fn (TextStyleSpec $s): TextStyleSpec => $s->withAlign($align)); }

    /** 声明的角色（未设 ⇒ `Unset`，由主题给默认） */
    public function role(): TextRole
    {
        $spec = $this->textSpec;
        $role = $spec === null ? null : $spec->role;

        return $role ?? TextRole::Unset;
    }

    /**
     * 派生侧的唯一读口。
     *
     * @internal
     */
    public function textStyleSpec(): ?TextStyleSpec
    {
        return $this->textSpec;
    }

    /** 唯一的写入口：`mutate()` + 造新 spec（不可变 ⇒ 整体替换） */
    private function edit(\Closure $changes): static
    {
        $this->mutate();

        $spec = $this->textSpec;
        $this->textSpec = $changes($spec === null ? TextStyleSpec::blank() : $spec);

        return $this;
    }
}
