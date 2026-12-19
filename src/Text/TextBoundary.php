<?php
declare(strict_types=1);

namespace Drift\Text;

/**
 * 词 / 段的字节区间查询（纯函数、零状态、零宿主依赖）。
 * 词 = 同类字符连续段：拉丁词 / CJK / 空白 / 其它四类（详见 `classOf()`）。
 * 无词典：**中文不分词**，连续汉字算一个词（比猜错更诚实）。
 * 入参出参一律**字节偏移**；`$offset` 是插入符位置（字符之间的缝），不是第几个字符。
 *
 * ★ 只从插入符向两侧局部扫描：为一个词解码整串会建几万个元素的数组，
 *   大文本框里一次 Ctrl+← 就能吃掉一整帧（63 KB 实测 5 ms）。规则与
 *   `Utf8::boundaryBefore()` / `boundaryAfter()` 共用，边界口径不会分叉。
 * @api
 */
final class TextBoundary
{
    private const int RUN_LATIN = 1;
    private const int RUN_CJK = 2;
    private const int RUN_SPACE = 3;
    private const int RUN_OTHER = 4;

    /** 换行（段落分隔）；`\r` 只作为 `\r\n` 的前半个字节被吞掉 */
    private const int NEWLINE = 0x0A;
    private const int CARRIAGE_RETURN = 0x0D;

    private function __construct()
    {
    }

    /**
     * 插入符所在的**词**区间 `[start, end)`（字节偏移，`end` 不含）。
     * 取侧规则：右邻是词字符 ⇒ 右侧段；否则 ⇒ 左侧段（左边无字符则退右侧）。
     * ★ 规则 1（右邻是词字符选右侧）是这一族里唯一"少一行就错"处。
     * @return array{0: int, 1: int}
     */
    public static function wordAt(string $text, int $offset): array
    {
        $length = \strlen($text);
        if ($length === 0) {
            return [0, 0];
        }

        $offset = self::clamp($offset, $length);
        $boundary = Utf8::boundaryBefore($text, $offset);
        $right = self::at($text, $boundary);
        $left = self::endingAt($text, $boundary);

        if ($right !== null && self::isWord($right[0])) {
            $pick = $right;
        } elseif ($left !== null) {
            $pick = $left;
        } else {
            $pick = $right;
        }
        if ($pick === null) {
            return [$offset, $offset];
        }

        $class = self::classOf($pick[0]);
        $start = $pick[1];
        $end = $pick[2];
        while (($prev = self::endingAt($text, $start)) !== null && self::classOf($prev[0]) === $class) {
            $start = $prev[1];
        }
        while (($next = self::at($text, $end)) !== null && self::classOf($next[0]) === $class) {
            $end = $next[2];
        }

        return [$start, $end];
    }

    /**
     * 插入符所在的**段**（单行编辑器里就是整串）：按 `\n` 切，`\r\n` 归前一段吞掉。
     * ★ 插入符**正好落在换行上** ⇒ 归**前**一段，否则"行尾三击"会选中下一行开头。
     * @return array{0: int, 1: int}
     */
    public static function paragraphAt(string $text, int $offset): array
    {
        $length = \strlen($text);
        $offset = self::clamp($offset, $length);

        $start = 0;
        $end = $length;
        for ($i = 0; $i < $offset; $i++) {
            if (\ord($text[$i]) === self::NEWLINE) {
                $start = $i + 1;
            }
        }
        for ($i = $offset; $i < $length; $i++) {
            if (\ord($text[$i]) !== self::NEWLINE) {
                continue;
            }
            // 换行归前一段：`\r\n` 的 `\r` 不算内容
            $end = ($i > 0 && \ord($text[$i - 1]) === self::CARRIAGE_RETURN) ? $i - 1 : $i;
            break;
        }

        return [$start, $end];
    }

    /**
     * `$offset` 左侧最近的**词首**（`Ctrl+←` 落点）。
     * 两步、顺序不可换：① 跳过紧邻空白/标点 → ② 跳过同类词段到首。
     * 与 {@see self::wordAt()} 共用 `classOf()`，保证双击选中的词与跳转跳过的是同一区间。
     */
    public static function previousWordStart(string $text, int $offset): int
    {
        $length = \strlen($text);
        if ($length === 0) {
            return 0;
        }

        $offset = self::clamp($offset, $length);
        $current = self::endingAt($text, $offset);
        if ($current === null) {
            return 0;
        }

        while ($current !== null && !self::isWord($current[0])) {
            $current = self::endingAt($text, $current[1]);
        }
        if ($current === null) {
            return 0;
        }

        $class = self::classOf($current[0]);
        while (true) {
            $prev = self::endingAt($text, $current[1]);
            if ($prev === null || self::classOf($prev[0]) !== $class) {
                break;
            }
            $current = $prev;
        }

        return $current[1];
    }

    /**
     * `$offset` 右侧最近的**词首**（`Ctrl+→` 落点；末尾返回文本长度）。
     * 三步：① 跳过所在段 → ② 跳过空白/标点 → ③ 停在词首（②③ 不可合并）。
     * 从词**中间**按 `Ctrl+→` 直接到**下一个词**首（非当前词尾）：Win32 / 浏览器 / GTK 一致。
     */
    public static function nextWordStart(string $text, int $offset): int
    {
        $length = \strlen($text);
        if ($length === 0) {
            return 0;
        }

        $offset = self::clamp($offset, $length);
        $current = self::firstAtOrAfter($text, $offset, $length);
        if ($current === null) {
            return $length;
        }

        $class = self::classOf($current[0]);
        while ($current !== null && self::classOf($current[0]) === $class) {
            $current = self::at($text, $current[2]);
        }
        while ($current !== null && !self::isWord($current[0])) {
            $current = self::at($text, $current[2]);
        }

        return $current === null ? $length : $current[1];
    }

    /**
     * `$offset` 右侧最近的**词尾**（`Ctrl+Delete` 落点；末尾返回文本长度）。
     * 在词上只前进到**当前**词尾：再跳非词会把 `ab|c def` 变成"连空格带 def 一起删"。
     */
    public static function nextWordEnd(string $text, int $offset): int
    {
        $length = \strlen($text);
        if ($length === 0) {
            return 0;
        }

        $offset = self::clamp($offset, $length);
        $current = self::firstAtOrAfter($text, $offset, $length);
        if ($current === null) {
            return $length;
        }

        while ($current !== null && !self::isWord($current[0])) {
            $current = self::at($text, $current[2]);
        }
        if ($current === null) {
            return $length;
        }

        $class = self::classOf($current[0]);
        while ($current !== null && self::classOf($current[0]) === $class) {
            $current = self::at($text, $current[2]);
        }

        return $current === null ? $length : $current[1];
    }

    /**
     * `$offset` 起（或包住它）的**字素** → `[定类码位, 簇首, 簇末]`。
     *
     * ★ 扫描单位是字素，不是码位：组合字素（基字 + 变音符）里两码位可能分属
     *   不同类（CJK + LATIN），按码位扫会在字素中间断词 —— Ctrl+← 落进簇内、
     *   双击只选半个音标。与 `TextDraft` 同走 {@see Grapheme}，边界口径不分叉。
     * ★ 定类码位取簇首：UAX #29 簇首就是基字，整簇一个类；异常输入全由 mark
     *   组成时簇首是 mark，按它自身归类即可，不额外查一张记号表。
     *
     * @return array{0: int, 1: int, 2: int}|null
     */
    private static function at(string $text, int $offset): ?array
    {
        $char = Utf8::charAt($text, $offset);
        if ($char === null) {
            return null;
        }

        $start = Grapheme::before($text, $char[1]);
        $end = Grapheme::after($text, $start);

        return [Utf8::charAt($text, $start)[0], $start, $end];
    }

    /** 终点恰好是 `$end` 的字素；`$end` 为 0 时没有左邻。 */
    private static function endingAt(string $text, int $end): ?array
    {
        if ($end <= 0) {
            return null;
        }
        if ($end > \strlen($text)) {
            return null;
        }

        return self::at($text, Grapheme::before($text, $end - 1));
    }

    /**
     * 第一个起点 ≥ `$offset` 的字素。落在簇内部时取下一簇的起点，
     * 与旧的 `firstAtOrAfter()` 一致（插入符在字素内时向后跳到整字素之后）。
     */
    private static function firstAtOrAfter(string $text, int $offset, int $length): ?array
    {
        if ($offset >= $length) {
            return null;
        }

        // offset 本身是簇首 ⇒ 就是这一簇；落在簇内 ⇒ 取下一簇起点。
        $head = Grapheme::before($text, $offset);
        $start = $head === $offset ? $offset : Grapheme::after($text, $head);

        return self::at($text, $start < $length ? $start : $offset);
    }

    /** 词字符 = 拉丁词 或 CJK（"取侧"只看这条，不看细分四类） */
    private static function isWord(int $codepoint): bool
    {
        $class = self::classOf($codepoint);

        return $class === self::RUN_LATIN || $class === self::RUN_CJK;
    }

    private static function classOf(int $codepoint): int
    {
        if (Utf8::isWhitespace($codepoint)) {
            return self::RUN_SPACE;
        }
        if (Utf8::isCjk($codepoint)) {
            return self::RUN_CJK;
        }
        if ($codepoint === 0x5F) {
            return self::RUN_LATIN;
        }

        $isAsciiAlnum = ($codepoint >= 0x30 && $codepoint <= 0x39)
            || ($codepoint >= 0x41 && $codepoint <= 0x5A)
            || ($codepoint >= 0x61 && $codepoint <= 0x7A);
        if ($isAsciiAlnum) {
            return self::RUN_LATIN;
        }
        // 带音标的拉丁字母（`café`）同类；宽字符（全角标点等）归"其它"
        if ($codepoint >= 0x80 && !Utf8::isWide($codepoint)) {
            return self::RUN_LATIN;
        }

        return self::RUN_OTHER;
    }

    private static function clamp(int $offset, int $length): int
    {
        if ($offset < 0) {
            return 0;
        }

        return $offset > $length ? $length : $offset;
    }
}
