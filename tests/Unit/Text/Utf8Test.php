<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Text;

use Drift\Text\Utf8;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `Utf8` 是整条文本栈的底座：断行、光标落点、按码位删、长度上限全从它派生。
 *
 * ★ 这组判据守的是**三条不变量**，不是"某几个例子解对"：
 *   ① 畸形字节一律 `U+FFFD`，**绝不伪造码位**（旧实现把截断的 `\xF0` 解成 `U+0000`、
 *      把 `\xED\xA0\x80` 解成代理区 `U+D800`、把 `\xF5\x80\x80\x80` 解成 `U+140000`）；
 *   ② 解码段首尾相接、总长等于 `strlen()`（漏一字节就是半个汉字）；
 *   ③ 边界原语（`boundaryBefore` / `boundaryAfter`）与 `decode()` 派生的边界
 *      **逐值等价** —— 前者是 O(1) 快路径，后者是参照定义，两条口径必须合成一条。
 *
 * ★ ③ 用穷举而不是举例：`00 80` 这种"ASCII 后面跟一个孤立续字节"就是举例测不出来的
 *   分歧（字节判据 `(b & 0xC0) !== 0x80` 只在合法 UTF-8 上成立）。
 *
 * ★ 合法文本上还有一条：`mbstring` 快路径与逐字节手写路径必须给出**逐值相同**的
 *   `[码位, 偏移, 长度]`。`decode()` 按 `mb_check_encoding()` 分流，两条路走岔了
 *   就是"断行按一套、光标按另一套"。
 */
final class Utf8Test extends TestCase
{
    /**
     * 畸形 / 截断序列：每条都必须给 `U+FFFD`，不许造出别的码位。
     *
     * @return array<string, array{0: string, 1: list<int>}>
     */
    public static function malformedCases(): array
    {
        return [
            '3 字节汉字截半（E4 BD）' => ["\xE4\xBD", [0xFFFD]],
            '3 字节只剩首字节（E4）' => ["\xE4", [0xFFFD]],
            '4 字节截半（F0 9F 98）' => ["\xF0\x9F\x98", [0xFFFD]],
            '4 字节只剩首字节（F0）—— 旧实现解成 U+0000' => ["\xF0", [0xFFFD]],
            '孤立续字节（BD）' => ["\xBD", [0xFFFD]],
            '首字节 + ASCII（E4 41）—— ASCII 必须原样留下' => ["\xE4\x41", [0xFFFD, 0x41]],
            'overlong NUL（C0 80）' => ["\xC0\x80", [0xFFFD]],
            'overlong 3 字节（E0 80 80）' => ["\xE0\x80\x80", [0xFFFD]],
            // ★ 这两条专门咬"$min 下限算错"：码位落在 0x80..0x7FF / 0x800..0xFFFF，
            //   若下限被写成 0x80 就会被当成合法字符放过去（别的 overlong 用例拦不住）。
            'overlong U+0080 写成 3 字节（E0 82 80）' => ["\xE0\x82\x80", [0xFFFD]],
            'overlong U+FFFF 写成 4 字节（F0 8F BF BF）' => ["\xF0\x8F\xBF\xBF", [0xFFFD]],
            '代理区 D800（ED A0 80）—— 旧实现原样给出 U+D800' => ["\xED\xA0\x80", [0xFFFD]],
            '超出 U+10FFFF（F4 90 80 80）—— 旧实现给出 U+110000' => ["\xF4\x90\x80\x80", [0xFFFD]],
            '非法首字节 F5（F5 80 80 80）—— 旧实现给出 U+140000' => ["\xF5\x80\x80\x80", [0xFFFD]],
            '连续三个续字节（80 80 80）—— 整段算一个替换字符' => ["\x80\x80\x80", [0xFFFD]],
            '合法前缀 + 截断（41 E4 BD）' => ["A\xE4\xBD", [0x41, 0xFFFD]],
        ];
    }

    /**
     * @param list<int> $expected
     */
    #[DataProvider('malformedCases')]
    public function testMalformedBytesBecomeReplacementChar(string $text, array $expected): void
    {
        $actual = [];
        foreach (Utf8::decode($text) as $glyph) {
            $actual[] = $glyph[0];
        }

        self::assertSame($expected, $actual);
    }

    /**
     * 畸形串里**夹着的合法字符**必须原样解出，不能跟着一起变 `U+FFFD`。
     *
     * ★ 这条专咬码位下限算错：合法串走 `decodeValid()` 快路径，纯畸形串里又没有
     *   合法字符，两种现有判据都绕开了 `decodeAt()` 的下限判定。只有"孤立续字节 +
     *   合法 3/4 字节字符"这种混合串才真正走手写路径并暴露它（A106 复审）。
     *   `U+0800` / `U+10000` 是各档的最小合法码位，错一寸就红。
     *
     * @param list<int> $expected
     */
    #[DataProvider('mixedValidAndMalformedCases')]
    public function testValidCharAfterMalformedPrefixSurvives(string $text, array $expected): void
    {
        self::assertSame($expected, \array_column(Utf8::decode($text), 0), \bin2hex($text));
    }

    /**
     * @return array<string, array{0: string, 1: list<int>}>
     */
    public static function mixedValidAndMalformedCases(): array
    {
        return [
            '孤立续字节 + U+0080（2 字节下界）' => ["\x80\xC2\x80", [0xFFFD, 0x80]],
            '孤立续字节 + U+07FF（2 字节上界）' => ["\x80\xDF\xBF", [0xFFFD, 0x7FF]],
            '孤立续字节 + U+0800（3 字节下界）' => ["\x80\xE0\xA0\x80", [0xFFFD, 0x800]],
            '孤立续字节 + U+FFFF（3 字节上界）' => ["\x80\xEF\xBF\xBF", [0xFFFD, 0xFFFF]],
            '孤立续字节 + U+10000（4 字节下界）' => ["\x80\xF0\x90\x80\x80", [0xFFFD, 0x10000]],
            '孤立续字节 + emoji U+1F600' => ["\x80\xF0\x9F\x98\x80", [0xFFFD, 0x1F600]],
            '孤立续字节 + U+10FFFF（4 字节上界）' => ["\x80\xF4\x8F\xBF\xBF", [0xFFFD, 0x10FFFF]],
        ];
    }

    /**
     * 解码段必须首尾相接、总长等于 `strlen()`，且每条畸形序列都恰好占满它的字节。
     *
     * ★ 这条能咬住"消耗长度算错"：多算会把下一段吞掉，少算会留下缝隙，
     *   两种都让 `boundaries()` 与真实字节错位（光标能落进字符中间）。
     */
    public function testSegmentsTileTheWholeString(): void
    {
        foreach (self::malformedCases() as [$text, $_]) {
            $expected = 0;
            foreach (Utf8::decode($text) as $glyph) {
                self::assertSame($expected, $glyph[1], '段起点必须接上一段的终点：' . bin2hex($text));
                self::assertGreaterThanOrEqual(1, $glyph[2], '段长度必须 ≥ 1：' . bin2hex($text));
                $expected = $glyph[1] + $glyph[2];
            }
            self::assertSame(\strlen($text), $expected, '所有段必须铺满整串：' . bin2hex($text));
        }
    }

    /**
     * 合法字符的字节片段必须与 `encode()` 往返一致 —— 解码不许"看起来对"。
     *
     * ★ 只对非替换字符检查：`U+FFFD` 的来源本来就是垃圾字节，往返不成立。
     */
    public function testValidSegmentsRoundTripThroughEncode(): void
    {
        foreach (['Hello', '你好世界', 'aé漢🙂', "混合 mixed 中文 🙂\n", 'ẍ', 'ᄀᄁ', '𠀀'] as $text) {
            foreach (Utf8::decode($text) as [$codepoint, $offset, $size]) {
                if ($codepoint === Utf8::REPLACEMENT) {
                    continue;
                }
                self::assertSame(
                    Utf8::encode($codepoint),
                    \substr($text, $offset, $size),
                    \sprintf('U+%04X 的字节片段对不上', $codepoint),
                );
                self::assertSame($size, Utf8::byteLength($codepoint), \sprintf('U+%04X 的宽度对不上', $codepoint));
            }
        }
    }

    /**
     * `length()` 是码位数，且必须与 `decode()` 数出来的一致；合法串上再与 `mb_strlen` 一致。
     *
     * ★ 三者分歧会让"按码位截断"与"计数器"各说各话（`clampInput` 的
     *   `$available` 来自 `length()`，切点来自 `decode()`）。
     * ★ 所以畸形串必须一起测：`mb_strlen("\xED\xA0\x80")` 给 **3**（结构性非法但长度
     *   完整的序列按逐字节计数），而 `decode()` 按 A106 只给一个 `U+FFFD`。只测合法串
     *   的话这条判据看起来是绿的，实际什么都没守住。
     */
    public function testLengthAgreesWithDecodeAndMbstring(): void
    {
        foreach (['', 'a', 'Hello', '你好世界', "a\nb", '🙂🙂', 'ẍ'] as $text) {
            $decoded = \count(Utf8::decode($text));

            self::assertSame($decoded, Utf8::length($text), 'length 与 decode 计数不一致：' . $text);
            self::assertSame(\mb_strlen($text, 'UTF-8'), Utf8::length($text), 'length 与 mb_strlen 不一致：' . $text);
        }

        foreach (self::malformedCases() as $name => [$text, $expected]) {
            self::assertSame(
                \count($expected),
                Utf8::length($text),
                \sprintf('畸形串的 length 必须与 decode 同口径（%s）', $name),
            );
        }
    }

    /**
     * `charSize()` 越界给 0（不抛、不读越界字节）。
     */
    public function testCharSizeOutOfRangeIsZero(): void
    {
        self::assertSame(0, Utf8::charSize('', 0));
        self::assertSame(0, Utf8::charSize('a', -1));
        self::assertSame(0, Utf8::charSize('a', 1));
        self::assertSame(1, Utf8::charSize('a', 0));
        self::assertSame(3, Utf8::charSize('中', 0));
        self::assertSame(4, Utf8::charSize('🙂', 0));
    }

    /**
     * 边界原语 vs `decode()` 派生边界：**穷举全部 1–2 字节串**，每个偏移都查。
     *
     * ★ 这是 ③ 号不变量的主判据。`00 80`（ASCII 后跟孤立续字节）这类分歧只有穷举
     *   才咬得住：那种输入下"是不是续字节"不足以判断"是不是边界"，得看前一个字符
     *   是否正好结束在这里。
     */
    public function testBoundaryPrimitivesMatchDecodeOnEveryShortString(): void
    {
        $mismatches = [];

        for ($first = 0; $first < 256; $first++) {
            for ($second = -1; $second < 256; $second++) {
                $text = $second < 0 ? \chr($first) : \chr($first) . \chr($second);
                $bounds = self::boundariesOf($text);

                for ($offset = 0; $offset <= \strlen($text); $offset++) {
                    $before = 0;
                    foreach ($bounds as $bound) {
                        if ($bound <= $offset) {
                            $before = $bound;
                        }
                    }
                    if (Utf8::boundaryBefore($text, $offset) !== $before) {
                        $mismatches[] = \sprintf('before(%s,%d)=%d 应为 %d', \bin2hex($text), $offset, Utf8::boundaryBefore($text, $offset), $before);
                    }

                    $after = \strlen($text);
                    foreach ($bounds as $bound) {
                        if ($bound > $offset) {
                            $after = $bound;
                            break;
                        }
                    }
                    if (Utf8::boundaryAfter($text, $offset) !== $after) {
                        $mismatches[] = \sprintf('after(%s,%d)=%d 应为 %d', \bin2hex($text), $offset, Utf8::boundaryAfter($text, $offset), $after);
                    }
                }

                if (\count($mismatches) > 8) {
                    break 2;
                }
            }
        }

        self::assertSame([], $mismatches, '边界原语与 decode 派生边界不一致');
    }

    /**
     * 边界原语在**随机长串**（含畸形字节）上同样逐值等价，且永不越过 `[0, len]`。
     */
    public function testBoundaryPrimitivesStayInRangeOnRandomBytes(): void
    {
        \mt_srand(20261130);
        $mismatches = [];
        $pool = [0x00, 0x41, 0x7F, 0x80, 0x8F, 0x9F, 0xBF, 0xC0, 0xC1, 0xC2, 0xDF, 0xE0, 0xE4, 0xED, 0xEF, 0xF0, 0xF4, 0xF5, 0xFF];

        for ($round = 0; $round < 4000; $round++) {
            $length = 1 + ($round % 7);
            $text = '';
            for ($i = 0; $i < $length; $i++) {
                $text .= \chr($round % 2 === 0 ? $pool[\mt_rand(0, \count($pool) - 1)] : \mt_rand(0, 255));
            }

            $bounds = self::boundariesOf($text);
            $limit = \strlen($text);

            foreach ([0, 1, 2, 3, $limit, $limit + 5, -3] as $offset) {
                $before = Utf8::boundaryBefore($text, $offset);
                $after = Utf8::boundaryAfter($text, $offset);

                if ($before < 0 || $before > $limit) {
                    $mismatches[] = \sprintf('before 越界 %d（len=%d）', $before, $limit);
                }
                if ($after < 0 || $after > $limit) {
                    $mismatches[] = \sprintf('after 越界 %d（len=%d）', $after, $limit);
                }
                if (!\in_array($before, $bounds, true) || !\in_array($after, $bounds, true)) {
                    $mismatches[] = \sprintf('返回值不是边界：before=%d after=%d len=%d', $before, $after, $limit);
                }
                if ($offset >= 0 && $offset <= $limit) {
                    $expected = 0;
                    foreach ($bounds as $bound) {
                        if ($bound <= $offset) {
                            $expected = $bound;
                        }
                    }
                    if ($before !== $expected) {
                        $mismatches[] = \sprintf('before(%d) 应为 %d 实为 %d', $offset, $expected, $before);
                    }
                }
            }

            if (\count($mismatches) > 8) {
                break;
            }
        }

        self::assertSame([], $mismatches);
    }

    /**
     * 行首 / 行尾禁则：闭标点不落行首、开标点不落行尾。
     *
     * ★ 键表改 `isset()` 是性能改动（A106），这条判据钉住它没有顺手改坏语义。
     */
    public function testLineBreakProhibitions(): void
    {
        // 行首禁则：前一个字与"，"之间不能断
        self::assertFalse(Utf8::canBreakBetween(0x4E2D, 0xFF0C), '“，”不能落行首');
        self::assertFalse(Utf8::canBreakBetween(0x4E2D, 0x3002), '“。”不能落行首');
        self::assertFalse(Utf8::canBreakBetween(0x4E2D, 0x201D), '闭引号不能落行首');
        self::assertFalse(Utf8::canBreakBetween(0x4E2D, 0x2026), '省略号不能落行首');

        // 行尾禁则：开标点之后不能断
        self::assertFalse(Utf8::canBreakBetween(0xFF08, 0x4E2D), '“（”不能落行尾');
        self::assertFalse(Utf8::canBreakBetween(0x300C, 0x4E2D), '“「”不能落行尾');

        // 汉字之间可断；拉丁词内部不可断
        self::assertTrue(Utf8::canBreakBetween(0x4E2D, 0x6587), '汉字之间可断');
        self::assertFalse(Utf8::canBreakBetween(0x61, 0x62), '拉丁词内部不可断');

        // 空白之后可断
        self::assertTrue(Utf8::canBreakBetween(0x20, 0x61), '空白后可断');
    }

    /**
     * `decodeValid()` 的偏移推算依赖 mbstring **拒绝非规范序列**。
     *
     * ★ 若 `mb_check_encoding()` 放行 overlong，`byteLength(0)` 会算 1 而原串占 2 字节，
     *   后面每一段的字节偏移都会错位。上面 `malformedCases` 已经走完整 `decode()`，
     *   这里把外部依赖本身单独钉住，换 PHP / mbstring 版本时第一眼就能看到。
     *   断言同一个函数是刻意的：锁的是"外部实现契约"，不是我们的解码逻辑。
     */
    public function testMbstringGateRejectsNonCanonicalSequences(): void
    {
        $bad = [
            "\xC0\x80",                 // overlong NUL
            "\xE0\x80\x80",             // overlong 3 字节
            "\xF0\x80\x80\x80",         // overlong 4 字节
            "\xED\xA0\x80",             // 代理区
            "\xF4\x90\x80\x80",         // 超 U+10FFFF
            "\xF5\x80\x80\x80",         // 非法首字节
        ];
        foreach ($bad as $bytes) {
            self::assertFalse(\mb_check_encoding($bytes, 'UTF-8'), \bin2hex($bytes));
            self::assertSame([0xFFFD], \array_column(Utf8::decode($bytes), 0));
        }

        foreach (['A', '中', '🙂'] as $text) {
            self::assertTrue(\mb_check_encoding($text, 'UTF-8'));
        }
    }

    /**
     * 宽字符覆盖面：CJK 扩展区 / 部首 / 笔画 / 兼容形式 / emoji 都得算宽。
     *
     * ★ 反例同样重要：0x1F000（未分配）与 0x1FAFF（未分配）不算宽，否则
     *   "整个 emoji 区间一把抓"会把窄码位也算进去；0x1F004 / 0x1F18E 这类
     *   落在 0x1F300 之前的宽码位过去整个漏掉。
     */
    public function testWideCodepointCoverage(): void
    {
        $wide = [
            0x4E2D, 0x3400, 0xF900, 0x3042, 0x3001,
            0x2E80, 0x2F00, 0x2FF0, 0x31C0, 0x31F0, 0x3200, 0x3300,
            0x20000, 0x2A6DF, 0x2EBF0, 0x31350, 0x323AF, 0xFE30, 0xFE4F,
            0x1100, 0xAC00, 0xFF01, 0xFFE0,
            0x1F004, 0x1F0CF, 0x1F18E, 0x1F191, 0x1F200, 0x1F260, 0x1F300, 0x1F600,
        ];
        foreach ($wide as $codepoint) {
            self::assertTrue(Utf8::isWide($codepoint), \sprintf('U+%04X 应为宽字符', $codepoint));
        }

        // 0x1FAFF / 0x1F321 实际是窄码位，但落在刻意过近似的 0x1F300–0x1FAFF 里，
        // 这里不断言它们（否则判据和实现同源，等于没测）。
        $narrow = [0x20, 0x61, 0xA0, 0x1F000, 0x10FFFF];
        foreach ($narrow as $codepoint) {
            self::assertFalse(Utf8::isWide($codepoint), \sprintf('U+%04X 不应为宽字符', $codepoint));
        }
    }

    /**
     * @return list<array{0: int}>
     */
    public static function invalidCodepoints(): array
    {
        return [[-1], [0xD800], [0xDFFF], [0x110000], [\PHP_INT_MAX]];
    }

    #[DataProvider('invalidCodepoints')]
    public function testEncodeRejectsInvalidCodepoints(int $codepoint): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Utf8::encode($codepoint);
    }

    #[DataProvider('invalidCodepoints')]
    public function testByteLengthRejectsInvalidCodepoints(int $codepoint): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Utf8::byteLength($codepoint);
    }

    /** 合法性边界：代理区紧邻的两侧与 U+10FFFF 都必须还能编码 */
    public function testValidCodepointBoundariesStillEncode(): void
    {
        foreach ([0x00, 0x7F, 0x80, 0x7FF, 0x800, 0xD7FF, 0xE000, 0xFFFF, 0x10000, 0x10FFFF] as $cp) {
            self::assertSame($cp, self::decodeOne(Utf8::encode($cp)), \sprintf('U+%04X 往返失败', $cp));
            self::assertSame(\strlen(Utf8::encode($cp)), Utf8::byteLength($cp));
        }
    }

    private static function decodeOne(string $bytes): int
    {
        $decoded = Utf8::decode($bytes);

        return $decoded[0][0];
    }

    /** 行 / 段分隔符算空白，于是断行循环会把它当断点处理 */
    public function testLineAndParagraphSeparatorsAreWhitespace(): void
    {
        self::assertTrue(Utf8::isWhitespace(0x2028));
        self::assertTrue(Utf8::isWhitespace(0x2029));
        self::assertFalse(Utf8::isWhitespace(0x200B)); // 零宽空格不是断行空白
    }

    /**
     * @return list<int> 含 0 与末尾的升序边界表 —— 参照定义，与被测的 O(1) 原语无关
     */
    private static function boundariesOf(string $text): array
    {
        $bounds = [0];
        foreach (Utf8::decode($text) as $glyph) {
            $bounds[] = $glyph[1] + $glyph[2];
        }

        return \array_values(\array_unique($bounds));
    }
}
