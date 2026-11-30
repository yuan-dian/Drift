<?php
declare(strict_types=1);

namespace Drift\Text;

/**
 * 文本样式（字体族 / 字重 / 排版参数），属文本栈，与 widget 层的 `size()` / `bold()`
 * 不是同一个东西；widget 层的角色方法经主题解析后落成这里的值。
 *
 * ★ 对齐 / 行数上限 / 省略号必须在 style 里而非 layout 参数：排版缓存键是
 *   `(text, style, maxWidth, scale)`，凡是影响排版的输入都得进 style，
 *   否则同键不同结果、缓存撒谎。
 * ★ 尺寸是逻辑单位（DIP）；设备分辨率下的塑形由 `Scale` 负责。
 *
 * @api
 */
final readonly class TextStyle
{
    public readonly FontFamily $family;

    public function __construct(
        ?FontFamily $family = null,
        public float $size = 14.0,
        public FontWeight $weight = FontWeight::Regular,
        public FontSlant $slant = FontSlant::Normal,
        public float $lineHeight = 1.2,
        public float $letterSpacing = 0.0,
        public TextAlign $align = TextAlign::Start,
        /** 0 = 不限行数 */
        public int $maxLines = 0,
        public bool $ellipsize = false,
    ) {
        $this->family = $family ?? FontFamily::sans();
    }

    public static function of(float $size): self
    {
        return new self(null, $size);
    }

    public function withFamily(FontFamily $family): self
    {
        return $this->copy(['family' => $family]);
    }

    public function withSize(float $size): self
    {
        return $this->copy(['size' => $size]);
    }

    public function withWeight(FontWeight $weight): self
    {
        return $this->copy(['weight' => $weight]);
    }

    public function withSlant(FontSlant $slant): self
    {
        return $this->copy(['slant' => $slant]);
    }

    public function withLineHeight(float $lineHeight): self
    {
        return $this->copy(['lineHeight' => $lineHeight]);
    }

    public function withLetterSpacing(float $letterSpacing): self
    {
        return $this->copy(['letterSpacing' => $letterSpacing]);
    }

    public function withAlign(TextAlign $align): self
    {
        return $this->copy(['align' => $align]);
    }

    public function withMaxLines(int $maxLines): self
    {
        return $this->copy(['maxLines' => $maxLines]);
    }

    public function withEllipsize(bool $ellipsize): self
    {
        return $this->copy(['ellipsize' => $ellipsize]);
    }

    /** 排版结果的缓存键分量（完整键 = (text, style, maxWidth, scale)） */
    public function cacheKey(): string
    {
        return implode('|', [
            $this->family->name,
            $this->family->logical ? 'L' : 'N',
            (string) $this->size,
            (string) $this->weight->value,
            $this->slant->value,
            (string) $this->lineHeight,
            (string) $this->letterSpacing,
            $this->align->value,
            (string) $this->maxLines,
            $this->ellipsize ? 'E' : '-',
        ]);
    }

    /**
     * 逐字段比较，不走 `cacheKey()`：后者要拼字符串（10 次转换），
     * 而 `equals()` 在每帧每文本的热路径上。
     */
    public function equals(TextStyle $other): bool
    {
        return $this->size === $other->size
            && $this->family->equals($other->family)
            && $this->weight === $other->weight
            && $this->slant === $other->slant
            && $this->lineHeight === $other->lineHeight
            && $this->letterSpacing === $other->letterSpacing
            && $this->align === $other->align
            && $this->maxLines === $other->maxLines
            && $this->ellipsize === $other->ellipsize;
    }

    /**
     * 派生新样式；什么都没变就返回 `$this`。
     * `Text::resolveStyle()` 每帧都派生，参数通常与默认值相同 ⇒ 不短路就白造对象，
     * 且"同一样式"失去身份可比性。
     *
     * @param array<string, mixed> $changes
     */
    private function copy(array $changes): self
    {
        $family = $changes['family'] ?? $this->family;
        $size = $changes['size'] ?? $this->size;
        $weight = $changes['weight'] ?? $this->weight;
        $slant = $changes['slant'] ?? $this->slant;
        $lineHeight = $changes['lineHeight'] ?? $this->lineHeight;
        $letterSpacing = $changes['letterSpacing'] ?? $this->letterSpacing;
        $align = $changes['align'] ?? $this->align;
        $maxLines = $changes['maxLines'] ?? $this->maxLines;
        $ellipsize = $changes['ellipsize'] ?? $this->ellipsize;

        if ($family === $this->family
            && $size === $this->size
            && $weight === $this->weight
            && $slant === $this->slant
            && $lineHeight === $this->lineHeight
            && $letterSpacing === $this->letterSpacing
            && $align === $this->align
            && $maxLines === $this->maxLines
            && $ellipsize === $this->ellipsize
        ) {
            return $this;
        }

        return new self($family, $size, $weight, $slant, $lineHeight, $letterSpacing, $align, $maxLines, $ellipsize);
    }
}
