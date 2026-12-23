<?php
declare(strict_types=1);

namespace Drift\Text;

use Drift\Geometry\TextDirection;

/**
 * 文本样式（字体族 / 字重 / 排版参数 / 颜色），属文本栈；widget 层的 `size()` /
 * `bold()` / `color()` 经主题解析后落成这里的值。
 *
 * ★ 对齐 / 行数上限 / 省略号必须在 style 里而非 layout 参数：排版缓存键是
 *   `(text, style, maxWidth, scale)`，凡是影响排版的输入都得进 style，
 *   否则同键不同结果、缓存撒谎。
 * ★ **颜色是唯一不进 `cacheKey()` 的字段**：它只参与绘制，不影响塑形。放进来
 *   只为"颜色属于样式"这一个来源，缓存键仍按排版输入算。
 * ★ 颜色用 `int argb` 而不是 `Color`：`Text` 层不许依赖 `Rendering`（§4.3），
 *   与 `TextSpan::$argb` 同一条表示。`-1` = 未指定，由调用方决定回落。
 * ★ 尺寸是逻辑单位（DIP）；设备分辨率下的塑形由 `Scale` 负责。
 *
 * @api
 */
final readonly class TextStyle
{
    public readonly FontFamily $family;

    /** 排版缓存键（构造期算一次；只读值对象永不变） */
    private string $cacheKey;

    public function __construct(
        ?FontFamily $family = null,
        public float $size = 14.0,
        public FontWeight $weight = FontWeight::Regular,
        public FontSlant $slant = FontSlant::Normal,
        public FontWidth $width = FontWidth::Normal,
        public float $lineHeight = 1.2,
        public float $letterSpacing = 0.0,
        public TextAlign $align = TextAlign::Start,
        /** 0 = 不限行数 */
        public int $maxLines = 0,
        public bool $ellipsize = false,
        /** `-1` = 未指定；由调用方决定回落（主题角色色 / 黑） */
        public int $argb = -1,
        /** 段落基础方向（UAX #9 段落级别） */
        public TextDirection $direction = TextDirection::Ltr,
        /** @var array<string, bool> OpenType 特性开关（tag => 启用） */
        public array $features = [],
        /** @var array<string, float> 可变字体轴坐标（tag => 值） */
        public array $variations = [],
    ) {
        $this->family = $family ?? FontFamily::sans();
        $this->cacheKey = \implode('|', [
            $this->family->name,
            $this->family->logical ? 'L' : 'N',
            (string) $this->size,
            (string) $this->weight->value,
            $this->slant->value,
            (string) $this->width->value,
            (string) $this->lineHeight,
            (string) $this->letterSpacing,
            $this->align->value,
            (string) $this->maxLines,
            $this->ellipsize ? 'E' : '-',
            $this->direction->value,
            self::mapKey($this->features, static fn (bool $on): string => $on ? '1' : '0'),
            self::mapKey($this->variations, static fn (float $v): string => (string) $v),
        ]);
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

    public function withWidth(FontWidth $width): self
    {
        return $this->copy(['width' => $width]);
    }

    /** @param array<string, bool> $features OpenType 特性开关（tag => 启用） */
    public function withFeatures(array $features): self
    {
        $normalized = [];
        foreach ($features as $tag => $on) {
            $normalized[$tag] = (bool) $on;
        }
        \ksort($normalized);

        return $this->copy(['features' => $normalized]);
    }

    /** @param array<string, float> $variations 可变字体轴坐标（tag => 值） */
    public function withVariations(array $variations): self
    {
        $normalized = [];
        foreach ($variations as $tag => $value) {
            $normalized[$tag] = (float) $value;
        }
        \ksort($normalized);

        return $this->copy(['variations' => $normalized]);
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

    /** 颜色只影响绘制，不改排版缓存键（见类注释） */
    public function withArgb(int $argb): self
    {
        return $this->copy(['argb' => $argb]);
    }

    public function withDirection(TextDirection $direction): self
    {
        return $this->copy(['direction' => $direction]);
    }

    /** 排版结果的缓存键分量（完整键 = (text, style, maxWidth, scale)）；**不含颜色** */
    public function cacheKey(): string
    {
        return $this->cacheKey;
    }

    /**
     * @param array<string, mixed> $map
     * @param callable(mixed): string $format
     */
    private static function mapKey(array $map, callable $format): string
    {
        if ($map === []) {
            return '';
        }
        \ksort($map);
        $parts = [];
        foreach ($map as $tag => $value) {
            $parts[] = $tag . '=' . $format($value);
        }

        return \implode(',', $parts);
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
            && $this->width === $other->width
            && $this->features == $other->features
            && $this->variations == $other->variations
            && $this->lineHeight === $other->lineHeight
            && $this->letterSpacing === $other->letterSpacing
            && $this->align === $other->align
            && $this->maxLines === $other->maxLines
            && $this->ellipsize === $other->ellipsize
            && $this->argb === $other->argb
            && $this->direction === $other->direction;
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
        $width = $changes['width'] ?? $this->width;
        $features = $changes['features'] ?? $this->features;
        $variations = $changes['variations'] ?? $this->variations;
        $lineHeight = $changes['lineHeight'] ?? $this->lineHeight;
        $letterSpacing = $changes['letterSpacing'] ?? $this->letterSpacing;
        $align = $changes['align'] ?? $this->align;
        $maxLines = $changes['maxLines'] ?? $this->maxLines;
        $ellipsize = $changes['ellipsize'] ?? $this->ellipsize;
        $argb = $changes['argb'] ?? $this->argb;
        $direction = $changes['direction'] ?? $this->direction;

        if ($family === $this->family
            && $size === $this->size
            && $weight === $this->weight
            && $slant === $this->slant
            && $width === $this->width
            && $features === $this->features
            && $variations === $this->variations
            && $lineHeight === $this->lineHeight
            && $letterSpacing === $this->letterSpacing
            && $align === $this->align
            && $maxLines === $this->maxLines
            && $ellipsize === $this->ellipsize
            && $argb === $this->argb
            && $direction === $this->direction
        ) {
            return $this;
        }

        return new self($family, $size, $weight, $slant, $width, $lineHeight, $letterSpacing, $align, $maxLines, $ellipsize, $argb, $direction, $features, $variations);
    }
}
