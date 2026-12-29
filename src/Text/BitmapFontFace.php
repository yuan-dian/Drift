<?php
declare(strict_types=1);

namespace Drift\Text;

use Drift\Diagnostics;
use Drift\Errors;

/**
 * 点阵字模的 `FontFace` 实现（确定性参考实现的一部分）。
 *
 * ★ 位图即 em 盒：每个字形行数 == `unitsPerEm`，墨迹位置就是相对基线的位置 ⇒ `rasterizeGlyph()`
 *   不需要 bearing 推导，`bearingY = -ascent × pixelSize`。
 * ★ 步进 = 位图宽 / unitsPerEm（em 倍数）。advance 恰等于字身宽，不加间隙 —— 否则每字多占
 *   1/unitsPerEm，满屏字距偏松；宽度不一的字模自然得到不同步进，不需单独 advance 表。
 * ★ 降采样产出 0..255 的面积覆盖度（非二值），绘制侧按 alpha 混合 ⇒ 小字有抗锯齿边缘。
 *
 * @api
 */
final class BitmapFontFace implements FontFace
{
    /**
     * @param array<int, list<string>> $glyphs 码位 → 行位图（`#` 墨 / `.` 空）
     */
    public function __construct(
        private readonly string $family,
        private readonly FontWeight $weight,
        private readonly FontSlant $slant,
        private readonly FontMetrics $metrics,
        private readonly int $unitsPerEm,
        private readonly array $glyphs,
        private readonly FontWidth $width = FontWidth::Normal,
    ) {
        if ($unitsPerEm <= 0) {
            Errors::report('BitmapFontFace：unitsPerEm 必须为正，收到 ' . $unitsPerEm);
        }
    }

    /**
     * 记忆化缓存：`码位@像素尺寸` → GlyphBitmap。
     *
     * ★ 必须加：`rasterizeGlyph()` 是每帧 paint 热点（无缓存时一列表行 paint 19.4ms，
     *   大量花在反复光栅同样的字）。
     * ★ 键用精确浮点字符串：量化到 1/64px 会让不同 pixelSize 共用位图、破坏 golden 的
     *   "同输入同输出"；float→string 是最短往返表示，相等才同键。
     * ★ GlyphBitmap 是 `final readonly` ⇒ 跨帧共享无别名风险。
     * ★ 上限防爆：字号动画会造出几千个尺寸键 ⇒ 超限整体清零（纯性能缓存，清了只是变慢）。
     *
     * @var array<string, GlyphBitmap>
     */
    private array $rasterCache = [];

    private const int RASTER_CACHE_MAX = 8192;

    /**
     * @param array<int, list<string>> $glyphs
     */
    public static function fromGlyphs(
        string $family,
        FontWeight $weight,
        FontSlant $slant,
        int $unitsPerEm,
        int $ascent,
        int $descent,
        int $lineGap,
        array $glyphs,
        FontWidth $width = FontWidth::Normal,
    ): self {
        return new self(
            $family,
            $weight,
            $slant,
            FontMetrics::fromUnits($ascent, $descent, $lineGap, $unitsPerEm),
            $unitsPerEm,
            $glyphs,
            $width,
        );
    }

    public function familyName(): string
    {
        return $this->family;
    }

    public function weight(): FontWeight
    {
        return $this->weight;
    }

    public function slant(): FontSlant
    {
        return $this->slant;
    }

    public function width(): FontWidth
    {
        return $this->width;
    }

    public function metrics(): FontMetrics
    {
        return $this->metrics;
    }

    public function unitsPerEm(): int
    {
        return $this->unitsPerEm;
    }

    public function hasGlyph(int $codepoint): bool
    {
        return isset($this->glyphs[$codepoint]);
    }

    /** 内置位图面没有可交给后端的字体文件；键只标识「哪个位图面」 */
    public function fontKey(): string
    {
        return 'bitmap:' . $this->family . ':' . $this->weight->value . ':' . $this->slant->value . ':' . $this->unitsPerEm;
    }

    /** 位图面没有 gid 表：以码位作面内字形号（0 = 无此字形） */
    public function glyphId(int $codepoint): int
    {
        return isset($this->glyphs[$codepoint]) ? $codepoint : 0;
    }

    public function glyphAdvance(int $codepoint): float
    {
        $rows = $this->glyphs[$codepoint] ?? null;
        if ($rows === null) {
            // 回退链本应先问 hasGlyph；走到这里说明选 face 的逻辑错了 —— 不静默，同一缺字只报一次。
            Diagnostics::degradedKeyed(
                'text/glyph-missing',
                $this->family . '|' . $codepoint,
                sprintf('%s 未覆盖 U+%04X，步进按 0 计', $this->family, $codepoint),
            );
            return 0.0;
        }
        // 不加 `+1`：advance 就是字身宽。
        //   加 1 会让每个字多占 1/unitsPerEm，中文 +6.25%、拉丁 +36%。
        return strlen($rows[0]) / $this->unitsPerEm;
    }

    public function rasterizeGlyph(int $glyphId, float $pixelSize): ?GlyphBitmap
    {
        $rows = $this->glyphs[$glyphId] ?? null;
        if ($rows === null || $pixelSize <= 0.0) {
            return null;
        }

        // 记忆化：同帧/跨帧同一字形反复光栅化，缓存变成一次查表。
        $key = $glyphId . '@' . $pixelSize;
        $cached = $this->rasterCache[$key] ?? null;
        if ($cached !== null) {
            return $cached;
        }

        $bitmap = $this->rasterizeUncached($rows, $pixelSize);
        if (count($this->rasterCache) >= self::RASTER_CACHE_MAX) {
            $this->rasterCache = [];   // 纯性能缓存：超限整体清零，只回到慢、不错
        }
        $this->rasterCache[$key] = $bitmap;

        return $bitmap;
    }

    /** 真正的缩放 / 覆盖度计算。记忆化由调用方负责，本函数保持纯函数 */
    private function rasterizeUncached(array $rows, float $pixelSize): GlyphBitmap
    {
        $sourceHeight = count($rows);
        $sourceWidth = strlen($rows[0]);
        $scale = $pixelSize / $this->unitsPerEm;
        $width = max(1, (int) round($sourceWidth * $scale));
        $height = max(1, (int) round($sourceHeight * $scale));

        // 循环里不许 .= 累加（多字节下增长累加器会堆损坏、崩在无关代码）⇒ 先落数组再一次 implode。
        // 两个变量名（coverage 保持 array、bitmap 是 string）：同一变量换类型会让 AOT 类型钉死出问题。
        $coverage = [];

        if ($scale >= 1.0) {
            // 放大 / 1:1：最近邻（整数倍时逐像素复制，非整数倍时块状放大）
            for ($y = 0; $y < $height; $y++) {
                $row = $rows[min($sourceHeight - 1, (int) floor($y * $sourceHeight / $height))];
                for ($x = 0; $x < $width; $x++) {
                    $column = min($sourceWidth - 1, (int) floor($x * $sourceWidth / $width));
                    $coverage[] = $row[$column] === '#' ? "\xFF" : "\x00";
                }
            }
        } else {
            // 降采样：面积覆盖度平均 → 直接输出灰度（0..255，非二值）。最近邻会整行丢笔画
            // （16→12 丢 4 行 ⇒ 小字糊），覆盖度平均把 1px 细线折算成 0.75 ⇒ 过阈值保住笔画。
            // ★ 覆盖度直接量化输出、不二值化：GlyphBitmap 契约是连续覆盖度，blend() 按 alpha
            //   混合，二值化会把抗锯齿信息倒掉。skia 后端走真 TTF，不受影响。
            for ($y = 0; $y < $height; $y++) {
                $sy0 = $y * $sourceHeight / $height;
                $sy1 = ($y + 1) * $sourceHeight / $height;
                $syLast = (int) ceil($sy1);
                if ($syLast > $sourceHeight) {
                    $syLast = $sourceHeight;
                }
                for ($x = 0; $x < $width; $x++) {
                    $sx0 = $x * $sourceWidth / $width;
                    $sx1 = ($x + 1) * $sourceWidth / $width;
                    $sxLast = (int) ceil($sx1);
                    if ($sxLast > $sourceWidth) {
                        $sxLast = $sourceWidth;
                    }

                    $ink = 0.0;
                    for ($sy = (int) floor($sy0); $sy < $syLast; $sy++) {
                        $overY = min($sy1, $sy + 1.0) - max($sy0, (float) $sy);
                        if ($overY <= 0.0) {
                            continue;
                        }
                        $row = $rows[$sy];
                        for ($sx = (int) floor($sx0); $sx < $sxLast; $sx++) {
                            if ($row[$sx] !== '#') {
                                continue;
                            }
                            $overX = min($sx1, $sx + 1.0) - max($sx0, (float) $sx);
                            if ($overX > 0.0) {
                                $ink += $overX * $overY;
                            }
                        }
                    }

                    $area = ($sx1 - $sx0) * ($sy1 - $sy0);
                    $coverage[] = $area > 0.0 ? chr((int) round(min(1.0, $ink / $area) * 255)) : "\x00";
                }
            }
        }
        $bitmap = implode('', $coverage);

        return new GlyphBitmap(
            $width,
            $height,
            0,
            -(int) round($this->metrics->ascent * $pixelSize),
            $bitmap,
        );
    }
}
