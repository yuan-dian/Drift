<?php
declare(strict_types=1);

namespace Drift\Text;

use Drift\Text\Unicode\Data\GraphemeBreakData;
use Drift\Text\Unicode\UnicodeData;

/**
 * 字素簇边界（UAX #29 extended grapheme cluster）—— 编辑侧的边界口径。
 *
 * ★ 为什么与 {@see Utf8} 分开：`Utf8` 是**码位**工具（解码 / 宽度 / 断行禁则），
 *   它的类注释本身就在警告"两套下标混用是光标乱跳的根源"。字素是另一个粒度，
 *   塞进同一个类等于把那条警告变成现实。
 * ★ 对外仍是**字节偏移**（源文本是字节串），与 `Utf8::boundaryBefore()` 同约定：
 *   返回值恒是某个码位的首字节。
 * ★ 覆盖 GB3–GB13，**含 GB9c**（Indic 连写，Unicode 15.1 起）：GB9c 问的是
 *   `Indic_Conjunct_Break` 而不是 GCB —— 那是**另一张表**（`GraphemeBreakData::INCB_*`），
 *   两条规则各查各的，别合并判断。做它不是因为 Indic 能渲染，而是不做就得在判据里
 *   养一份 103 条的排除清单，而清单会漂（见 A226）。
 *
 * @api
 */
final class Grapheme
{
    /**
     * 不大于 `$offset` 的最近字素边界 —— 吸附（光标落点）与"前一个字符"的唯一口径。
     *
     * ★ 复杂度 O(簇长)：`Utf8::boundaryBefore()` 一步退到码位首字节，再逐个码位退到
     *   簇首。真实文本的簇 1–3 个码位；病态串（几千个 Extend）代价就是簇长本身，
     *   这是**正确性要求**，不是可以省掉的扫描。
     */
    public static function before(string $text, int $offset): int
    {
        $length = \strlen($text);
        if ($offset <= 0) {
            return 0;
        }
        if ($offset >= $length) {
            return $length;
        }

        $start = Utf8::boundaryBefore($text, $offset);
        while ($start > 0 && !self::isBoundary($text, $start)) {
            $start = Utf8::boundaryBefore($text, $start - 1);
        }

        return $start;
    }

    /**
     * 严格大于 `$offset` 的最近字素边界 —— "后一个字符" / Delete 落点。
     */
    public static function after(string $text, int $offset): int
    {
        $length = \strlen($text);
        if ($offset < 0) {
            $offset = 0;
        }
        if ($offset >= $length) {
            return $length;
        }

        $next = Utf8::boundaryAfter($text, $offset);
        while ($next < $length && !self::isBoundary($text, $next)) {
            $next = Utf8::boundaryAfter($text, $next);
        }

        return $next;
    }

    /**
     * `$offset` 处是否断开。
     *
     * @param int $offset 任意字节偏移。码位**中间**恒返回 `false`（那当然不是边界），
     *                    所以调用方不必先吸附；`before()` / `after()` 传的本来就是首字节
     */
    public static function isBoundary(string $text, int $offset): bool
    {
        $length = \strlen($text);
        if ($offset <= 0 || $offset >= $length) {
            return true;   // GB1 / GB2
        }

        // ★ 续字节 ⇒ 落在某个码位中间。少了这一句，`charAt()` 会把它解成 `U+FFFD`
        //   （GCB = Other）⇒ 一路落到 GB999 返回 **true**：一个错答，而且错得很像对的
        //   （调用方按"每个字节偏移都是一个插入符位置"扫，光标就会停在半个字里）。
        if ((\ord($text[$offset]) & 0xC0) === 0x80) {
            return false;
        }

        $next = Utf8::charAt($text, $offset);
        $prev = Utf8::charAt($text, Utf8::boundaryBefore($text, $offset - 1));
        if ($next === null || $prev === null) {
            return true;
        }

        $p = UnicodeData::graphemeClass($prev[0]);
        $n = UnicodeData::graphemeClass($next[0]);

        // CR / LF / Control 两侧恒断 —— 唯一例外是 CR×LF（GB3）
        if ($p === GraphemeBreakData::CR) {
            return $n !== GraphemeBreakData::LF;
        }
        if ($p === GraphemeBreakData::LF || $p === GraphemeBreakData::CONTROL
            || $n === GraphemeBreakData::CR || $n === GraphemeBreakData::LF
            || $n === GraphemeBreakData::CONTROL) {
            return true;
        }

        // 谚文：音节由 L/V/T 组合而成，簇是三段而非一字（GB6–GB8）
        if ($p === GraphemeBreakData::L
            && ($n === GraphemeBreakData::L || $n === GraphemeBreakData::V
                || $n === GraphemeBreakData::LV || $n === GraphemeBreakData::LVT)) {
            return false;
        }
        if (($p === GraphemeBreakData::LV || $p === GraphemeBreakData::V)
            && ($n === GraphemeBreakData::V || $n === GraphemeBreakData::T)) {
            return false;
        }
        if (($p === GraphemeBreakData::LVT || $p === GraphemeBreakData::T)
            && $n === GraphemeBreakData::T) {
            return false;
        }

        // 组合记号、零宽连接符、间距标记、前置标记：一律粘在**前**一个簇上
        if ($n === GraphemeBreakData::EXTEND || $n === GraphemeBreakData::ZWJ
            || $n === GraphemeBreakData::SPACING) {
            return false;
        }
        if ($p === GraphemeBreakData::PREPEND) {
            return false;
        }

        // GB9c：Indic 连写（क + ् + त）整串是一个簇。走的是 InCB 属性，不是 GCB
        if (UnicodeData::graphemeIncb($next[0]) === GraphemeBreakData::INCB_CONSONANT
            && self::indicConjunctBefore($text, $offset)) {
            return false;
        }

        // GB11：ZWJ 把 emoji 接成一条（👨‍👩‍👧‍👦）；GB12/13：Regional Indicator 成对成旗（🇨🇳）
        if ($p === GraphemeBreakData::ZWJ && UnicodeData::graphemePict($next[0])
            && self::pictBeforeZwj($text, $prev[1])) {
            return false;
        }
        if ($p === GraphemeBreakData::REGIONAL && $n === GraphemeBreakData::REGIONAL
            && self::regionalRunIsOdd($text, $offset)) {
            return false;
        }

        return true;   // GB999
    }

    /**
     * 该码位能否独立成簇：GCB=Other 且不是 Indic 连写（GB9c）的辅音。
     * 整段码位全为真 ⇒ 每个码位都是边界（GB999），批量扫描无需逐偏移 `isBoundary()`。
     * @internal
     */
    public static function isStandalone(int $codepoint): bool
    {
        return UnicodeData::graphemeClass($codepoint) === GraphemeBreakData::OTHER
            && UnicodeData::graphemeIncb($codepoint) !== GraphemeBreakData::INCB_CONSONANT;
    }

    /**
     * GB9c 的左看：`Consonant [Extend Linker]* Linker [Extend Linker]*` 是否就在边界左侧。
     *
     * ★ 跳过的必须是 InCB=Extend/Linker（**不是** GCB=Extend）：两条规则问的是两张表。
     *   中途必须见到至少一个 Linker —— 单纯"辅音后面跟一串记号"不算连写。
     */
    private static function indicConjunctBefore(string $text, int $offset): bool
    {
        $seenLinker = false;
        $i = $offset;
        while ($i > 0) {
            $char = Utf8::charAt($text, Utf8::boundaryBefore($text, $i - 1));
            if ($char === null) {
                return false;
            }
            $incb = UnicodeData::graphemeIncb($char[0]);
            if ($incb === GraphemeBreakData::INCB_LINKER) {
                $seenLinker = true;
            } elseif ($incb === GraphemeBreakData::INCB_EXTEND) {
                $i = $char[1];

                continue;
            } else {
                return $seenLinker && $incb === GraphemeBreakData::INCB_CONSONANT;
            }
            $i = $char[1];
        }

        return false;
    }

    /**
     * GB11 的左看：从 ZWJ 往回跳过 `Extend*`，看基字是不是 ExtPict。
     *
     * ★ 跳过的必须是 GCB=Extend（不是"长得像修饰符"）：肤色修饰符是 ExtPict **且**
     *   Extend，两条规则各问一次，别合并判断。
     */
    private static function pictBeforeZwj(string $text, int $zwjStart): bool
    {
        $i = $zwjStart;
        while ($i > 0) {
            $char = Utf8::charAt($text, Utf8::boundaryBefore($text, $i - 1));
            if ($char === null) {
                return false;
            }
            if (UnicodeData::graphemeClass($char[0]) !== GraphemeBreakData::EXTEND) {
                return UnicodeData::graphemePict($char[0]);
            }
            $i = $char[1];
        }

        return false;
    }

    /**
     * 边界**左侧**连续 RI 的个数是不是奇数（奇数 ⇒ 不破，于是两两成旗）。
     *
     * ★ 从右往左数而不是从左往右：调用方手里只有边界，没有"段首"。
     */
    private static function regionalRunIsOdd(string $text, int $offset): bool
    {
        $count = 0;
        $i = $offset;
        while ($i > 0) {
            $char = Utf8::charAt($text, Utf8::boundaryBefore($text, $i - 1));
            if ($char === null || UnicodeData::graphemeClass($char[0]) !== GraphemeBreakData::REGIONAL) {
                break;
            }
            ++$count;
            $i = $char[1];
        }

        return $count % 2 === 1;
    }

}
