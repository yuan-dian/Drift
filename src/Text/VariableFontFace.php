<?php
declare(strict_types=1);

namespace Drift\Text;

/**
 * 可变字体面（fvar 轴）：同一字体文件里的连续样式轴。
 *
 * ★ 坐标属于**面身份**：不同坐标是不同 face，`fontKey()` 必须带上它们，
 *   否则度量缓存、字形掩码、后端 `hb_font` / `SkTypeface` 会串台。
 * ★ 能力单独成接口：静态面（位图 / 兜底 / 普通 TTF）不必实现空方法。
 *
 * @api extension
 */
interface VariableFontFace extends FontFace
{
    /**
     * 轴表：`tag => ['min' => float, 'default' => float, 'max' => float]`。
     *
     * @return array<string, array{min: float, default: float, max: float}>
     */
    public function axes(): array;

    /**
     * 派生到指定轴坐标的面：越界夹紧、未知轴忽略、默认值不入键。
     *
     * @param array<string, float> $variations
     */
    public function withVariations(array $variations): self;
}
