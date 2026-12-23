<?php
declare(strict_types=1);

namespace Drift\Text\Unicode;

use Drift\Text\Unicode\Data\BidiData;
use Drift\Text\Unicode\Data\GraphemeBreakData;
use Drift\Text\Unicode\Data\LineBreakData;
use Drift\Text\Unicode\Data\ScriptData;

/**
 * Unicode 字符属性查询（UCD 16.0.0）。
 *
 * ★ 单一版本锚与查询入口：属性表是生成物（`Data\*`，`tools/ucd.py` 的 varint 编码），
 *   首次查询时解码成扁平三元组并缓存；ASCII 直查字节串，不解码。
 * ★ 新增属性（bidi / script / …）在这里加查询与缓存，调用方形状不变。
 *
 * @internal
 */
final class UnicodeData
{
    /** UCD 版本：属性表与 `tests/Data/UCD-<版本>/` 判据同版 */
    public const string VERSION = '16.0.0';

    /** @var list<int> */
    private static array $lineBreak = [];

    /** @var list<int> */
    private static array $lineBreakFlags = [];

    /** @var list<int> */
    private static array $grapheme = [];

    /** @var list<int> */
    private static array $graphemeIncb = [];

    /** @var list<int> */
    private static array $graphemePict = [];

    /** @var list<int> */
    private static array $bidi = [];

    /** @var list<int> */
    private static array $bidiBrackets = [];

    /** @var list<int> */
    private static array $bidiMirror = [];

    /** @var list<int> */
    private static array $script = [];

    /** 非 ASCII 码位属性记忆化上限（每属性独立计；常见字集远小于此，超限只停写不失效） */
    private const int MEMO_LIMIT = 4096;

    /** @var array<int, int> */
    private static array $memoLineBreak = [];

    /** @var array<int, int> */
    private static array $memoLineBreakFlags = [];

    /** @var array<int, int> */
    private static array $memoGrapheme = [];

    /** @var array<int, int> */
    private static array $memoGraphemeIncb = [];

    /** @var array<int, int> */
    private static array $memoGraphemePict = [];

    /** @var array<int, int> */
    private static array $memoBidi = [];

    /** @var array<int, int> */
    private static array $memoBidiBrackets = [];

    /** @var array<int, int> */
    private static array $memoBidiMirror = [];

    /** @var array<int, int> */
    private static array $memoScript = [];

    private function __construct()
    {
    }

    public static function lineBreakClass(int $codepoint): int
    {
        if ($codepoint < 0x80) {
            return \ord(LineBreakData::ASCII[$codepoint]);
        }
        $hit = self::$memoLineBreak[$codepoint] ?? null;
        if ($hit !== null) {
            return $hit;
        }
        if (self::$lineBreak === []) {
            self::$lineBreak = self::decode(LineBreakData::RANGES);
        }
        $value = self::lookup(self::$lineBreak, $codepoint, LineBreakData::AL);
        if (\count(self::$memoLineBreak) < self::MEMO_LIMIT) {
            self::$memoLineBreak[$codepoint] = $value;
        }

        return $value;
    }

    public static function lineBreakFlags(int $codepoint): int
    {
        if ($codepoint < 0x80) {
            return 0;
        }
        $hit = self::$memoLineBreakFlags[$codepoint] ?? null;
        if ($hit !== null) {
            return $hit;
        }
        if (self::$lineBreakFlags === []) {
            self::$lineBreakFlags = self::decode(LineBreakData::FLAGS);
        }
        $value = self::lookup(self::$lineBreakFlags, $codepoint, 0);
        if (\count(self::$memoLineBreakFlags) < self::MEMO_LIMIT) {
            self::$memoLineBreakFlags[$codepoint] = $value;
        }

        return $value;
    }

    public static function graphemeClass(int $codepoint): int
    {
        if ($codepoint >= 0xAC00 && $codepoint <= 0xD7A3) {
            return ($codepoint - 0xAC00) % 28 === 0
                ? GraphemeBreakData::LV
                : GraphemeBreakData::LVT;
        }
        if ($codepoint < 0x80) {
            return \ord(GraphemeBreakData::ASCII[$codepoint]);
        }
        $hit = self::$memoGrapheme[$codepoint] ?? null;
        if ($hit !== null) {
            return $hit;
        }
        if (self::$grapheme === []) {
            self::$grapheme = self::decode(GraphemeBreakData::RANGES);
        }
        $value = self::lookup(self::$grapheme, $codepoint, GraphemeBreakData::OTHER);
        if (\count(self::$memoGrapheme) < self::MEMO_LIMIT) {
            self::$memoGrapheme[$codepoint] = $value;
        }

        return $value;
    }

    public static function graphemeIncb(int $codepoint): int
    {
        if ($codepoint < 0x300) {
            return 0;
        }
        $hit = self::$memoGraphemeIncb[$codepoint] ?? null;
        if ($hit !== null) {
            return $hit;
        }
        if (self::$graphemeIncb === []) {
            self::$graphemeIncb = self::decode(GraphemeBreakData::INCB);
        }
        $value = self::lookup(self::$graphemeIncb, $codepoint, 0);
        if (\count(self::$memoGraphemeIncb) < self::MEMO_LIMIT) {
            self::$memoGraphemeIncb[$codepoint] = $value;
        }

        return $value;
    }

    public static function graphemePict(int $codepoint): bool
    {
        if ($codepoint < 0xA9) {
            return false;
        }
        $hit = self::$memoGraphemePict[$codepoint] ?? null;
        if ($hit !== null) {
            return $hit !== 0;
        }
        if (self::$graphemePict === []) {
            self::$graphemePict = self::decode(GraphemeBreakData::PICT);
        }
        $value = self::lookup(self::$graphemePict, $codepoint, 0) !== 0 ? 1 : 0;
        if (\count(self::$memoGraphemePict) < self::MEMO_LIMIT) {
            self::$memoGraphemePict[$codepoint] = $value;
        }

        return $value !== 0;
    }

    public static function bidiClass(int $codepoint): int
    {
        if ($codepoint < 0x80) {
            return \ord(BidiData::ASCII[$codepoint]);
        }
        $hit = self::$memoBidi[$codepoint] ?? null;
        if ($hit !== null) {
            return $hit;
        }
        if (self::$bidi === []) {
            self::$bidi = self::decode(BidiData::RANGES);
        }
        $value = self::lookup(self::$bidi, $codepoint, BidiData::L);
        if (\count(self::$memoBidi) < self::MEMO_LIMIT) {
            self::$memoBidi[$codepoint] = $value;
        }

        return $value;
    }

    /**
     * Bidi_Paired_Bracket：返回 `(paired << 1) | isOpen`，0 = 不是配对括号。
     *
     * ★ 打包成一个 int 而不是数组/对象：配对查询在 N0 的每个 ON 字符上走，
     *   零分配；调用方拆 `$paired = $v >> 1; $isOpen = ($v & 1) === 1;`。
     */
    public static function bidiBracket(int $codepoint): int
    {
        if ($codepoint < 0x28) {
            return 0;
        }
        $hit = self::$memoBidiBrackets[$codepoint] ?? null;
        if ($hit !== null) {
            return $hit;
        }
        if (self::$bidiBrackets === []) {
            self::$bidiBrackets = self::decode(BidiData::BRACKETS);
        }
        $value = self::lookup(self::$bidiBrackets, $codepoint, 0);
        if (\count(self::$memoBidiBrackets) < self::MEMO_LIMIT) {
            self::$memoBidiBrackets[$codepoint] = $value;
        }

        return $value;
    }

    /**
     * 是否是双向格式控制字符（X9 删除类 BN/RLE/LRE/RLO/LRO/PDF 与隔离符 LRI/RLI/FSI/PDI）。
     *
     * 文本系统据此生成零宽字形、不送整形；隔离符在 UAX #9 中保留（参与重排），
     * 但同样零宽不可见。
     */
    public static function isBidiControl(int $codepoint): bool
    {
        $c = self::bidiClass($codepoint);

        return $c === BidiData::BN || ($c >= BidiData::LRE && $c <= BidiData::PDI);
    }

    /** Bidi_Mirroring_Glyph：返回镜像码位，0 = 无镜像（L4 时保持原字符） */
    public static function bidiMirror(int $codepoint): int
    {
        if ($codepoint < 0x28) {
            return 0;
        }
        $hit = self::$memoBidiMirror[$codepoint] ?? null;
        if ($hit !== null) {
            return $hit;
        }
        if (self::$bidiMirror === []) {
            self::$bidiMirror = self::decode(BidiData::MIRROR);
        }
        $value = self::lookup(self::$bidiMirror, $codepoint, 0);
        if (\count(self::$memoBidiMirror) < self::MEMO_LIMIT) {
            self::$memoBidiMirror[$codepoint] = $value;
        }

        return $value;
    }

    /** UAX #24 Script：ISO 15924 四字母标签（如 `Latn` / `Hani` / `Zyyy`），未分配 `Zzzz` */
    public static function script(int $codepoint): string
    {
        if ($codepoint < 0 || $codepoint > 0x10FFFF) {
            return 'Zzzz';
        }
        if ($codepoint < 0x80) {
            $index = \ord(ScriptData::ASCII[$codepoint]);
        } else {
            $hit = self::$memoScript[$codepoint] ?? null;
            if ($hit !== null) {
                $index = $hit;
            } else {
                if (self::$script === []) {
                    self::$script = self::decode(ScriptData::RANGES);
                }
                $index = self::lookup(self::$script, $codepoint, 0);
                if (\count(self::$memoScript) < self::MEMO_LIMIT) {
                    self::$memoScript[$codepoint] = $index;
                }
            }
        }

        return \substr(ScriptData::CODES, $index * 4, 4);
    }

    /** @internal 供同链生成器表（规范化等）复用解码器 */
    public static function decodeTable(string $data): array
    {
        return self::decode($data);
    }

    /**
     * varint 差分三元组 → 扁平 `[start, end, value, ...]`（与 `tools/ucd.py` 同式）。
     *
     * @return list<int>
     */
    private static function decode(string $data): array
    {
        $out = [];
        $pos = 0;
        $len = \strlen($data);
        $prev = -1;
        while ($pos < $len) {
            $delta = 0;
            $shift = 0;
            do {
                $byte = \ord($data[$pos]);
                $pos++;
                $delta |= ($byte & 0x7F) << $shift;
                $shift += 7;
            } while (($byte & 0x80) !== 0);
            $size = 0;
            $shift = 0;
            do {
                $byte = \ord($data[$pos]);
                $pos++;
                $size |= ($byte & 0x7F) << $shift;
                $shift += 7;
            } while (($byte & 0x80) !== 0);
            $value = 0;
            $shift = 0;
            do {
                $byte = \ord($data[$pos]);
                $pos++;
                $value |= ($byte & 0x7F) << $shift;
                $shift += 7;
            } while (($byte & 0x80) !== 0);
            $start = $prev + 1 + $delta;
            $end = $start + $size;
            $out[] = $start;
            $out[] = $end;
            $out[] = $value;
            $prev = $end;
        }

        return $out;
    }

    /** @param list<int> $ranges */
    private static function lookup(array $ranges, int $codepoint, int $default): int
    {
        $lo = 0;
        $hi = \intdiv(\count($ranges), 3) - 1;
        while ($lo <= $hi) {
            $mid = \intdiv($lo + $hi, 2);
            $base = $mid * 3;
            if ($codepoint < $ranges[$base]) {
                $hi = $mid - 1;
            } elseif ($codepoint > $ranges[$base + 1]) {
                $lo = $mid + 1;
            } else {
                return $ranges[$base + 2];
            }
        }

        return $default;
    }
}
