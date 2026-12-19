<?php
declare(strict_types=1);

namespace Drift\Text;

use Drift\Text\Unicode\Data\LineBreakData;
use Drift\Text\Unicode\UnicodeData;

/**
 * UAX #14 断行（Unicode 16.0 默认规则集）。
 *
 * ★ 规则逐条对应 LB4–LB31，顺序即规范顺序；类表与 LB1 解析在 `LineBreakData`。
 * ★ 先按 LB9/LB10 折叠：附着的 CM/ZWJ 并入基字单元（断点只能落在单元之间），
 *   规则在单元序列上跑；`endsWithZwj` 留给 LB8a。
 * ★ 输出逻辑顺序的字节偏移；强制断点（BK/CR/LF/NL 之后）另列，由排版层决定行尾。
 *
 * @api
 */
final class LineBreaker
{
    private const int NO = 0;
    private const int YES = 1;
    private const int FORCED = 2;

    private function __construct()
    {
    }

    /**
     * 扫描整段文本的可断点。
     *
     * ★ 单行放得下且无硬换行时，排版层应先用 {@see self::hasHardBreak()} 走快路，
     *   不必为一行文本建整张断点表。
     */
    public static function scan(string $text): LineBreaks
    {
        if ($text === '') {
            return new LineBreaks([], []);
        }

        $cls = [];
        $baseCp = [];
        $endsZwj = [];
        $start = [];
        foreach (Utf8::decode($text) as [$cp, $offset]) {
            $c = UnicodeData::lineBreakClass($cp);
            if ($c === LineBreakData::CM || $c === LineBreakData::ZWJ) {
                $last = \count($cls) - 1;
                if ($last >= 0) {
                    $prev = $cls[$last];
                    // LB9：X (CM | ZWJ)* 归入 X；X 不含 BK/CR/LF/NL/SP/ZW
                    if ($prev !== LineBreakData::BK && $prev !== LineBreakData::CR
                        && $prev !== LineBreakData::LF && $prev !== LineBreakData::NL
                        && $prev !== LineBreakData::SP && $prev !== LineBreakData::ZW) {
                        $endsZwj[$last] = $c === LineBreakData::ZWJ;
                        continue;
                    }
                }
                // LB10：孤立 CM/ZWJ 按 U+0041（AL，非东亚宽，非 ExtPict）处理
                $cls[] = LineBreakData::AL;
                $baseCp[] = 0x41;
                $endsZwj[] = $c === LineBreakData::ZWJ;
                $start[] = $offset;
                continue;
            }
            $cls[] = $c;
            $baseCp[] = $cp;
            $endsZwj[] = false;
            $start[] = $offset;
        }

        $m = \count($cls);
        $offsets = [];
        $forced = [];
        for ($k = 1; $k < $m; $k++) {
            $r = self::rule($k, $m, $cls, $baseCp, $endsZwj);
            if ($r === self::NO) {
                continue;
            }
            $offsets[] = $start[$k];
            if ($r === self::FORCED) {
                $forced[] = $start[$k];
            }
        }

        return new LineBreaks($offsets, $forced);
    }

    /** 是否含强制换行字符（BK / CR / LF / NL）——单行快路的廉价前置判断 */
    public static function hasHardBreak(string $text): bool
    {
        return \strpbrk($text, "\x0A\x0B\x0C\x0D") !== false
            || \str_contains($text, "\u{0085}")
            || \str_contains($text, "\u{2028}")
            || \str_contains($text, "\u{2029}");
    }

    /**
     * 码位是否是硬换行字符（BK / CR / LF / NL）；排版层据此跳过不画的换行符。
     *
     * 硬断集合固定为 7 个码位，生成器断言过 UCD 没多也没少。
     */
    public static function isHardBreak(int $codepoint): bool
    {
        return $codepoint === 0x0A || $codepoint === 0x0B || $codepoint === 0x0C
            || $codepoint === 0x0D || $codepoint === 0x85
            || $codepoint === 0x2028 || $codepoint === 0x2029;
    }

    /**
     * 单元 `$k` 之前能否断（LB4–LB31 顺序；返回 NO / YES / FORCED）。
     *
     * @param list<int> $cls 单元类
     * @param list<int> $baseCp 单元基字码位（LB28a 的 ◌ 与 flags 用）
     * @param list<bool> $endsZwj 单元是否以 ZWJ 收尾
     */
    private static function rule(int $k, int $m, array $cls, array $baseCp, array $endsZwj): int
    {
        $c = $cls[$k];
        $p = $cls[$k - 1];

        // LB4 / LB5：硬断之后
        if ($p === LineBreakData::BK) {
            return self::FORCED;
        }
        if ($p === LineBreakData::CR) {
            return $c === LineBreakData::LF ? self::NO : self::FORCED;
        }
        if ($p === LineBreakData::LF || $p === LineBreakData::NL) {
            return self::FORCED;
        }
        // LB6
        if ($c === LineBreakData::BK || $c === LineBreakData::CR
            || $c === LineBreakData::LF || $c === LineBreakData::NL) {
            return self::NO;
        }
        // LB7
        if ($c === LineBreakData::SP || $c === LineBreakData::ZW) {
            return self::NO;
        }

        // 向前跳过 SP 后的第一个非 SP 单元（LB8/LB14/LB15a/LB16/LB17 共用）
        $s = $k - 1;
        while ($s >= 0 && $cls[$s] === LineBreakData::SP) {
            $s--;
        }
        // LB8
        if ($s >= 0 && $cls[$s] === LineBreakData::ZW) {
            return self::YES;
        }
        // LB8a
        if ($endsZwj[$k - 1]) {
            return self::NO;
        }
        // LB11
        if ($c === LineBreakData::WJ || $p === LineBreakData::WJ) {
            return self::NO;
        }
        // LB12
        if ($p === LineBreakData::GL) {
            return self::NO;
        }
        // LB12a
        if ($c === LineBreakData::GL
            && $p !== LineBreakData::SP && $p !== LineBreakData::BA && $p !== LineBreakData::HY) {
            return self::NO;
        }
        // LB13
        if ($c === LineBreakData::CL || $c === LineBreakData::CP || $c === LineBreakData::EX
            || $c === LineBreakData::SY) {
            return self::NO;
        }
        // LB14
        if ($s >= 0 && $cls[$s] === LineBreakData::OP) {
            return self::NO;
        }
        // LB15a
        if ($s >= 0 && $cls[$s] === LineBreakData::QU
            && (UnicodeData::lineBreakFlags($baseCp[$s]) & LineBreakData::QU_INITIAL) !== 0) {
            if ($s === 0) {
                return self::NO;
            }
            $before = $cls[$s - 1];
            if ($before === LineBreakData::BK || $before === LineBreakData::CR
                || $before === LineBreakData::LF || $before === LineBreakData::NL
                || $before === LineBreakData::OP || $before === LineBreakData::QU
                || $before === LineBreakData::GL || $before === LineBreakData::SP
                || $before === LineBreakData::ZW) {
                return self::NO;
            }
        }
        // LB15b
        if ($c === LineBreakData::QU
            && (UnicodeData::lineBreakFlags($baseCp[$k]) & LineBreakData::QU_FINAL) !== 0) {
            if ($k + 1 >= $m) {
                return self::NO;
            }
            $next = $cls[$k + 1];
            if ($next === LineBreakData::SP || $next === LineBreakData::GL
                || $next === LineBreakData::WJ || $next === LineBreakData::CL
                || $next === LineBreakData::QU || $next === LineBreakData::CP
                || $next === LineBreakData::EX || $next === LineBreakData::IS
                || $next === LineBreakData::SY || $next === LineBreakData::BK
                || $next === LineBreakData::CR || $next === LineBreakData::LF
                || $next === LineBreakData::NL || $next === LineBreakData::ZW) {
                return self::NO;
            }
        }
        // LB15c: SP ÷ IS NU
        if ($p === LineBreakData::SP && $c === LineBreakData::IS
            && $k + 1 < $m && $cls[$k + 1] === LineBreakData::NU) {
            return self::YES;
        }
        // LB15d
        if ($c === LineBreakData::IS) {
            return self::NO;
        }
        // LB16
        if ($c === LineBreakData::NS && $s >= 0
            && ($cls[$s] === LineBreakData::CL || $cls[$s] === LineBreakData::CP)) {
            return self::NO;
        }
        // LB17
        if ($c === LineBreakData::B2 && $s >= 0 && $cls[$s] === LineBreakData::B2) {
            return self::NO;
        }
        // LB18
        if ($p === LineBreakData::SP) {
            return self::YES;
        }
        // LB19
        if ($c === LineBreakData::QU
            && (UnicodeData::lineBreakFlags($baseCp[$k]) & LineBreakData::QU_INITIAL) === 0) {
            return self::NO;
        }
        if ($p === LineBreakData::QU
            && (UnicodeData::lineBreakFlags($baseCp[$k - 1]) & LineBreakData::QU_FINAL) === 0) {
            return self::NO;
        }
        // LB19a：非东亚字符包围的引号两侧都不断
        if ($c === LineBreakData::QU
            && ((UnicodeData::lineBreakFlags($baseCp[$k - 1]) & LineBreakData::EA_WIDE) === 0
                || $k + 1 >= $m
                || (UnicodeData::lineBreakFlags($baseCp[$k + 1]) & LineBreakData::EA_WIDE) === 0)) {
            return self::NO;
        }
        if ($p === LineBreakData::QU
            && ((UnicodeData::lineBreakFlags($baseCp[$k]) & LineBreakData::EA_WIDE) === 0
                || $k - 1 === 0
                || (UnicodeData::lineBreakFlags($baseCp[$k - 2]) & LineBreakData::EA_WIDE) === 0)) {
            return self::NO;
        }
        // LB20
        if ($c === LineBreakData::CB || $p === LineBreakData::CB) {
            return self::YES;
        }
        // LB20a: (sot|BK|CR|LF|NL|SP|ZW|CB|GL) (HY|U+2010) × AL
        if ($c === LineBreakData::AL && ($p === LineBreakData::HY || $baseCp[$k - 1] === 0x2010)) {
            if ($k === 1) {
                return self::NO;
            }
            $before = $cls[$k - 2];
            if ($before === LineBreakData::BK || $before === LineBreakData::CR
                || $before === LineBreakData::LF || $before === LineBreakData::NL
                || $before === LineBreakData::SP || $before === LineBreakData::ZW
                || $before === LineBreakData::CB || $before === LineBreakData::GL) {
                return self::NO;
            }
        }
        // LB21
        if ($c === LineBreakData::BA || $c === LineBreakData::HY || $c === LineBreakData::NS
            || $p === LineBreakData::BB) {
            return self::NO;
        }
        // LB21a: HL (HY | [BA - $EastAsian]) × [^HL]
        if (($p === LineBreakData::HY
                || ($p === LineBreakData::BA
                    && (UnicodeData::lineBreakFlags($baseCp[$k - 1]) & LineBreakData::EA_WIDE) === 0))
            && $k >= 2 && $cls[$k - 2] === LineBreakData::HL
            && $c !== LineBreakData::HL) {
            return self::NO;
        }
        // LB21b
        if ($p === LineBreakData::SY && $c === LineBreakData::HL) {
            return self::NO;
        }
        // LB22
        if ($c === LineBreakData::IN) {
            return self::NO;
        }
        // LB23
        if (($p === LineBreakData::AL || $p === LineBreakData::HL) && $c === LineBreakData::NU) {
            return self::NO;
        }
        if ($p === LineBreakData::NU && ($c === LineBreakData::AL || $c === LineBreakData::HL)) {
            return self::NO;
        }
        // LB23a
        if ($p === LineBreakData::PR
            && ($c === LineBreakData::ID || $c === LineBreakData::EB || $c === LineBreakData::EM)) {
            return self::NO;
        }
        if (($p === LineBreakData::ID || $p === LineBreakData::EB || $p === LineBreakData::EM)
            && $c === LineBreakData::PO) {
            return self::NO;
        }
        // LB24
        if (($p === LineBreakData::PR || $p === LineBreakData::PO)
            && ($c === LineBreakData::AL || $c === LineBreakData::HL)) {
            return self::NO;
        }
        if (($p === LineBreakData::AL || $p === LineBreakData::HL)
            && ($c === LineBreakData::PR || $c === LineBreakData::PO)) {
            return self::NO;
        }
        // LB25
        if (self::isNumberPair($k, $m, $cls, $p, $c)) {
            return self::NO;
        }
        // LB26
        if ($p === LineBreakData::JL && ($c === LineBreakData::JL || $c === LineBreakData::JV
            || $c === LineBreakData::H2 || $c === LineBreakData::H3)) {
            return self::NO;
        }
        if (($p === LineBreakData::JV || $p === LineBreakData::H2)
            && ($c === LineBreakData::JV || $c === LineBreakData::JT)) {
            return self::NO;
        }
        if (($p === LineBreakData::JT || $p === LineBreakData::H3) && $c === LineBreakData::JT) {
            return self::NO;
        }
        // LB27
        if (($p === LineBreakData::JL || $p === LineBreakData::JV || $p === LineBreakData::JT
            || $p === LineBreakData::H2 || $p === LineBreakData::H3) && $c === LineBreakData::PO) {
            return self::NO;
        }
        if ($p === LineBreakData::PR && ($c === LineBreakData::JL || $c === LineBreakData::JV
            || $c === LineBreakData::JT || $c === LineBreakData::H2 || $c === LineBreakData::H3)) {
            return self::NO;
        }
        // LB28
        if (($p === LineBreakData::AL || $p === LineBreakData::HL)
            && ($c === LineBreakData::AL || $c === LineBreakData::HL)) {
            return self::NO;
        }
        // LB28a：◌ 是 U+25CC（类为 AL，按字面码位参与）
        $pBase = $p === LineBreakData::AK || $p === LineBreakData::AS || $baseCp[$k - 1] === 0x25CC;
        $cBase = $c === LineBreakData::AK || $c === LineBreakData::AS || $baseCp[$k] === 0x25CC;
        if ($p === LineBreakData::AP && $cBase) {
            return self::NO;
        }
        if ($pBase && ($c === LineBreakData::VF || $c === LineBreakData::VI)) {
            return self::NO;
        }
        if ($p === LineBreakData::VI && $k >= 2
            && ($cls[$k - 2] === LineBreakData::AK || $cls[$k - 2] === LineBreakData::AS
                || $baseCp[$k - 2] === 0x25CC)
            && ($c === LineBreakData::AK || $baseCp[$k] === 0x25CC)) {
            return self::NO;
        }
        if ($pBase && $cBase && $k + 1 < $m && $cls[$k + 1] === LineBreakData::VF) {
            return self::NO;
        }
        // LB29
        if ($p === LineBreakData::IS && ($c === LineBreakData::AL || $c === LineBreakData::HL)) {
            return self::NO;
        }
        // LB30
        if (($p === LineBreakData::AL || $p === LineBreakData::HL || $p === LineBreakData::NU)
            && $c === LineBreakData::OP
            && (UnicodeData::lineBreakFlags($baseCp[$k]) & LineBreakData::EA_WIDE) === 0) {
            return self::NO;
        }
        if ($p === LineBreakData::CP
            && (UnicodeData::lineBreakFlags($baseCp[$k - 1]) & LineBreakData::EA_WIDE) === 0
            && ($c === LineBreakData::AL || $c === LineBreakData::HL || $c === LineBreakData::NU)) {
            return self::NO;
        }
        // LB30a
        if ($p === LineBreakData::RI && $c === LineBreakData::RI) {
            $count = 0;
            for ($r = $k - 1; $r >= 0 && $cls[$r] === LineBreakData::RI; $r--) {
                $count++;
            }
            return $count % 2 === 1 ? self::NO : self::YES;
        }
        // LB30b
        if ($c === LineBreakData::EM) {
            if ($p === LineBreakData::EB) {
                return self::NO;
            }
            if ((UnicodeData::lineBreakFlags($baseCp[$k - 1]) & LineBreakData::EXTPICT_CN) !== 0) {
                return self::NO;
            }
        }

        // LB31
        return self::YES;
    }

    /**
     * LB25：数字序列内不断（`NU (SY|IS)*` 前缀用 {@see self::numberBefore()} 回看）。
     *
     * @param list<int> $cls
     */
    private static function isNumberPair(int $k, int $m, array $cls, int $p, int $c): bool
    {
        if ($c === LineBreakData::PO || $c === LineBreakData::PR) {
            if ($p === LineBreakData::CL || $p === LineBreakData::CP) {
                if (self::numberBefore($cls, $k - 2)) {
                    return true;
                }
            }
            if (self::numberBefore($cls, $k - 1)) {
                return true;
            }
        }
        if ($c === LineBreakData::NU) {
            if ($p === LineBreakData::PO || $p === LineBreakData::PR
                || $p === LineBreakData::HY || $p === LineBreakData::IS) {
                return true;
            }
            if (self::numberBefore($cls, $k - 1)) {
                return true;
            }
        }
        if ($c === LineBreakData::OP && ($p === LineBreakData::PO || $p === LineBreakData::PR)) {
            if ($k + 1 < $m && $cls[$k + 1] === LineBreakData::NU) {
                return true;
            }
            if ($k + 2 < $m && $cls[$k + 1] === LineBreakData::IS
                && $cls[$k + 2] === LineBreakData::NU) {
                return true;
            }
        }

        return false;
    }

    /** `$from` 向左跳过 SY/IS 链后是否是 NU */
    private static function numberBefore(array $cls, int $from): bool
    {
        $i = $from;
        while ($i >= 0 && ($cls[$i] === LineBreakData::SY || $cls[$i] === LineBreakData::IS)) {
            $i--;
        }

        return $i >= 0 && $cls[$i] === LineBreakData::NU;
    }
}
