<?php
declare(strict_types=1);

namespace Drift\Text;

/**
 * 回退链的确定性实现（§8.1 第二层）。
 *
 * ★ 链是**能力顺序**（拉丁 → CJK），不是候选名单：`faceFor()` 沿链找第一个
 *   `hasGlyph()` 为真的 face，都不含才退到兜底 —— "某个字不显示"因此在结构上
 *   有一个确定答案（§8.2 坑 5）。
 * ★ 家族解析分两档（§8.2 坑 1）：**逻辑家族**（`sans`/`serif`/`mono`）找不到时
 *   退默认链（落地名是平台配置的事）；**显式家族名**（`FontFamily::named()`）
 *   找不到就返回空 —— 名字是钉死的，没有替代品。
 * ★ 排序键 = CSS Fonts 4 §5.2 匹配顺序（字宽 → 倾斜 → 字重，同序按注册序）。
 *   可变面按请求样式自动派生轴坐标（`wght` / `wdth` / `slnt` / `ital`），
 *   坐标属于面身份。
 *
 * @api
 */
final class DeterministicFontCollection implements FontCollection
{
    /**
     * 已解析的链：`[家族名][逻辑?1:0][字重][倾斜][字宽][显式轴键]`。
     *
     * ★ **嵌套数组而不是拼串键**：`resolve()` 每次排版要被问两遍（塑形一遍、
     *   行高与基线一遍），按值直接查表零分配。四层都按**值**做键，不做摘要。
     *
     * @var array<string, array<int, array<int, array<int, array<int, array<string, list<FontFace>>>>>>>
     */
    private array $resolved = [];

    /**
     * @param array<string, list<FontFace>> $chains 家族名 → 回退链
     * @param list<FontFace> $fallback 全局回退面（彩色 / emoji 字体等），追加在每条链末尾
     */
    public function __construct(
        private readonly array $chains,
        private readonly FontFace $notdef,
        private readonly string $defaultFamily = 'sans',
        private readonly array $fallback = [],
    ) {
    }

    public function resolve(
        FontFamily $family,
        FontWeight $weight,
        FontSlant $slant,
        FontWidth $width = FontWidth::Normal,
        array $variations = [],
    ): array {
        $name = $family->name;
        $logical = $family->isLogical() ? 1 : 0;
        $weightValue = $weight->value;
        $slantValue = $slant->value;
        $widthValue = $width->value;
        $variationKey = self::variationKey($variations);

        $cached = $this->resolved[$name][$logical][$weightValue][$slantValue][$widthValue][$variationKey] ?? null;
        if ($cached !== null) {
            return $cached;
        }

        $chain = $this->chains[$name] ?? null;
        if ($chain === null) {
            if (!$family->isLogical()) {
                return $this->resolved[$name][$logical][$weightValue][$slantValue][$widthValue][$variationKey] = [];
            }
            $chain = $this->chains[$this->defaultFamily] ?? [];
        }

        $ranked = [];
        foreach ($chain as $index => $face) {
            [$derived, $widthRank, $slantRank, $weightRank] = self::rankFace($face, $weight, $slant, $width, $variations);
            $ranked[] = [$widthRank, $slantRank, $weightRank, $index, $derived];
        }
        \usort($ranked, static function (array $a, array $b): int {
            return [$a[0], $a[1], $a[2], $a[3]] <=> [$b[0], $b[1], $b[2], $b[3]];
        });

        $faces = [];
        foreach ($ranked as $entry) {
            $faces[] = $entry[4];
        }
        foreach ($this->fallback as $face) {
            if (!\in_array($face, $faces, true)) {
                $faces[] = $face;
            }
        }

        return $this->resolved[$name][$logical][$weightValue][$slantValue][$widthValue][$variationKey] = $faces;
    }

    public function faceFor(
        int $codepoint,
        FontFamily $family,
        FontWeight $weight,
        FontSlant $slant,
        FontWidth $width = FontWidth::Normal,
        array $variations = [],
    ): FontFace {
        foreach ($this->resolve($family, $weight, $slant, $width, $variations) as $face) {
            if ($face->hasGlyph($codepoint)) {
                return $face;
            }
        }

        return $this->notdef;
    }

    public function notdef(): FontFace
    {
        return $this->notdef;
    }

    /**
     * CSS Fonts Level 4 §5.2 匹配顺序：字宽 → 倾斜 → 字重；可变面先把请求轴值
     * 夹进 fvar 范围再按同一口径比较（坐标属于面身份，派生实例进返回链）。
     *
     * @param array<string, float> $variations
     * @return array{0: FontFace, 1: float, 2: int, 3: float} [派生面, 字宽序, 倾斜序, 字重序]
     */
    private static function rankFace(
        FontFace $face,
        FontWeight $weight,
        FontSlant $slant,
        FontWidth $width,
        array $variations,
    ): array {
        $axes = $face instanceof VariableFontFace ? $face->axes() : [];
        if ($axes === []) {
            return [
                $face,
                self::stretchRank($face->width()->percent(), $width->percent()),
                self::slantRank($face->slant(), $slant),
                self::weightRank((float) $face->weight()->value, (float) $weight->value),
            ];
        }

        $coords = [];

        // 倾斜：ital / slnt 轴能表达就自动派生（Normal 回轴默认值，斜体取负向极值）；否则按静态倾斜比
        if ($slant === FontSlant::Normal) {
            if (isset($axes['ital'])) {
                $coords['ital'] = $axes['ital']['default'];
            }
            if (isset($axes['slnt'])) {
                $coords['slnt'] = $axes['slnt']['default'];
            }
            $slantRank = self::slantRank($face->slant(), $slant);
        } elseif (isset($axes['ital']) || isset($axes['slnt'])) {
            if (isset($axes['ital'])) {
                $coords['ital'] = 1.0;
            }
            if (isset($axes['slnt'])) {
                $axis = $axes['slnt'];
                $coords['slnt'] = $axis['min'] < $axis['default'] ? $axis['min'] : $axis['max'];
            }
            $slantRank = 0;
        } else {
            $slantRank = self::slantRank($face->slant(), $slant);
        }

        $percent = $width->percent();
        if (isset($axes['wdth'])) {
            $axis = $axes['wdth'];
            $clamped = \max($axis['min'], \min($axis['max'], $percent));
            $coords['wdth'] = $clamped;
            $widthRank = self::stretchRank($clamped, $percent);
        } else {
            $widthRank = self::stretchRank($face->width()->percent(), $percent);
        }

        if (isset($axes['wght'])) {
            $axis = $axes['wght'];
            $clamped = \max($axis['min'], \min($axis['max'], (float) $weight->value));
            $coords['wght'] = $clamped;
            $weightRank = self::weightRank($clamped, (float) $weight->value);
        } else {
            $weightRank = self::weightRank((float) $face->weight()->value, (float) $weight->value);
        }

        foreach ($variations as $tag => $value) {
            $coords[$tag] = (float) $value;
        }

        return [$face->withVariations($coords), $widthRank, $slantRank, $weightRank];
    }

    /** CSS Fonts 4 §5.2：目标 ≤100% 先往窄找，>100% 先往宽找 */
    private static function stretchRank(float $candidate, float $desired): float
    {
        if ($desired <= 100.0) {
            return $candidate <= $desired ? $desired - $candidate : 1000.0 + ($candidate - $desired);
        }

        return $candidate >= $desired ? $candidate - $desired : 1000.0 + ($desired - $candidate);
    }

    /** CSS Fonts 4 §5.2：Normal 只被 Normal 命中；斜体与倾斜互为次选 */
    private static function slantRank(FontSlant $candidate, FontSlant $desired): int
    {
        if ($candidate === $desired) {
            return 0;
        }
        if ($candidate === FontSlant::Normal || $desired === FontSlant::Normal) {
            return 2;
        }

        return 1;
    }

    /** CSS Fonts 4 §5.2 字重匹配：400/500 互为次选；≤400 先往轻找，>500 先往重找 */
    private static function weightRank(float $candidate, float $desired): float
    {
        if ($desired === 400.0) {
            if ($candidate === 400.0) {
                return 0.0;
            }
            if ($candidate === 500.0) {
                return 1.0;
            }

            return $candidate < 400.0
                ? 2.0 + (400.0 - $candidate) / 100.0
                : 100.0 + ($candidate - 500.0) / 100.0;
        }
        if ($desired === 500.0) {
            if ($candidate === 500.0) {
                return 0.0;
            }
            if ($candidate === 400.0) {
                return 1.0;
            }

            return $candidate < 400.0
                ? 2.0 + (400.0 - $candidate) / 100.0
                : 100.0 + ($candidate - 500.0) / 100.0;
        }
        if ($desired < 400.0) {
            return $candidate <= $desired
                ? ($desired - $candidate) / 100.0
                : 100.0 + ($candidate - $desired) / 100.0;
        }

        return $candidate >= $desired
            ? ($candidate - $desired) / 100.0
            : 100.0 + ($desired - $candidate) / 100.0;
    }

    /** @param array<string, float> $variations */
    private static function variationKey(array $variations): string
    {
        if ($variations === []) {
            return '';
        }
        \ksort($variations);
        $parts = [];
        foreach ($variations as $tag => $value) {
            $parts[] = $tag . '=' . (string) (float) $value;
        }

        return \implode(',', $parts);
    }
}
