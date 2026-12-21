<?php
declare(strict_types=1);

namespace Drift\Text;

use Drift\Errors;

/**
 * 真字体（TTF/OTF/TTC）的**度量面**：cmap 覆盖判定 + hmtx 步进 + typo 行度量 +
 * fvar 轴坐标。
 *
 * ```php
 * $face = TtfFace::fromFile('fonts/NotoSansSC-Regular.ttf', $glyphSources, 'sans');
 * ```
 *
 * ## 只做度量，不做光栅
 *
 * `rasterizeGlyph()` 委托给构造时给的字形源（`soft` 后端用 `BitmapFontFace`）：
 * 位图源按码位索引，本类用反查 cmap 把字形号换回代表码位再委托；没有码位映射的
 * GSUB 专用字形 ⇒ `null`。Skia 后端不走这条路 —— 它按 `fontKey + glyphId` 直接画。
 *
 * ## 行度量用 `sTypo`，不用 `hhea`
 *
 * Noto Sans SC 的 `hhea` 是 1.448em（给 CJK 顶部留白），`OS/2` 的 `sTypo` 是 1.0em。
 * 规范也把 `sTypo*` 定为"排版用"（`fsSelection` bit 7）。
 *
 * ## 惰性加载与身份
 *
 * 构造只读文件头与 head/hhea/OS2/name/fvar（小表）；cmap 与 hmtx 在首次查字形时
 * 才读 —— 枚举几百个系统字体时不能把每个文件都读进内存。
 * `fontKey()` 编码 `(faceIndex, 轴坐标, 路径)`，TTC 的每个 face 与可变字体的每个
 * 坐标实例都是独立身份，后端据此重建同一个 `hb_font` / `SkTypeface`。
 *
 * @api
 */
final class TtfFace implements VariableFontFace, ColorGlyphFace
{
    /** @var array<string, array{int, int}> 表 tag → [文件内偏移, 长度] */
    private array $tables = [];

    private int $upem = 1000;

    private FontMetrics $metrics;

    private int $numHMetrics = 0;

    private FontWeight $weight = FontWeight::Regular;

    private FontSlant $slant = FontSlant::Normal;

    private FontWidth $width = FontWidth::Normal;

    /** @var array<string, array{min: float, default: float, max: float}> */
    private array $axes = [];

    /** @var array<string, float> 生效的轴坐标（只留非默认值） */
    private array $variations = [];

    /** @var array<string, self> 本面派生出的坐标实例（按轴键缓存） */
    private array $derived = [];

    private ?self $base = null;

    private string $family;

    private ?string $resolvedFamily = null;

    private ?string $colorFormat = null;

    private int $indexToLocFormat = 0;

    private ?int $numGlyphs = null;

    private bool $colorReady = false;

    /** @var array<int, array{int, int}> COLR 基字形 → [首层下标, 层数] */
    private array $colorBase = [];

    /** @var list<array{int, int}> COLR 层记录 [图层字形号, 调色板下标] */
    private array $colorLayers = [];

    /** @var list<int> CPAL 调色板 0（argb） */
    private array $palette = [];

    /** @var array<int, array|false> 基字形 → 图层（false = 非彩色） */
    private array $colorGlyphCache = [];

    private ?string $glyfData = null;

    private ?string $locaData = null;

    /** @var array<int, list<list<array{float, float}>>|false> 字形号 → 原始轮廓（字体单位，y 向上） */
    private array $outlineCache = [];

    // ── cmap 惰性状态 ──────────────────────────────────────────────────
    private bool $cmapReady = false;

    private ?string $cmapData = null;

    private int $cmapFormat = 0;

    private int $cmapOffset = 0;

    /** @var list<int> format 12：每组的首码位 / 末码位 / 首字 gid */
    private array $g12Start = [];

    /** @var list<int> */
    private array $g12End = [];

    /** @var list<int> */
    private array $g12Glyph = [];

    /** @var list<int> format 4：每段的末码位 / 首码位 / delta / idRangeOffset */
    private array $s4End = [];

    /** @var list<int> */
    private array $s4Start = [];

    /** @var list<int> */
    private array $s4Delta = [];

    /** @var list<int> */
    private array $s4Range = [];

    /** format 4 的 glyphIdArray 起点（相对 cmap 表；`idRangeOffset` 非零时按它间接取） */
    private int $s4RangeBase = 0;

    private ?string $hmtxData = null;

    private const int GID_CACHE_MAX = 8192;

    /** @var array<int, int> 码位 → gid（只记命中） */
    private array $gidCache = [];

    /** @var array<int, float> gid → 步进（em 的倍数） */
    private array $advanceCache = [];

    /** @var array<int, int> gid → 代表码位（`-1` = 无映射） */
    private array $codepointCache = [];

    /** @var array<string, self|false> 解析结果按「文件 + 家族 + faceIndex + 字形源」记忆 */
    private static array $parsed = [];

    /**
     * @param list<FontFace> $glyphs 字形源（按序问，第一个 `hasGlyph()` 为真的画）
     */
    private function __construct(
        private readonly string $path,
        private readonly array $glyphs,
        private readonly int $faceIndex,
        string $family,
    ) {
        $this->family = $family;
    }

    /**
     * 从文件读一张度量面。
     *
     * @param list<FontFace> $glyphs 字形源（`soft` 后端传位图面；`skia` 后端传空列表）
     * @param string|null $family 逻辑家族名（`sans` / `serif` / `mono`）；`null` = 读 `name` 表，
     *   读不到退回 `sans`。逻辑名优先是 A50 的约定：字体文件里的 "Noto Sans SC" 不是逻辑家族
     * @param int $faceIndex TTC 集合下标（非集合字体只能为 0）
     * @return self|null 读不到 / 不是可用字体 ⇒ `null`（已记 Diagnostic）
     *
     * @api
     */
    public static function fromFile(string $path, array $glyphs = [], ?string $family = null, int $faceIndex = 0): ?self
    {
        if (!\is_file($path)) {
            Errors::report('TtfFace：字体文件不存在 —— ' . $path, Errors::DIAGNOSTIC);

            return null;
        }

        $mtime = \filemtime($path);
        $parts = [$path, (string) ($mtime === false ? 0 : $mtime), (string) \filesize($path), $family ?? "\0", (string) $faceIndex];
        foreach ($glyphs as $glyphFace) {
            $parts[] = $glyphFace->familyName();
        }
        $key = \implode('|', $parts);

        $cached = self::$parsed[$key] ?? null;
        if ($cached !== null) {
            return $cached === false ? null : $cached;
        }

        $handle = @\fopen($path, 'rb');
        if ($handle === false) {
            Errors::report('TtfFace：字体文件读不出来 —— ' . $path, Errors::DIAGNOSTIC);
            self::$parsed[$key] = false;

            return null;
        }

        $face = new self($path, $glyphs, $faceIndex, $family ?? 'sans');
        $ok = $face->parseMeta($handle);
        @\fclose($handle);
        if (!$ok) {
            self::$parsed[$key] = false;

            return null;
        }
        if ($family === null) {
            $face->family = $face->resolvedFamily ?? 'sans';
        }

        return self::$parsed[$key] = $face;
    }

    /**
     * 字体文件包含的 face 数（TTC 读集合头，其余 1）；不是可识别字体 ⇒ 0。
     *
     * @api
     */
    public static function faceCount(string $path): int
    {
        $handle = @\fopen($path, 'rb');
        if ($handle === false) {
            return 0;
        }
        $head = @\fread($handle, 12);
        @\fclose($handle);
        if (!\is_string($head) || \strlen($head) < 12) {
            return 0;
        }
        if (\substr($head, 0, 4) === 'ttcf') {
            $count = self::u32($head, 8);

            return ($count > 0 && $count <= 256) ? $count : 0;
        }
        $magic = \substr($head, 0, 4);

        return ($magic === "\x00\x01\x00\x00" || $magic === 'OTTO' || $magic === 'true') ? 1 : 0;
    }

    /** 字体文件路径（诊断 / golden 绑定用） */
    public function path(): string
    {
        return $this->path;
    }

    /** 后端资源键：`ttf:<faceIndex>:<轴坐标>:<路径>`（Skia / HarfBuzz 桥据此重建同一 face） */
    public function fontKey(): string
    {
        return 'ttf:' . $this->faceIndex . ':' . self::axesKey($this->variations) . ':' . $this->path;
    }

    public function familyName(): string
    {
        return $this->family;
    }

    public function weight(): FontWeight
    {
        if (isset($this->variations['wght'])) {
            $value = (int) \round($this->variations['wght'] / 100.0) * 100;

            return FontWeight::from(\max(100, \min(900, $value)));
        }

        return $this->weight;
    }

    public function slant(): FontSlant
    {
        if (isset($this->variations['ital']) && $this->variations['ital'] >= 0.5) {
            return FontSlant::Italic;
        }
        if (isset($this->variations['slnt']) && \abs($this->variations['slnt']) > 1e-3) {
            return FontSlant::Oblique;
        }

        return $this->slant;
    }

    public function width(): FontWidth
    {
        if (isset($this->variations['wdth'])) {
            $percent = $this->variations['wdth'];
            $best = FontWidth::Normal;
            $bestDistance = \abs($percent - $best->percent());
            foreach (FontWidth::cases() as $case) {
                $distance = \abs($percent - $case->percent());
                if ($distance < $bestDistance) {
                    $best = $case;
                    $bestDistance = $distance;
                }
            }

            return $best;
        }

        return $this->width;
    }

    /** @return array<string, array{min: float, default: float, max: float}> */
    public function axes(): array
    {
        return $this->axes;
    }

    /** @return array<string, float> */
    public function variations(): array
    {
        return $this->variations;
    }

    public function withVariations(array $variations): self
    {
        $normalized = [];
        foreach ($this->axes as $tag => $axis) {
            if (!\array_key_exists($tag, $variations)) {
                continue;
            }
            $value = (float) $variations[$tag];
            $value = \max($axis['min'], \min($axis['max'], $value));
            if (\abs($value - $axis['default']) < 1e-6) {
                continue;
            }
            $normalized[$tag] = $value;
        }
        \ksort($normalized);
        if ($normalized === $this->variations) {
            return $this;
        }
        if ($normalized === []) {
            return $this->base ?? $this;
        }
        $key = self::axesKey($normalized);
        $cached = $this->derived[$key] ?? null;
        if ($cached !== null) {
            return $cached;
        }
        $face = clone $this;
        $face->variations = $normalized;
        $face->derived = [];
        $face->base = $this->base ?? $this;

        return $this->derived[$key] = $face;
    }

    public function colorFormat(): ?string
    {
        return $this->colorFormat;
    }

    public function colorGlyphLayers(int $glyphId): ?array
    {
        if ($this->colorFormat !== 'colr') {
            return null;
        }
        $cached = $this->colorGlyphCache[$glyphId] ?? null;
        if ($cached !== null) {
            return $cached === false ? null : $cached;
        }
        $this->ensureColor();
        $range = $this->colorBase[$glyphId] ?? null;
        $layers = [];
        if ($range !== null) {
            [$first, $count] = $range;
            for ($i = 0; $i < $count; $i++) {
                $record = $this->colorLayers[$first + $i] ?? null;
                if ($record === null) {
                    break;
                }
                $raw = $this->outlineForGlyph($record[0]);
                if ($raw === null || $raw === []) {
                    continue;
                }
                $contours = [];
                foreach ($raw as $contour) {
                    $points = [];
                    foreach ($contour as [$x, $y]) {
                        $points[] = [$x / (float) $this->upem, $y / (float) $this->upem];
                    }
                    $contours[] = $points;
                }
                $paletteIndex = $record[1];
                $layers[] = [
                    'argb' => $paletteIndex === 0xFFFF ? -1 : ($this->palette[$paletteIndex] ?? 0),
                    'contours' => $contours,
                ];
            }
        }
        $this->colorGlyphCache[$glyphId] = $layers === [] ? false : $layers;

        return $layers === [] ? null : $layers;
    }

    public function metrics(): FontMetrics
    {
        return $this->metrics;
    }

    public function unitsPerEm(): int
    {
        return $this->upem;
    }

    public function hasGlyph(int $codepoint): bool
    {
        return $this->glyphId($codepoint) !== 0;
    }

    public function glyphAdvance(int $codepoint): float
    {
        $gid = $this->glyphId($codepoint);

        if ($gid === 0) {
            // 回退链本应先问 hasGlyph；走到这里说明选 face 的逻辑错了 —— 不静默
            Errors::report(
                \sprintf('%s（%s）未覆盖 U+%04X，步进按 0 计', $this->family, $this->path, $codepoint),
                Errors::DIAGNOSTIC,
            );

            return 0.0;
        }

        $cached = $this->advanceCache[$gid] ?? 0.0;
        if ($cached > 0.0) {
            return $cached;
        }

        $advance = $this->advanceUnits($gid) / (float) $this->upem;
        if ($advance > 0.0) {
            $this->advanceCache[$gid] = $advance;
        }

        return $advance;
    }

    public function rasterizeGlyph(int $glyphId, float $pixelSize): ?GlyphBitmap
    {
        $codepoint = $this->codepointForGlyph($glyphId);
        if ($codepoint === 0) {
            return null;
        }
        foreach ($this->glyphs as $face) {
            if ($face->hasGlyph($codepoint)) {
                return $face->rasterizeGlyph($face->glyphId($codepoint), $pixelSize);
            }
        }

        // 字形源没有这个字（`skia` 后端本来就不该走到这里）⇒ 不画，不画方框
        return null;
    }

    /** 字形号 → 代表码位（反查 cmap，结果记忆化）；纯 GSUB 字形无映射 ⇒ 0 */
    private function codepointForGlyph(int $glyphId): int
    {
        if ($glyphId <= 0) {
            return 0;
        }
        $cached = $this->codepointCache[$glyphId] ?? 0;
        if ($cached !== 0) {
            return $cached > 0 ? $cached : 0;
        }
        if (!$this->ensureCmap()) {
            return 0;
        }

        $codepoint = $this->cmapFormat === 12
            ? $this->codepointFormat12($glyphId)
            : $this->codepointFormat4($glyphId);
        if (\count($this->codepointCache) >= self::GID_CACHE_MAX) {
            $this->codepointCache = [];
        }
        $this->codepointCache[$glyphId] = $codepoint > 0 ? $codepoint : -1;

        return $codepoint;
    }

    /** format 12 反查：扫组区间（组数 ~1k，结果按字形号缓存） */
    private function codepointFormat12(int $glyphId): int
    {
        foreach ($this->g12Glyph as $i => $first) {
            $span = $this->g12End[$i] - $this->g12Start[$i];
            if ($glyphId >= $first && $glyphId <= $first + $span) {
                return $this->g12Start[$i] + ($glyphId - $first);
            }
        }

        return 0;
    }

    /** format 4 反查：无间接跳转的段 O(1)，有跳转的段按段内码位扫 */
    private function codepointFormat4(int $glyphId): int
    {
        $segments = \count($this->s4Start);
        for ($i = 0; $i < $segments; $i++) {
            $start = $this->s4Start[$i];
            $end = $this->s4End[$i];
            if ($start > $end) {
                continue;
            }
            $delta = $this->s4Delta[$i];
            if ($this->s4Range[$i] === 0) {
                $codepoint = ($glyphId - $delta) & 0xFFFF;
                if ($codepoint >= $start && $codepoint <= $end) {
                    return $codepoint;
                }
                continue;
            }
            for ($codepoint = $start; $codepoint <= $end; $codepoint++) {
                if ($this->glyphIdFormat4($codepoint) === $glyphId) {
                    return $codepoint;
                }
            }
        }

        return 0;
    }

    // ─────────────────────────────── 元数据 ───────────────────────────────

    /** @param resource $handle */
    private function parseMeta($handle): bool
    {
        $header = self::readAt($handle, 0, 12);
        if ($header === null) {
            Errors::report('TtfFace：读不出文件头 —— ' . $this->path, Errors::DIAGNOSTIC);

            return false;
        }
        $magic = \substr($header, 0, 4);
        $dirOffset = 0;
        if ($magic === 'ttcf') {
            $count = self::u32($header, 8);
            if ($this->faceIndex < 0 || $this->faceIndex >= $count) {
                Errors::report(
                    \sprintf('TtfFace：faceIndex %d 超出集合范围（共 %d）—— %s', $this->faceIndex, $count, $this->path),
                    Errors::DIAGNOSTIC,
                );

                return false;
            }
            $offsetBytes = self::readAt($handle, 12 + $this->faceIndex * 4, 4);
            if ($offsetBytes === null) {
                Errors::report('TtfFace：读不出集合目录 —— ' . $this->path, Errors::DIAGNOSTIC);

                return false;
            }
            $dirOffset = self::u32($offsetBytes, 0);
        } elseif ($this->faceIndex !== 0) {
            Errors::report('TtfFace：非集合字体不支持 faceIndex=' . $this->faceIndex . ' —— ' . $this->path, Errors::DIAGNOSTIC);

            return false;
        } elseif ($magic !== "\x00\x01\x00\x00" && $magic !== 'OTTO' && $magic !== 'true') {
            Errors::report('TtfFace：不是可识别的 TTF/OTF（magic=' . \bin2hex($magic) . '）—— ' . $this->path, Errors::DIAGNOSTIC);

            return false;
        }

        $dir = self::readAt($handle, $dirOffset, 12);
        if ($dir === null) {
            Errors::report('TtfFace：读不出表目录 —— ' . $this->path, Errors::DIAGNOSTIC);

            return false;
        }
        $numTables = self::u16($dir, 4);
        $records = $numTables > 0 ? self::readAt($handle, $dirOffset + 12, $numTables * 16) : null;
        if ($records === null) {
            Errors::report('TtfFace：表目录不完整 —— ' . $this->path, Errors::DIAGNOSTIC);

            return false;
        }
        for ($i = 0; $i < $numTables; $i++) {
            $rec = $i * 16;
            $tag = \substr($records, $rec, 4);
            $this->tables[$tag] = [self::u32($records, $rec + 8), self::u32($records, $rec + 12)];
        }
        foreach (['head', 'hhea', 'hmtx', 'cmap'] as $required) {
            if (!isset($this->tables[$required])) {
                Errors::report('TtfFace：缺表 ' . $required . ' —— ' . $this->path, Errors::DIAGNOSTIC);

                return false;
            }
        }

        $head = $this->readTable($handle, 'head');
        if ($head === null || \strlen($head) < 54) {
            Errors::report('TtfFace：head 表不完整 —— ' . $this->path, Errors::DIAGNOSTIC);

            return false;
        }
        $this->upem = self::u16($head, 18);
        if ($this->upem <= 0) {
            Errors::report('TtfFace：unitsPerEm 非法（' . $this->upem . '）—— ' . $this->path, Errors::DIAGNOSTIC);

            return false;
        }
        if ((self::u16($head, 44) & 0x0002) !== 0) {
            $this->slant = FontSlant::Italic;
        }
        $this->indexToLocFormat = self::i16($head, 50);

        $hhea = $this->readTable($handle, 'hhea');
        if ($hhea === null || \strlen($hhea) < 36) {
            Errors::report('TtfFace：hhea 表不完整 —— ' . $this->path, Errors::DIAGNOSTIC);

            return false;
        }
        $this->numHMetrics = self::u16($hhea, 34);
        if ($this->numHMetrics <= 0) {
            Errors::report('TtfFace：numberOfHMetrics 非法 —— ' . $this->path, Errors::DIAGNOSTIC);

            return false;
        }
        $ascent = self::i16($hhea, 4);
        $descent = -self::i16($hhea, 6);
        $lineGap = self::i16($hhea, 8);

        // 行度量优先 OS/2 的 sTypo*（规范定为排版用；hhea 给 CJK 顶部留白会凭空 +45% 行高）
        $os2 = $this->readTable($handle, 'OS/2');
        if ($os2 !== null && \strlen($os2) >= 74) {
            $weightClass = self::u16($os2, 4);
            if ($weightClass >= 100 && $weightClass <= 900) {
                $this->weight = FontWeight::from($weightClass - ($weightClass % 100));
            }
            $widthClass = self::u16($os2, 6);
            if ($widthClass >= 1 && $widthClass <= 9) {
                $this->width = FontWidth::from($widthClass);
            }
            $typoAscent = self::i16($os2, 68);
            $typoDescent = -self::i16($os2, 70);
            if ($typoAscent > 0 && $typoDescent > 0) {
                $ascent = $typoAscent;
                $descent = $typoDescent;
                $lineGap = self::i16($os2, 72);
            }
        }

        $this->metrics = FontMetrics::fromUnits($ascent, $descent, $lineGap, $this->upem);

        $name = $this->readTable($handle, 'name');
        if ($name !== null) {
            $this->resolvedFamily = self::familyFromNameTable($name);
        }
        $fvar = $this->readTable($handle, 'fvar');
        if ($fvar !== null) {
            $this->axes = self::axesFromFvar($fvar);
        }
        $maxp = $this->readTable($handle, 'maxp');
        if ($maxp !== null && \strlen($maxp) >= 6) {
            $this->numGlyphs = self::u16($maxp, 4);
        }
        if (isset($this->tables['COLR'], $this->tables['CPAL'])) {
            $this->colorFormat = 'colr';
        } elseif (isset($this->tables['CBDT'], $this->tables['CBLC'])) {
            $this->colorFormat = 'cbdt';
        } elseif (isset($this->tables['sbix'])) {
            $this->colorFormat = 'sbix';
        }

        return true;
    }

    /**
     * `name` 表 → 家族名：nameID 16（typographic family）优先于 1；Windows 英文优先。
     */
    private static function familyFromNameTable(string $table): ?string
    {
        $len = \strlen($table);
        if ($len < 6) {
            return null;
        }
        $count = self::u16($table, 2);
        $stringOffset = self::u16($table, 4);
        $best = null;
        $bestScore = -1;
        for ($i = 0; $i < $count; $i++) {
            $rec = 6 + $i * 12;
            if ($rec + 12 > $len) {
                break;
            }
            $nameId = self::u16($table, $rec + 6);
            if ($nameId !== 1 && $nameId !== 16) {
                continue;
            }
            $platform = self::u16($table, $rec);
            $language = self::u16($table, $rec + 4);
            $length = self::u16($table, $rec + 8);
            $offset = $stringOffset + self::u16($table, $rec + 10);
            if ($length === 0 || $offset + $length > $len) {
                continue;
            }
            $raw = \substr($table, $offset, $length);
            $name = ($platform === 3 || $platform === 0) ? self::utf16be($raw) : $raw;
            $name = \trim($name, " \t\r\n\0");
            if ($name === '') {
                continue;
            }
            $score = ($nameId === 16 ? 100 : 0)
                + ($platform === 3 ? 20 : ($platform === 0 ? 10 : 0))
                + ($language === 0x0409 ? 5 : 0);
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $name;
            }
        }

        return $best;
    }

    /** @return array<string, array{min: float, default: float, max: float}> */
    private static function axesFromFvar(string $table): array
    {
        $len = \strlen($table);
        if ($len < 16) {
            return [];
        }
        $axesOffset = self::u16($table, 4);
        $axisCount = self::u16($table, 8);
        $axisSize = self::u16($table, 10);
        if ($axisSize < 20 || $axesOffset + $axisCount * $axisSize > $len) {
            return [];
        }
        $axes = [];
        for ($i = 0; $i < $axisCount; $i++) {
            $rec = $axesOffset + $i * $axisSize;
            $tag = \substr($table, $rec, 4);
            $axes[$tag] = [
                'min' => self::fixed($table, $rec + 4),
                'default' => self::fixed($table, $rec + 8),
                'max' => self::fixed($table, $rec + 12),
            ];
        }

        return $axes;
    }

    private static function utf16be(string $raw): string
    {
        $len = \strlen($raw);
        $chars = [];
        for ($i = 0; $i + 1 < $len; $i += 2) {
            $unit = (\ord($raw[$i]) << 8) | \ord($raw[$i + 1]);
            if ($unit >= 0xD800 && $unit <= 0xDBFF && $i + 3 < $len) {
                $low = (\ord($raw[$i + 2]) << 8) | \ord($raw[$i + 3]);
                if ($low >= 0xDC00 && $low <= 0xDFFF) {
                    $unit = 0x10000 + (($unit - 0xD800) << 10) + ($low - 0xDC00);
                    $i += 2;
                }
            }
            $chars[] = Utf8::encode($unit);
        }

        return \implode('', $chars);
    }

    private static function axesKey(array $variations): string
    {
        if ($variations === []) {
            return '';
        }
        \ksort($variations);
        $parts = [];
        foreach ($variations as $tag => $value) {
            $text = \rtrim(\rtrim(\sprintf('%.4F', (float) $value), '0'), '.');
            if ($text === '-0') {
                $text = '0';
            }
            $parts[] = $tag . '=' . $text;
        }

        return \implode(',', $parts);
    }

    /** @param resource $handle */
    private function readTable($handle, string $tag): ?string
    {
        $entry = $this->tables[$tag] ?? null;
        if ($entry === null) {
            return null;
        }

        return self::readAt($handle, $entry[0], $entry[1]);
    }

    /** @param resource $handle */
    private static function readAt($handle, int $offset, int $length): ?string
    {
        if ($length <= 0) {
            return '';
        }
        if (\fseek($handle, $offset) !== 0) {
            return null;
        }
        $data = @\fread($handle, $length);

        return (\is_string($data) && \strlen($data) === $length) ? $data : null;
    }

    // ─────────────────────────────── cmap ───────────────────────────────

    private function ensureCmap(): bool
    {
        if ($this->cmapReady) {
            return $this->cmapFormat !== 0;
        }
        $this->cmapReady = true;
        $handle = @\fopen($this->path, 'rb');
        if ($handle === false) {
            return false;
        }
        $cmap = $this->readTable($handle, 'cmap');
        @\fclose($handle);
        if ($cmap === null || \strlen($cmap) < 4) {
            Errors::report('TtfFace：读不出 cmap —— ' . $this->path, Errors::DIAGNOSTIC);

            return false;
        }
        $this->cmapData = $cmap;

        return $this->selectCmap() && $this->decodeCmap();
    }

    /** 优先 (3,10) format 12（全 Unicode），退 (3,1) format 4（BMP）；都不在 ⇒ 失败 */
    private function selectCmap(): bool
    {
        $cmap = $this->cmapData ?? '';
        $count = self::u16($cmap, 2);
        $format12 = null;
        $format4 = null;
        for ($i = 0; $i < $count; $i++) {
            $rec = 4 + $i * 8;
            if ($rec + 8 > \strlen($cmap)) {
                break;
            }
            if (self::u16($cmap, $rec) !== 3) {
                continue;
            }
            $encoding = self::u16($cmap, $rec + 2);
            $offset = self::u32($cmap, $rec + 4);
            $format = self::u16($cmap, $offset);
            if ($encoding === 10 && $format === 12 && $format12 === null) {
                $format12 = $offset;
            }
            if ($encoding === 1 && $format === 4 && $format4 === null) {
                $format4 = $offset;
            }
        }
        if ($format12 !== null) {
            $this->cmapFormat = 12;
            $this->cmapOffset = $format12;

            return true;
        }
        if ($format4 !== null) {
            $this->cmapFormat = 4;
            $this->cmapOffset = $format4;

            return true;
        }
        Errors::report('TtfFace：没有可用的 cmap 子表（要 (3,10)f12 或 (3,1)f4）—— ' . $this->path, Errors::DIAGNOSTIC);

        return false;
    }

    private function decodeCmap(): bool
    {
        $cmap = $this->cmapData ?? '';
        $offset = $this->cmapOffset;
        if ($this->cmapFormat === 12) {
            $groups = self::u32($cmap, $offset + 12);
            for ($i = 0; $i < $groups; $i++) {
                $at = $offset + 16 + $i * 12;
                $this->g12Start[] = self::u32($cmap, $at);
                $this->g12End[] = self::u32($cmap, $at + 4);
                $this->g12Glyph[] = self::u32($cmap, $at + 8);
            }

            return true;
        }

        $segX2 = self::u16($cmap, $offset + 6);
        $segments = \intdiv($segX2, 2);
        $endBase = $offset + 14;
        $startBase = $endBase + $segX2 + 2;
        $deltaBase = $startBase + $segX2;
        $this->s4RangeBase = $deltaBase + $segX2;
        for ($i = 0; $i < $segments; $i++) {
            $this->s4End[] = self::u16($cmap, $endBase + $i * 2);
            $this->s4Start[] = self::u16($cmap, $startBase + $i * 2);
            $this->s4Delta[] = self::u16($cmap, $deltaBase + $i * 2);
            $this->s4Range[] = self::u16($cmap, $this->s4RangeBase + $i * 2);
        }

        return true;
    }

    /** 码位 → 面内字形号；`0` = 缺字 */
    public function glyphId(int $codepoint): int
    {
        if ($codepoint < 0 || $codepoint > 0x10FFFF) {
            return 0;
        }
        $cached = $this->gidCache[$codepoint] ?? 0;
        if ($cached !== 0) {
            return $cached;
        }
        if (!$this->ensureCmap()) {
            return 0;
        }
        $gid = $this->cmapFormat === 12
            ? $this->glyphIdFormat12($codepoint)
            : $this->glyphIdFormat4($codepoint);
        if ($gid > 0) {
            if (\count($this->gidCache) >= self::GID_CACHE_MAX) {
                $this->gidCache = [];
            }
            $this->gidCache[$codepoint] = $gid;
        }

        return $gid;
    }

    /** format 12：nGroups 个升序不重叠区间，二分找最后一个 start ≤ cp */
    private function glyphIdFormat12(int $codepoint): int
    {
        $lo = 0;
        $hi = \count($this->g12Start) - 1;
        $found = -1;
        while ($lo <= $hi) {
            $mid = ($lo + $hi) >> 1;
            if ($this->g12Start[$mid] <= $codepoint) {
                $found = $mid;
                $lo = $mid + 1;
            } else {
                $hi = $mid - 1;
            }
        }
        if ($found < 0 || $codepoint > $this->g12End[$found]) {
            return 0;
        }

        return $this->g12Glyph[$found] + ($codepoint - $this->g12Start[$found]);
    }

    /** format 4：BMP 分段表（二分找段 + idDelta / idRangeOffset 间接跳转） */
    private function glyphIdFormat4(int $codepoint): int
    {
        if ($codepoint > 0xFFFF) {
            return 0;
        }
        $cmap = $this->cmapData ?? '';
        $segments = \count($this->s4End);
        $lo = 0;
        $hi = $segments - 1;
        while ($lo <= $hi) {
            $mid = ($lo + $hi) >> 1;
            if ($codepoint > $this->s4End[$mid]) {
                $lo = $mid + 1;
            } else {
                $hi = $mid - 1;
            }
        }
        if ($lo >= $segments || $codepoint < $this->s4Start[$lo]) {
            return 0;
        }
        $delta = $this->s4Delta[$lo];
        $rangeOffset = $this->s4Range[$lo];
        if ($rangeOffset === 0) {
            return ($codepoint + $delta) & 0xFFFF;
        }
        $address = $this->s4RangeBase + $lo * 2 + $rangeOffset
            + ($codepoint - $this->s4Start[$lo]) * 2;
        if ($address + 1 >= \strlen($cmap)) {
            return 0;
        }
        $gid = self::u16($cmap, $address);

        return $gid === 0 ? 0 : (($gid + $delta) & 0xFFFF);
    }

    // ─────────────────────────────── COLR / glyf ───────────────────────────────

    /** 读 COLR v0 基字形/层记录与 CPAL 调色板 0（只读一次） */
    private function ensureColor(): void
    {
        if ($this->colorReady) {
            return;
        }
        $this->colorReady = true;
        $handle = @\fopen($this->path, 'rb');
        if ($handle === false) {
            return;
        }
        $colr = $this->readTable($handle, 'COLR');
        $cpal = $this->readTable($handle, 'CPAL');
        @\fclose($handle);
        if ($colr === null || $cpal === null || \strlen($colr) < 14 || \strlen($cpal) < 14) {
            return;
        }
        $numBase = self::u16($colr, 2);
        $baseOffset = self::u32($colr, 4);
        $layerOffset = self::u32($colr, 8);
        $numLayers = self::u16($colr, 12);
        $colrLen = \strlen($colr);
        for ($i = 0; $i < $numBase; $i++) {
            $at = $baseOffset + $i * 6;
            if ($at + 6 > $colrLen) {
                break;
            }
            $gid = self::u16($colr, $at);
            if (!isset($this->colorBase[$gid])) {
                $this->colorBase[$gid] = [self::u16($colr, $at + 2), self::u16($colr, $at + 4)];
            }
        }
        for ($i = 0; $i < $numLayers; $i++) {
            $at = $layerOffset + $i * 4;
            if ($at + 4 > $colrLen) {
                break;
            }
            $this->colorLayers[] = [self::u16($colr, $at), self::u16($colr, $at + 2)];
        }

        // CPAL v0：palette 0 起始下标在 12；颜色记录 BGRA
        $entries = self::u16($cpal, 2);
        $numRecords = self::u16($cpal, 6);
        $recordsOffset = self::u32($cpal, 8);
        $start = self::u16($cpal, 12);
        $cpalLen = \strlen($cpal);
        for ($i = 0; $i < $entries; $i++) {
            if ($start + $i >= $numRecords) {
                break;
            }
            $at = $recordsOffset + ($start + $i) * 4;
            if ($at + 4 > $cpalLen) {
                break;
            }
            $b = \ord($cpal[$at]);
            $g = \ord($cpal[$at + 1]);
            $r = \ord($cpal[$at + 2]);
            $a = \ord($cpal[$at + 3]);
            $this->palette[] = ($a << 24) | ($r << 16) | ($g << 8) | $b;
        }
    }

    private function ensureGlyf(): bool
    {
        if ($this->glyfData !== null) {
            return true;
        }
        if ($this->numGlyphs === null) {
            return false;
        }
        $handle = @\fopen($this->path, 'rb');
        if ($handle === false) {
            return false;
        }
        $loca = $this->readTable($handle, 'loca');
        $glyf = $this->readTable($handle, 'glyf');
        @\fclose($handle);
        if ($loca === null || $glyf === null) {
            return false;
        }
        $this->locaData = $loca;
        $this->glyfData = $glyf;

        return true;
    }

    private function locaOffset(int $index): ?int
    {
        if ($index < 0 || $this->numGlyphs === null || $index > $this->numGlyphs || $this->locaData === null) {
            return null;
        }
        if ($this->indexToLocFormat === 0) {
            $at = $index * 2;
            if ($at + 2 > \strlen($this->locaData)) {
                return null;
            }

            return self::u16($this->locaData, $at) * 2;
        }
        $at = $index * 4;
        if ($at + 4 > \strlen($this->locaData)) {
            return null;
        }

        return self::u32($this->locaData, $at);
    }

    /**
     * 字形轮廓（字体单位，y 向上，已扁平化为折线）。
     *
     * @return list<list<array{float, float}>>|null
     */
    private function outlineForGlyph(int $glyphId, int $depth = 0): ?array
    {
        if ($depth > 8 || $glyphId < 0) {
            return null;
        }
        $cached = $this->outlineCache[$glyphId] ?? null;
        if ($cached !== null) {
            return $cached === false ? null : $cached;
        }
        if (!$this->ensureGlyf()) {
            return null;
        }
        $start = $this->locaOffset($glyphId);
        $end = $this->locaOffset($glyphId + 1);
        if ($start === null || $end === null || $end <= $start || $end > \strlen((string) $this->glyfData)) {
            $this->outlineCache[$glyphId] = false;

            return null;
        }
        $glyph = \substr((string) $this->glyfData, $start, $end - $start);
        if (\strlen($glyph) < 10) {
            $this->outlineCache[$glyphId] = false;

            return null;
        }
        $numberOfContours = self::i16($glyph, 0);
        $contours = $numberOfContours >= 0
            ? $this->simpleGlyphContours($glyph, $numberOfContours)
            : $this->compositeGlyphContours($glyph, $depth);
        $this->outlineCache[$glyphId] = $contours === [] ? false : $contours;

        return $contours === [] ? null : $contours;
    }

    /** @return list<list<array{float, float}>> */
    private function simpleGlyphContours(string $glyph, int $numberOfContours): array
    {
        $len = \strlen($glyph);
        if ($numberOfContours === 0 || $len < 10) {
            return [];
        }
        $pos = 10;
        $endPts = [];
        for ($i = 0; $i < $numberOfContours; $i++) {
            if ($pos + 2 > $len) {
                return [];
            }
            $endPts[] = self::u16($glyph, $pos);
            $pos += 2;
        }
        $numPoints = $endPts[$numberOfContours - 1] + 1;
        if ($numPoints <= 0 || $pos + 2 > $len) {
            return [];
        }
        $pos += 2 + self::u16($glyph, $pos);
        if ($pos > $len) {
            return [];
        }
        $flags = [];
        while (\count($flags) < $numPoints) {
            if ($pos >= $len) {
                return [];
            }
            $flag = \ord($glyph[$pos++]);
            $flags[] = $flag;
            if (($flag & 0x08) !== 0) {
                if ($pos >= $len) {
                    return [];
                }
                $repeat = \ord($glyph[$pos++]);
                for ($r = 0; $r < $repeat && \count($flags) < $numPoints; $r++) {
                    $flags[] = $flag;
                }
            }
        }
        $xs = [];
        $x = 0;
        foreach ($flags as $flag) {
            if (($flag & 0x02) !== 0) {
                if ($pos >= $len) {
                    return [];
                }
                $dx = \ord($glyph[$pos++]);
                if (($flag & 0x10) === 0) {
                    $dx = -$dx;
                }
            } elseif (($flag & 0x10) !== 0) {
                $dx = 0;
            } else {
                if ($pos + 2 > $len) {
                    return [];
                }
                $dx = self::i16($glyph, $pos);
                $pos += 2;
            }
            $x += $dx;
            $xs[] = $x;
        }
        $ys = [];
        $y = 0;
        foreach ($flags as $flag) {
            if (($flag & 0x04) !== 0) {
                if ($pos >= $len) {
                    return [];
                }
                $dy = \ord($glyph[$pos++]);
                if (($flag & 0x20) === 0) {
                    $dy = -$dy;
                }
            } elseif (($flag & 0x20) !== 0) {
                $dy = 0;
            } else {
                if ($pos + 2 > $len) {
                    return [];
                }
                $dy = self::i16($glyph, $pos);
                $pos += 2;
            }
            $y += $dy;
            $ys[] = $y;
        }
        $contours = [];
        $first = 0;
        foreach ($endPts as $last) {
            if ($last < $first || $last >= $numPoints) {
                break;
            }
            $points = [];
            for ($i = $first; $i <= $last; $i++) {
                $points[] = [(float) $xs[$i], (float) $ys[$i], ($flags[$i] & 0x01) !== 0];
            }
            $flat = self::flattenTrueTypeContour($points);
            if (\count($flat) >= 3) {
                $contours[] = $flat;
            }
            $first = $last + 1;
        }

        return $contours;
    }

    /** @return list<list<array{float, float}>> */
    private function compositeGlyphContours(string $glyph, int $depth): array
    {
        $len = \strlen($glyph);
        $pos = 10;
        $out = [];
        $guard = 0;
        while ($pos + 4 <= $len && $guard++ < 64) {
            $flags = self::u16($glyph, $pos);
            $glyphIndex = self::u16($glyph, $pos + 2);
            $pos += 4;
            $dx = 0;
            $dy = 0;
            if (($flags & 0x0001) !== 0) {
                if ($pos + 4 > $len) {
                    break;
                }
                if (($flags & 0x0002) !== 0) {
                    $dx = self::i16($glyph, $pos);
                    $dy = self::i16($glyph, $pos + 2);
                }
                $pos += 4;
            } else {
                if ($pos + 2 > $len) {
                    break;
                }
                if (($flags & 0x0002) !== 0) {
                    $dx = self::i8($glyph, $pos);
                    $dy = self::i8($glyph, $pos + 1);
                }
                $pos += 2;
            }
            $a = 1.0;
            $b = 0.0;
            $c = 0.0;
            $d = 1.0;
            if (($flags & 0x0008) !== 0) {
                if ($pos + 2 > $len) {
                    break;
                }
                $a = $d = self::f2dot14($glyph, $pos);
                $pos += 2;
            } elseif (($flags & 0x0040) !== 0) {
                if ($pos + 4 > $len) {
                    break;
                }
                $a = self::f2dot14($glyph, $pos);
                $d = self::f2dot14($glyph, $pos + 2);
                $pos += 4;
            } elseif (($flags & 0x0080) !== 0) {
                if ($pos + 8 > $len) {
                    break;
                }
                $a = self::f2dot14($glyph, $pos);
                $b = self::f2dot14($glyph, $pos + 2);
                $c = self::f2dot14($glyph, $pos + 4);
                $d = self::f2dot14($glyph, $pos + 6);
                $pos += 8;
            }
            $component = $this->outlineForGlyph($glyphIndex, $depth + 1);
            if ($component !== null) {
                foreach ($component as $contour) {
                    $moved = [];
                    foreach ($contour as [$px, $py]) {
                        $moved[] = [$a * $px + $c * $py + $dx, $b * $px + $d * $py + $dy];
                    }
                    $out[] = $moved;
                }
            }
            if (($flags & 0x0020) === 0) {
                break;
            }
        }

        return $out;
    }

    /**
     * TrueType 二次曲线轮廓 → 折线（首尾点按 on-curve 标记推导隐含中点）。
     *
     * @param list<array{float, float, bool}> $points
     * @return list<array{float, float}>
     */
    private static function flattenTrueTypeContour(array $points): array
    {
        $n = \count($points);
        if ($n < 2) {
            return [];
        }
        $startIdx = -1;
        for ($i = 0; $i < $n; $i++) {
            if ($points[$i][2]) {
                $startIdx = $i;
                break;
            }
        }
        if ($startIdx < 0) {
            $seq = [[($points[$n - 1][0] + $points[0][0]) / 2.0, ($points[$n - 1][1] + $points[0][1]) / 2.0, true]];
            for ($i = 0; $i < $n; $i++) {
                $seq[] = $points[$i];
            }
        } else {
            $seq = [];
            for ($i = 0; $i < $n; $i++) {
                $seq[] = $points[($startIdx + $i) % $n];
            }
        }
        $m = \count($seq);
        $flat = [[$seq[0][0], $seq[0][1]]];
        $i = 1;
        while ($i < $m) {
            $p = $seq[$i];
            if ($p[2]) {
                $flat[] = [$p[0], $p[1]];
                $i++;
                continue;
            }
            $next = $i + 1 < $m ? $seq[$i + 1] : $seq[0];
            if ($next[2]) {
                self::flattenQuad($flat, $p[0], $p[1], $next[0], $next[1]);
                $i += 2;
            } else {
                self::flattenQuad($flat, $p[0], $p[1], ($p[0] + $next[0]) / 2.0, ($p[1] + $next[1]) / 2.0);
                $i++;
            }
        }

        return $flat;
    }

    /** @param list<array{float, float}> $flat */
    private static function flattenQuad(array &$flat, float $cx, float $cy, float $px, float $py): void
    {
        $x0 = $flat[\count($flat) - 1][0];
        $y0 = $flat[\count($flat) - 1][1];
        $segments = 8;
        for ($t = 1; $t <= $segments; $t++) {
            $k = (float) $t / (float) $segments;
            $u = 1.0 - $k;
            $flat[] = [
                $u * $u * $x0 + 2.0 * $u * $k * $cx + $k * $k * $px,
                $u * $u * $y0 + 2.0 * $u * $k * $cy + $k * $k * $py,
            ];
        }
    }

    /** hmtx：前 numberOfHMetrics 项各 4 字节（advance + lsb），之后沿用最后一项 */
    private function advanceUnits(int $glyphId): int
    {
        if ($this->hmtxData === null) {
            $handle = @\fopen($this->path, 'rb');
            if ($handle === false) {
                return 0;
            }
            $this->hmtxData = $this->readTable($handle, 'hmtx') ?? '';
            @\fclose($handle);
        }
        $index = $glyphId < $this->numHMetrics ? $glyphId : $this->numHMetrics - 1;
        $offset = $index * 4;
        if ($offset + 1 >= \strlen($this->hmtxData)) {
            return 0;
        }

        return self::u16($this->hmtxData, $offset);
    }

    private static function u16(string $data, int $offset): int
    {
        return (\ord($data[$offset]) << 8) | \ord($data[$offset + 1]);
    }

    private static function i16(string $data, int $offset): int
    {
        $value = self::u16($data, $offset);

        return $value >= 0x8000 ? $value - 0x10000 : $value;
    }

    private static function i8(string $data, int $offset): int
    {
        $value = \ord($data[$offset]);

        return $value >= 0x80 ? $value - 0x100 : $value;
    }

    /** F2Dot14（2.14 定点数，复合字形变换矩阵用） */
    private static function f2dot14(string $data, int $offset): float
    {
        return self::i16($data, $offset) / 16384.0;
    }

    private static function u32(string $data, int $offset): int
    {
        return (\ord($data[$offset]) << 24)
            | (\ord($data[$offset + 1]) << 16)
            | (\ord($data[$offset + 2]) << 8)
            | \ord($data[$offset + 3]);
    }

    private static function fixed(string $data, int $offset): float
    {
        $value = self::u32($data, $offset);
        if ($value >= 0x80000000) {
            $value -= 0x100000000;
        }

        return $value / 65536.0;
    }
}
