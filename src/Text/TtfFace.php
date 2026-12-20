<?php
declare(strict_types=1);

namespace Drift\Text;

use Drift\Errors;

/**
 * 真字体（TTF/OTF）的**度量面**：cmap 覆盖判定 + hmtx 步进 + typo 行度量。
 *
 * ```php
 * $face = TtfFace::fromFile('fonts/NotoSansSC-Regular.ttf', $bitmapFace);
 * ```
 *
 * ## 为什么需要它（§8.2 坑 6 的原话是「**一套**测量实现，两个后端」）
 *
 * 内置位图字模只覆盖**生成器扫到的那批字**（源码字面量口径）。表外字符退
 * `NotdefFontFace`，宽度按"宽/窄"猜 1.0 / 0.5 em —— 而真机（Skia 后端）的字形
 * 来自真 TTF、**全字集**。于是同一个字：画得出，宽度是猜的 ⇒ 长句错位、换行点
 * 算错、居中块偏。本类把"宽度"接回真字体，**漏字不再是宽度错**。
 *
 * ## 只做度量，不做光栅
 *
 * `rasterizeGlyph()` **委托**给构造时给的字形源（`soft` 后端用 `BitmapFontFace`）：
 * 位图源按码位索引，本类用反查 cmap 把 TTF 字形号换回代表码位再委托；没有码位
 * 映射的 GSUB 专用字形 ⇒ `null`（不画错字）。Skia 后端不走这条路 —— 它按
 * `fontKey + glyphId` 直接画，不经过 `FontFace::rasterizeGlyph()`。
 *
 * ## 两张表的取舍：行度量用 `sTypo`，不用 `hhea`
 *
 * Noto Sans SC 的 `hhea` 是 `ascent 1160 / descent 288`（**1.448 em**，给 CJK
 * 字形顶部留白），`OS/2` 的 `sTypo` 是 `880 / -120`（**1.0 em**）。
 * 用 hhea ⇒ 所有行高凭空 +45%，且与既有位图面（0.875 / 0.125）差一档；
 * 用 sTypo ⇒ 与位图面几乎重合，布局不突变。规范也把 `sTypo*` 定为"排版用"
 * （`fsSelection` bit 7 `USE_TYPO_METRICS` 就是为它存在的）。
 *
 * ## 诚实边界
 *
 * - **本类只做度量**（cmap 覆盖 + hmtx 步进 + typo 行度量）：kerning / ligature /
 *   mark 定位由 `TextShapingPort`（AOT 下的 HarfBuzz 桥）在整形阶段做；无桥时
 *   `DeterministicShaper` 退回这里的逐码点度量（拉丁成对字母略宽；中文无 kern）
 * - **不做 bidi / 断行禁则**（要 ICU）⇒ 现有 greedy 断行不变
 * - **不做字体回退**（`cmap` 没有就是没有：emoji / 扩展 B 仍缺）⇒ 回退链是下一步
 * - 字体文件**整份读进内存**（Noto Sans SC 约 11 MB）：桌面应用可接受，换来
 *   随机访问零 syscall；不解析 `glyf`/`loca`（那是光栅的事）
 *
 * @api
 */
final class TtfFace implements FontFace
{
    /** @var array<string, int> 表 tag → 文件内偏移（只留用到的 5 张） */
    private array $tables = [];

    private int $upem = 1000;

    private FontMetrics $metrics;

    private int $cmapFormat = 0;

    private int $cmapOffset = 0;

    private int $numHMetrics = 0;

    // ── cmap 摊平后的查表列（`decodeCmap()` 填）─────────────────────────
    // ★ 旧实现每次比较都在 10MB 字符串上 `ord()`：实测 4.5µs/字符，而塑形每字符
    //   查两次（`hasGlyph` + `glyphAdvance`）⇒ 塑形 8.3µs/字符。摊平成数组后
    //   一次查表 0.66µs。这是 FreeType 的 charmap 预载、HarfBuzz 的 face accelerator
    //   做的同一件事：cmap 是**常驻字典**，不是每次现查的搜索树。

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

    /** format 4 的 glyphIdArray 起点（`idRangeOffset` 非零时按它间接取） */
    private int $s4RangeBase = 0;

    /**
     * 码位 → gid 的记忆（只记命中）。cmap 不可变 ⇒ 结果稳定。
     * 超限整体清空：纯性能缓存，清了只是回到 0.66µs，不会算错。
     *
     * @var array<int, int>
     */
    private array $gidCache = [];

    /**
     * gid → 步进（em 的倍数）。hmtx 只读、按 gid 索引 ⇒ 天然的上界是字形数。
     *
     * @var array<int, float>
     */
    private array $advanceCache = [];

    private const int GID_CACHE_MAX = 8192;

    /**
     * ★ **不是 `readonly`**：字重 / 倾斜来自 `OS/2` 与 `head`，只能在 `parse()`
     *   里读出来 —— 而 `readonly` 只允许在构造器里写一次。字重错标的代价是
     *   回退链选错 face（`distanceTo()` 排序），所以宁可让它们可变也要"从文件读"。
     */
    private FontWeight $weight = FontWeight::Regular;

    private FontSlant $slant = FontSlant::Normal;

    /** @var list<FontFace> */
    private readonly array $glyphs;

    /**
     * @param list<FontFace> $glyphs 字形源（按序问，第一个 `hasGlyph()` 为真的画）
     */
    private function __construct(
        private readonly string $path,
        private readonly string $family,
        array $glyphs,
        private readonly string $data,
    ) {
        $this->glyphs = $glyphs;
    }

    /**
     * 从文件读一张度量面。
     *
     * @param string $path 字体文件路径
     * @param list<FontFace> $glyphs 字形源（`soft` 后端传位图面；`skia` 后端传空列表）。
     *   ★ 收**列表**而不是单个 face：位图有两个面（拉丁 95 字 / CJK 864 字），
     *   upem 不同不能合并成一张，只能"按序问第一个有该字形的"。
     * @param string $family 逻辑家族名（`sans` / `serif` / `mono`）—— **不读 `name` 表**：
     *   Drift 的家族是逻辑名（§8.2 坑 1），字体文件里的 "Noto Sans SC" 不是它
     *
     * @return self|null 读不到 / 不是可用的 TTF ⇒ `null`（**已记 Diagnostic**，
     *   调用方据此降级到确定性位图面 —— 降级是有意的，但不是静默的）
     *
     * @api
     */
    /**
     * 解析结果按「文件 + 字形源」记忆（`false` = 上次就失败了，别重复报诊断）。
     *
     * ★ 必须缓存：整份 10MB 读进内存 + 解析约 3–4ms，而字体文件在进程生命周期内不变。
     *   每个 `AppScope` 重来一遍 = 每开一个窗口付一次，还多占 11MB。
     * ★ 键带 mtime / size：文件被重新生成时自然失效，不需要手工清。
     * ★ 键带字形源：`rasterizeGlyph()` 委托给它，两个调用方给不同字形源就不能共用实例。
     *
     * @var array<string, self|false>
     */
    private static array $parsed = [];

    public static function fromFile(string $path, array $glyphs = [], string $family = 'sans'): ?self
    {
        if (!is_file($path)) {
            Errors::report('TtfFace：字体文件不存在 —— ' . $path, Errors::DIAGNOSTIC);

            return null;
        }

        $mtime = filemtime($path);
        $parts = [$path, (string) ($mtime === false ? 0 : $mtime), (string) filesize($path), $family];
        foreach ($glyphs as $glyphFace) {
            $parts[] = $glyphFace->familyName();
        }
        $key = implode('|', $parts);

        $cached = self::$parsed[$key] ?? null;
        if ($cached !== null) {
            return $cached === false ? null : $cached;
        }

        $data = file_get_contents($path);
        if ($data === false || strlen($data) < 12) {
            Errors::report('TtfFace：字体文件读不出来 —— ' . $path, Errors::DIAGNOSTIC);

            return null;
        }

        // 头部魔数：0x00010000 = TrueType、'OTTO' = CFF、'ttcf' = 集合（不支持）
        $magic = substr($data, 0, 4);
        if ($magic === 'ttcf') {
            Errors::report('TtfFace：字体集合（ttcf）不支持，请给单个 face —— ' . $path, Errors::DIAGNOSTIC);

            return null;
        }
        if ($magic !== "\x00\x01\x00\x00" && $magic !== 'OTTO' && $magic !== 'true') {
            Errors::report('TtfFace：不是可识别的 TTF/OTF（magic=' . bin2hex($magic) . '）—— ' . $path, Errors::DIAGNOSTIC);

            return null;
        }

        $face = new self($path, $family, $glyphs, $data);

        return self::$parsed[$key] = $face->parse() ? $face : false;
    }

    /** 字体文件路径（诊断 / golden 绑定用） */
    public function path(): string
    {
        return $this->path;
    }

    /** 后端资源键：`ttf:<字体文件路径>`（Skia 桥按路径打开同一份文件） */
    public function fontKey(): string
    {
        return 'ttf:' . $this->path;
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
                sprintf('%s（%s）未覆盖 U+%04X，步进按 0 计', $this->family, $this->path, $codepoint),
                Errors::DIAGNOSTIC,
            );

            return 0.0;
        }

        // hmtx 只读且按 gid 索引 ⇒ 按 gid 记忆（不是按码位：多个码位可映到同一 gid）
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

    /**
     * 字形号 → 代表码位（反查 cmap，结果记忆化）。
     *
     * 位图字形源按码位索引；GSUB 替换出的纯字形没有码位映射 ⇒ `0`。
     *
     * @var array<int, int> `-1` = 无映射
     */
    private array $codepointCache = [];

    private function codepointForGlyph(int $glyphId): int
    {
        if ($glyphId <= 0) {
            return 0;
        }
        $cached = $this->codepointCache[$glyphId] ?? 0;
        if ($cached !== 0) {
            return $cached > 0 ? $cached : 0;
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

    // ─────────────────────────────── 解析 ───────────────────────────────

    private function parse(): bool
    {
        $data = $this->data;
        $numTables = $this->u16(4);

        for ($i = 0; $i < $numTables; $i++) {
            $rec = 12 + $i * 16;
            $tag = substr($data, $rec, 4);
            if ($tag === 'head' || $tag === 'hhea' || $tag === 'hmtx' || $tag === 'cmap' || $tag === 'OS/2') {
                $this->tables[$tag] = $this->u32($rec + 8);
            }
        }

        foreach (['head', 'hhea', 'hmtx', 'cmap'] as $required) {
            if (!isset($this->tables[$required])) {
                Errors::report('TtfFace：缺表 ' . $required . ' —— ' . $this->path, Errors::DIAGNOSTIC);

                return false;
            }
        }

        $head = $this->tables['head'];
        $this->upem = $this->u16($head + 18);
        if ($this->upem <= 0) {
            Errors::report('TtfFace：unitsPerEm 非法（' . $this->upem . '）—— ' . $this->path, Errors::DIAGNOSTIC);

            return false;
        }

        $hhea = $this->tables['hhea'];
        $this->numHMetrics = $this->u16($hhea + 34);
        if ($this->numHMetrics <= 0) {
            Errors::report('TtfFace：numberOfHMetrics 非法 —— ' . $this->path, Errors::DIAGNOSTIC);

            return false;
        }

        // 行度量：优先 OS/2 的 sTypo*（见类头"两张表的取舍"）
        $ascent = $this->i16($hhea + 4);
        $descent = -$this->i16($hhea + 6);
        $lineGap = $this->i16($hhea + 8);

        if (isset($this->tables['OS/2'])) {
            $os2 = $this->tables['OS/2'];
            $typoAscent = $this->i16($os2 + 68);
            $typoDescent = -$this->i16($os2 + 70);
            if ($typoAscent > 0 && $typoDescent > 0) {
                $ascent = $typoAscent;
                $descent = $typoDescent;
                $lineGap = $this->i16($os2 + 72);
            }

            $weightClass = $this->u16($os2 + 4);
            if ($weightClass >= 100 && $weightClass <= 900) {
                $mapped = FontWeight::from($weightClass - ($weightClass % 100));
                $this->weight = $mapped;
            }
        }

        $this->metrics = FontMetrics::fromUnits($ascent, $descent, $lineGap, $this->upem);

        // 倾斜：head.macStyle bit 1
        if (($this->u16($head + 44) & 0x0002) !== 0) {
            $this->slant = FontSlant::Italic;
        }

        if (!$this->selectCmap()) {
            return false;
        }

        return $this->decodeCmap();
    }

    /**
     * 选一张 cmap 子表：**优先 (3,10) format 12**（全 Unicode），退 (3,1) format 4
     * （BMP）。两者都不在 ⇒ 失败（不猜）。
     */
    private function selectCmap(): bool
    {
        $cmap = $this->tables['cmap'];
        $count = $this->u16($cmap + 2);

        $format12 = null;
        $format4 = null;

        for ($i = 0; $i < $count; $i++) {
            $rec = $cmap + 4 + $i * 8;
            $platform = $this->u16($rec);
            $encoding = $this->u16($rec + 2);
            $offset = $cmap + $this->u32($rec + 4);
            $format = $this->u16($offset);

            if ($platform !== 3) {
                continue;
            }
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

    /**
     * 把选中的 cmap 子表摊平成 PHP 数组。
     *
     * 只读一次文件字节，之后每次查表都只碰数组 —— 见字段区的注释。
     * 一次性成本：format 12 的 1065 组约 0.5ms。
     */
    private function decodeCmap(): bool
    {
        $offset = $this->cmapOffset;

        if ($this->cmapFormat === 12) {
            $groups = $this->u32($offset + 12);
            for ($i = 0; $i < $groups; $i++) {
                $at = $offset + 16 + $i * 12;
                $this->g12Start[] = $this->u32($at);
                $this->g12End[] = $this->u32($at + 4);
                $this->g12Glyph[] = $this->u32($at + 8);
            }

            return true;
        }

        $segX2 = $this->u16($offset + 6);
        $segments = intdiv($segX2, 2);
        $endBase = $offset + 14;
        $startBase = $endBase + $segX2 + 2; // 跳过 endCode 后的 reservedPad
        $deltaBase = $startBase + $segX2;
        $this->s4RangeBase = $deltaBase + $segX2;

        for ($i = 0; $i < $segments; $i++) {
            $this->s4End[] = $this->u16($endBase + $i * 2);
            $this->s4Start[] = $this->u16($startBase + $i * 2);
            $this->s4Delta[] = $this->u16($deltaBase + $i * 2);
            $this->s4Range[] = $this->u16($this->s4RangeBase + $i * 2);
        }

        return true;
    }

    // ─────────────────────────────── 查表 ───────────────────────────────

    /** 码位 → cmap 里的字形号；`0` = 缺字（`hasGlyph()` 与桥的字形身份同源） */
    public function glyphId(int $codepoint): int
    {
        if ($codepoint < 0 || $codepoint > 0x10FFFF) {
            return 0;
        }

        $cached = $this->gidCache[$codepoint] ?? 0;
        if ($cached !== 0) {
            return $cached;
        }

        $gid = $this->cmapFormat === 12
            ? $this->glyphIdFormat12($codepoint)
            : $this->glyphIdFormat4($codepoint);

        // 只记命中：miss 一次 0.66µs，为它多存一个哨兵不值得
        if ($gid > 0) {
            if (\count($this->gidCache) >= self::GID_CACHE_MAX) {
                $this->gidCache = [];
            }
            $this->gidCache[$codepoint] = $gid;
        }

        return $gid;
    }

    /**
     * format 12：nGroups 个 (startChar, endChar, startGlyph) 区间，升序且不重叠。
     *
     * 二分找**最后一个 start ≤ cp** 的组，再判上界 —— 比"同时比 start 与 end"
     * 少一半比较，且 `$found` 一旦落在组内就是答案。
     */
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

    /**
     * format 4：BMP 分段表。二分找"第一个 endCode >= cp"的段，再判 startCode 与
     * `idRangeOffset` 的间接跳转（spec 的经典结构，见 OpenType 5.2.2）。
     */
    private function glyphIdFormat4(int $codepoint): int
    {
        if ($codepoint > 0xFFFF) {
            return 0;
        }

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
        if ($address + 1 >= strlen($this->data)) {
            return 0;
        }

        $gid = $this->u16($address);

        return $gid === 0 ? 0 : (($gid + $delta) & 0xFFFF);
    }

    /** hmtx：前 numberOfHMetrics 项各 4 字节（advance + lsb），之后只有 lsb ⇒ 沿用最后一项 */
    private function advanceUnits(int $glyphId): int
    {
        $index = $glyphId < $this->numHMetrics ? $glyphId : $this->numHMetrics - 1;

        return $this->u16($this->tables['hmtx'] + $index * 4);
    }

    private function u16(int $offset): int
    {
        return (ord($this->data[$offset]) << 8) | ord($this->data[$offset + 1]);
    }

    private function i16(int $offset): int
    {
        $value = $this->u16($offset);

        return $value >= 0x8000 ? $value - 0x10000 : $value;
    }

    private function u32(int $offset): int
    {
        return (ord($this->data[$offset]) << 24)
            | (ord($this->data[$offset + 1]) << 16)
            | (ord($this->data[$offset + 2]) << 8)
            | ord($this->data[$offset + 3]);
    }
}
