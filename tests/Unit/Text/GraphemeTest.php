<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Text;

use Drift\Text\Grapheme;
use Drift\Text\Unicode\UnicodeData;
use Drift\Text\TextDraft;
use Drift\Text\Utf8;
use PHPUnit\Framework\TestCase;

/**
 * 字素簇边界：**官方一致性用例** + 应用侧看得见的几种簇。
 *
 * ★ 判据来自 UCD 的 `GraphemeBreakTest.txt`（与表同版），不是本仓生成的 ——
 *   用生成器的输出去核对生成器是零信息量。这条纪律与 `tools/i18n.php` 头注同源。
 * ★ `before` / `after` / `isBoundary` / `boundaries()` 四条要一起过同一批用例：
 *   它们各走各的局部扫描，只测其中一条会让"另外三条偷偷错"逃过。
 */
final class GraphemeTest extends TestCase
{
    /** 与 `UnicodeData::VERSION` 必须一致（换版本是同一笔提交） */
    private const string DATA = __DIR__ . '/../../Data/UCD-16.0.0/GraphemeBreakTest.txt';

    /**
     * 官方 1093 条用例：每条同时核四个入口。
     */
    public function testUcdConformance(): void
    {
        self::assertSame('16.0.0', UnicodeData::VERSION, '判据文件与表的版本必须同版');

        $raw = \file_get_contents(self::DATA);
        self::assertIsString($raw, '缺 ' . self::DATA);

        $failures = [];
        $cases = 0;
        foreach (\explode("\n", $raw) as $number => $line) {
            $body = \trim(\explode('#', $line, 2)[0]);
            if ($body === '') {
                continue;
            }

            $codepoints = [];
            $breaks = [];
            foreach (\preg_split('/\s+/', $body) ?: [] as $token) {
                if ($token === '÷') {
                    $breaks[] = true;
                } elseif ($token === '×') {
                    $breaks[] = false;
                } else {
                    $codepoints[] = (int) \hexdec($token);
                }
            }

            $text = '';
            foreach ($codepoints as $codepoint) {
                $text .= Utf8::encode($codepoint);
            }

            // 标记数 = 码位数 + 1：第 i 个标记说的是第 i 个码位**之前**断不断
            $expected = [];
            $offset = 0;
            foreach ($codepoints as $i => $codepoint) {
                if ($breaks[$i] ?? true) {
                    $expected[] = $offset;
                }
                $offset += Utf8::byteLength($codepoint);
            }
            if ($breaks[\count($codepoints)] ?? true) {
                $expected[] = $offset;
            }

            ++$cases;
            foreach (self::diff($text, $expected) as $line) {
                $failures[] = 'line ' . ($number + 1) . ': ' . $line;
            }
        }

        self::assertGreaterThan(1000, $cases, '用例文件没被解析出来');
        self::assertSame([], \array_slice($failures, 0, 8), \count($failures) . ' 处不符');
    }

    /**
     * 码位**中间**的偏移一律不是边界 —— 而不是"看情况"。
     *
     * ★ 这是 `@api` 方法对任意字节偏移的承诺。少这一条时，续字节被 `charAt()` 解成
     *   `U+FFFD`（GCB = Other），一路落到 GB999 返回 **true**：调用方按"每个字节都是
     *   一个插入符位置"扫，光标就会停在半个字里。错得毫无征兆。
     * ★ 成对：码位首字节上仍要按 UAX 判（ZWJ 两侧不破），别把"一律 false"当解。
     */
    public function testMidCodepointOffsetsAreNeverBoundaries(): void
    {
        $text = "a\u{1F468}\u{200D}\u{1F469}b";
        $length = \strlen($text);

        $continuations = 0;
        for ($i = 1; $i < $length; $i++) {
            if ((\ord($text[$i]) & 0xC0) === 0x80) {
                ++$continuations;
                self::assertFalse(Grapheme::isBoundary($text, $i), '码位中间不是边界：offset ' . $i);
            }
        }

        self::assertGreaterThan(0, $continuations, '样本里得有续字节，否则这条判据什么都没测');
        self::assertTrue(Grapheme::isBoundary($text, 0), '开头是边界');
        self::assertFalse(Grapheme::isBoundary($text, 1 + \strlen("\u{1F468}")), 'ZWJ 左侧不破');
    }

    /**
     * 编一个字符后按退格：**整簇**一起走。
     *
     * ★ 这是用户唯一能直接看见的那一面 —— 上面的用例证明边界对不对，这条证明
     *   编辑动作确实走了那个边界（而不是各自又算了一遍）。
     */
    public function testBackspaceRemovesWholeCluster(): void
    {
        $cases = [
            '🇨🇳' => '国旗（两个 RI 合成一面）',
            '👍🏽' => '肤色修饰符',
            "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}\u{200D}\u{1F466}" => 'ZWJ 家庭',
            "e\u{0301}" => '组合重音（é 的分解式）',
            "👨\u{200D}👩\u{200D}👧" => 'ZWJ 三口',
            "\u{1100}\u{1161}\u{11A8}" => '谚文字母组合（각）',
            "\u{0915}\u{094D}\u{0915}" => 'Indic 连写（KA + VIRAMA + KA，GB9c）',
        ];

        foreach ($cases as $cluster => $label) {
            $draft = new TextDraft('A' . $cluster);
            $draft->moveCaretToEnd();
            $draft->deleteBackward();

            self::assertSame('A', $draft->text(), $label . '：退格应删整簇');
            self::assertSame(1, $draft->caretOffset(), $label . '：插入符落在簇首');
        }
    }

    /**
     * 逐字前进 / 后退不会停在簇中间。
     */
    public function testCaretStepsOverWholeCluster(): void
    {
        $family = "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}";
        $text = 'a' . $family . 'b';
        $draft = new TextDraft($text);
        $draft->moveCaret(0);

        $stops = [$draft->caretOffset()];
        for ($i = 0; $i < 6; $i++) {
            $draft->moveCaret($draft->nextBoundary());
            $stops[] = $draft->caretOffset();
        }

        self::assertSame([0, 1, 1 + \strlen($family), \strlen($text)], \array_values(\array_unique($stops)), '只在三个簇边界上停');
    }

    /**
     * 区间两端落在同一个簇内 ⇒ 选区覆盖整簇，**不许缩成空**。
     *
     * ★ 双击 / 拖选的落点字节来自像素，天然可能落在簇内；词扫描按码位给出的区间
     *   也随之在簇内。两端都向下吸附时 `from == to`，高亮宽度为 0 —— 用户看到
     *   "选了个寂寞"。
     * ★ 反过来，明确折叠（`selectRange($x, $x)`）仍须是折叠：不能因为那点在簇内
     *   就展开成整簇。两端规则相反，这两条要一起钉住。
     */
    public function testSelectionInsideOneClusterCoversWholeCluster(): void
    {
        $family = "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}";
        $draft = new TextDraft('x' . $family . 'y');

        $draft->selectRange(1 + 2, 1 + 6);
        self::assertSame($family, $draft->selectedText(), '簇内的区间应扩到整簇');

        // 词扫描给的区间同样会落在簇内（落点来自像素）：非空区间不得被吸附成空选
        $draft->selectWordAt(1 + 2);
        self::assertNotSame('', $draft->selectedText(), '非空区间不许变成空选');
        self::assertContains($draft->selectionStart(), $draft->boundaries(), '起点在簇边界');
        self::assertContains($draft->selectionEnd(), $draft->boundaries(), '终点在簇边界');

        $draft->selectRange(1 + 2, 1 + 2);
        self::assertSame('', $draft->selectedText(), '同一点仍是折叠，不展开成簇');
    }

    /**
     * 畸形 UTF-8 不许把边界计算拖成死循环或越界。
     *
     * ★ 孤立续字节 / 截断的 emoji 前缀都只算一个替换字符（A106），簇算法必须原样
     *   继承那条口径 —— 它读的是同一批 `Utf8` 原语。
     */
    public function testMalformedBytesTerminate(): void
    {
        foreach (["A\x80", "A\xE4\xBD", "\xF0\x9F", "A\x80B", "中\x80文"] as $text) {
            $bounds = (new TextDraft($text))->boundaries();

            self::assertSame(0, $bounds[0], \bin2hex($text));
            self::assertSame(\strlen($text), $bounds[\count($bounds) - 1], \bin2hex($text));
            self::assertSame($bounds, \array_values(\array_unique($bounds)), \bin2hex($text));
            self::assertSame(0, Grapheme::before($text, 0));
            self::assertSame(\strlen($text), Grapheme::after($text, \strlen($text)));
        }
    }

    /**
     * 谚文音节块的 LV/LVT 是**现算**的（表里剔掉了 798 条），抽两种收尾验证。
     *
     * ★ 가 = U+AC00（LV，无终声）、각 = U+AC01（LVT，终声 ㄱ）：前者对后随 V/W 不破，
     *   后者与后续 T 不破；两者与别的字符之间必须断。
     */
    public function testHangulSyllableClassIsComputed(): void
    {
        $draft = new TextDraft("\u{AC00}\u{AC01}");
        self::assertSame([0, 3, 6], $draft->boundaries(), '两个完整音节各占一个簇');
        self::assertSame(3, Grapheme::after("\u{AC00}\u{AC01}", 0));
        self::assertSame(0, Grapheme::before("\u{AC00}\u{AC01}", 2), '簇内偏移吸附到簇首');
    }

    /**
     * 把一处不符翻译成人能读的四种入口对账。
     *
     * @param list<int> $expected 期望的字素边界（含 0 与末尾）
     *
     * @return list<string>
     */
    private static function diff(string $text, array $expected): array
    {
        $out = [];
        $length = \strlen($text);

        $bounds = (new TextDraft($text))->boundaries();
        if ($bounds !== $expected) {
            $out[] = \sprintf('boundaries()=%s 期望 %s', \implode(',', $bounds), \implode(',', $expected));
        }

        for ($offset = 0; $offset <= $length; $offset++) {
            $floor = 0;
            $ceil = $length;
            foreach ($expected as $bound) {
                if ($bound <= $offset) {
                    $floor = $bound;
                } elseif ($ceil === $length) {
                    $ceil = $bound;
                }
            }

            if (Grapheme::before($text, $offset) !== $floor) {
                $out[] = \sprintf('before(%d)=%d 期望 %d', $offset, Grapheme::before($text, $offset), $floor);
            }
            if (Grapheme::after($text, $offset) !== $ceil) {
                $out[] = \sprintf('after(%d)=%d 期望 %d', $offset, Grapheme::after($text, $offset), $ceil);
            }
        }

        return $out;
    }

    /** `isStandalone` 快路判据：普通码位自成一簇，会黏连或参与特殊规则的一律排除 */
    public function testStandalonePredicate(): void
    {
        self::assertTrue(Grapheme::isStandalone(0x61), 'ASCII 字母');
        self::assertTrue(Grapheme::isStandalone(0x4E2D), 'CJK');
        self::assertFalse(Grapheme::isStandalone(0x0301), '组合符 Extend');
        self::assertFalse(Grapheme::isStandalone(0x200D), 'ZWJ');
        self::assertFalse(Grapheme::isStandalone(0x0A), 'LF 控制符');
        self::assertFalse(Grapheme::isStandalone(0x1100), '谚文 L');
        self::assertFalse(Grapheme::isStandalone(0x1F1E8), '区域指示符');
        self::assertFalse(Grapheme::isStandalone(0x0915), 'Indic 辅音（GB9c）');
    }
}
