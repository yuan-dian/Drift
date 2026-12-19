<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Layout\RenderBox;
use Drift\Layout\RenderIcon;
use Drift\Rendering\Color;
use Drift\Rendering\ColorToken;
use Drift\Rendering\Path;

/**
 * 矢量图标—— 无字体、无位图，图形数据住 `IconSet` 或调用方自己的 `Path`。
 *
 * ```php
 * Icon::make(IconName::Menu);                       // 16px，次要文字色
 * Icon::make(IconName::Search, 20.0)->color($c);    // 显式尺寸与颜色
 * Icon::path($myGlyph, 20.0);                       // 自绘路径（0..1 方格）
 * Icon::svg('M 5 12 L 19 12', 20.0);                // 标准 SVG path 数据（24 方格）
 * ```
 *
 * ★ **两个入口而不是"路径优先"的单一入口**：`make()` 的可断言字段是 `IconName`
 *   （"箭头方向对不对"只能从它判，Path 数据不透明），自绘路径没有名字可言。
 *   合并成一个收 `IconName|Path` 的入口会让 `iconName()` 的返回类型失去意义。
 * ★ **自绘路径的坐标口径与 `IconSet` 一致：0..1 方格**，由 `Path::scaled()` 在
 *   建盒时一次乘到 `$size`。这样同一份数据在 12 / 16 / 24 / 32 上形状一致，
 *   也是 `Button` 能复用它的原因（按钮的图标尺寸随字号推，调用方无从预知）。
 * ★ **不进语义树**（不给 `semantics()`）：图标是装饰 —— 它要么是按钮内容
 *   （可访问名由按钮给），要么纯装点。与 `Text` 同一条纪律（`SemanticsRole`
 *   类注释："叶子内容不给角色"）。
 * ★ **尺寸是逻辑像素**，与 `BoxConstraints` 同单位；`size` 同时决定线宽
 *   （默认 `max(1, size × 0.09)`，16px ⇒ 1.44px）。
 * ★ 用 `Path` 而不是 `Text` + 图标字体：见 `IconName` 的类注释（字模生成扫不到
 *   私有区码点 ⇒ 真机零宽隐形）。
 *
 * @api
 */
final class Icon extends RenderBoxWidget
{
    private float $size = 16.0;

    private ?Color $color = null;

    /** `0` = 按尺寸自动（见类注释）；显式给才覆盖 */
    private float $strokeWidth = 0.0;

    /** @param ?Path $glyph 归一化（0..1）路径；与 `$name` 恰好一个非 null */
    private function __construct(
        private readonly ?IconName $name,
        private readonly ?Path $glyph,
    ) {
        parent::__construct();
    }

    public static function make(IconName $name, float $size = 16.0): self
    {
        return (new self($name, null))->size($size);
    }

    /**
     * 标准 SVG 图标数据：`$d` 是 path 的 `d` 串（支持的命令见 `Path::fromSvg()`），
     * `$viewBox` 是方格边长（Lucide / Feather / Material 等常见图标集为 24）。
     *
     * ★ 与 `path()` 同样落到归一化路径：`$d` 的坐标 ÷ `$viewBox`，建盒时再乘 `$size`。
     * ★ 语法错在构造期就抛 `InvalidArgumentException`，不等到建盒。
     */
    public static function svg(string $d, float $size = 16.0, float $viewBox = 24.0): self
    {
        if ($viewBox <= 0.0) {
            throw new \InvalidArgumentException('Icon::svg() 的 viewBox 必须为正');
        }

        return (new self(null, Path::fromSvg($d)->scaled(1.0 / $viewBox)))->size($size);
    }

    /**
     * 自绘图标：`$glyph` 是**归一化到 0..1 方格**的路径（与 `IconSet` 同一口径）。
     *
     * ★ 线宽与颜色仍由本控件给，不要写进路径 —— 路径只有几何。
     * ★ 同一份路径要画两个尺寸是安全的：缩放在 `createRenderObject()` 的副本上做。
     */
    public static function path(Path $glyph, float $size = 16.0): self
    {
        return (new self(null, $glyph))->size($size);
    }

    /** 边长（逻辑像素；图标是正方形） */
    public function size(float $size): static
    {
        $this->mutate();
        $this->size = $size;

        return $this;
    }

    /** 颜色（`null` = 主题的次要文字色 `Muted`） */
    public function color(?Color $color): static
    {
        $this->mutate();
        $this->color = $color;

        return $this;
    }

    /** 线宽（`0` = 按尺寸自动） */
    public function strokeWidth(float $width): static
    {
        $this->mutate();
        $this->strokeWidth = $width;

        return $this;
    }

    /**
     * 画的是哪个内置图标；`null` = 自绘路径。
     *
     * ★ 存在的理由不是"给应用读"（应用自己传进去的），而是**可断言**：
     *   "箭头方向对不对"只能从这个字段判（`IconSet` 的 Path 数据不透明）。
     */
    public function iconName(): ?IconName
    {
        return $this->name;
    }

    public function createRenderObject(BuildContext $context): RenderBox
    {
        $name = $this->name;
        if ($name !== null) {
            $name = $name->mirrored($context->textDirection());
        }
        $glyph = $this->glyph;

        // 单一路径变量：`?Path` 与 `Path` 复用同一个名字在 AOT 下会被钉成可空类型
        $resolved = Path::create();
        if ($name !== null) {
            $resolved = IconSet::path($name, $this->size);
        } elseif ($glyph !== null) {
            // clone：`scaled()` 就地改，不能动调用方那份归一化数据
            $resolved = (clone $glyph)->scaled($this->size);
        }

        return new RenderIcon(
            $resolved,
            $this->color ?? $context->color(ColorToken::Muted),
            $this->strokeWidth > 0.0 ? $this->strokeWidth : max(1.0, $this->size * 0.09),
            $this->size,
        );
    }
}
