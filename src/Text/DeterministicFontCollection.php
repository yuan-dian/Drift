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
 * ★ 排序键 =（倾斜匹配、字宽距离、字重距离、注册序）。可变面按请求样式自动派生
 *   轴坐标（`wght` / `wdth` / `slnt` / `ital`），坐标属于面身份。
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
            [$derived, $slantMatch, $widthDistance, $weightDistance] = self::rankFace($face, $weight, $slant, $width, $variations);
            $ranked[] = [$slantMatch, $widthDistance, $weightDistance, $index, $derived];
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
     * @param array<string, float> $variations
     * @return array{0: FontFace, 1: int, 2: int, 3: int} [派生面, 倾斜匹配, 字宽距离, 字重距离]
     */
    private static function rankFace(
        FontFace $face,
        FontWeight $weight,
        FontSlant $slant,
        FontWidth $width,
        array $variations,
    ): array {
        if (!$face instanceof VariableFontFace || $face->axes() === []) {
            return [
                $face,
                $face->slant() === $slant ? 0 : 1,
                $face->width()->distanceTo($width),
                $face->weight()->distanceTo($weight),
            ];
        }

        $axes = $face->axes();
        $coords = [];

        // 倾斜：ital / slnt 轴能表达就自动派生；否则按面的静态倾斜比
        $slantMatch = 0;
        if ($slant === FontSlant::Normal) {
            if (isset($axes['ital'])) {
                $coords['ital'] = 0.0;
            }
            if (isset($axes['slnt'])) {
                $coords['slnt'] = 0.0;
            }
        } elseif (isset($axes['ital']) || isset($axes['slnt'])) {
            if (isset($axes['ital'])) {
                $coords['ital'] = 1.0;
            }
            if (isset($axes['slnt'])) {
                $coords['slnt'] = -12.0;
            }
        } else {
            $slantMatch = $face->slant() === $slant ? 0 : 1;
        }

        if (isset($axes['wdth'])) {
            $percent = $width->percent();
            $axis = $axes['wdth'];
            $clamped = \max($axis['min'], \min($axis['max'], $percent));
            $coords['wdth'] = $clamped;
            $widthDistance = (int) \ceil(\abs($clamped - $percent) / 12.5);
        } else {
            $widthDistance = $face->width()->distanceTo($width);
        }

        if (isset($axes['wght'])) {
            $axis = $axes['wght'];
            $clamped = \max($axis['min'], \min($axis['max'], (float) $weight->value));
            $coords['wght'] = $clamped;
            $weightDistance = (int) \round(\abs($clamped - $weight->value));
        } else {
            $weightDistance = $face->weight()->distanceTo($weight);
        }

        foreach ($variations as $tag => $value) {
            $coords[$tag] = (float) $value;
        }

        return [$face->withVariations($coords), $slantMatch, $widthDistance, $weightDistance];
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
