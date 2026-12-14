<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Text;

use Drift\Text\TextChange;
use Drift\Text\TextDraft;
use PHPUnit\Framework\TestCase;

/**
 * `TextDraft` 的**字节数学**。
 *
 * ★ 这块的错法都是"按一下退格删掉半个汉字"级别，而且**不会报错** ——
 *   所以每条都要钉死。字符串在 PHP 里是字节序列，插入符是字节偏移，
 *   而用户看到的是一串码位；两者之间的换算错了，界面只是"有时候怪怪的"。
 */
final class TextDraftTest extends TestCase
{
    public function testDeleteBackwardRemovesCodePointNotByte(): void
    {
        $draft = new TextDraft('中文ab');
        $draft->deleteBackward();

        self::assertSame('中文a', $draft->text());
        // 插入符落在**字符边界**上（不是"减一字节"）
        self::assertSame(\strlen('中文a'), $draft->caretOffset());
    }

    /**
     * `Ctrl+Backspace` 的落点由调用方算（`previousWordStart()`），本层只管删。
     *
     * ★ 三条一起看才有意义：正常删、落点就在插入符处（`None`，不重画）、
     *   落点越过插入符（`None`，**不能**反向删 —— 那是"反向区间"被当成负数长度）。
     */
    public function testDeleteBackwardToBoundary(): void
    {
        $draft = new TextDraft('hello world');
        $draft->moveCaretToEnd();

        self::assertSame(TextChange::Text, $draft->deleteBackwardTo(6));
        self::assertSame('hello ', $draft->text());
        self::assertSame(6, $draft->caretOffset());

        self::assertSame(TextChange::None, $draft->deleteBackwardTo(6));
        self::assertSame(TextChange::None, $draft->deleteBackwardTo(9), '落点在插入符右侧 ⇒ 不是"向前删到 9"，是什么都不做');
        self::assertSame('hello ', $draft->text());
    }

    /** 同上，向前的镜像（构造后插入符在末尾，先挪回 0） */
    public function testDeleteForwardToBoundary(): void
    {
        $draft = new TextDraft('hello world');
        $draft->moveCaret(0);

        self::assertSame(TextChange::Text, $draft->deleteForwardTo(6));
        self::assertSame('world', $draft->text());
        self::assertSame(0, $draft->caretOffset());

        self::assertSame(TextChange::None, $draft->deleteForwardTo(0));
        self::assertSame('world', $draft->text());
    }

    /**
     * 有选区 ⇒ **只删选区**，落点参数不参与。
     *
     * ★ 这是三个平台一致的行为（Win32 Edit / GTK / 浏览器）：选区是更明确的意图。
     *   若改成"删到词边界"，用户按住 Shift 选了一段再按 Ctrl+Backspace，
     *   会看到一部分选区被删、剩下的还亮着 —— 分不清是键坏了还是自己选错了。
     */
    public function testDeleteByWordWithSelectionIgnoresBoundary(): void
    {
        $draft = new TextDraft('hello world');
        $draft->selectRange(6, 11);

        self::assertSame(TextChange::Text, $draft->deleteBackwardTo(0));
        self::assertSame('hello ', $draft->text());

        $draft->selectRange(0, 5);
        self::assertSame(TextChange::Text, $draft->deleteForwardTo(11));
        self::assertSame(' ', $draft->text(), '只剩那个空格 —— 落点参数根本没参与');
    }

    /** 偏移 1 落在"中"的字节中间 ⇒ 吸附回 0，并报 `Caret`（要重画插入符） */
    public function testCaretSnapsToCharacterBoundary(): void
    {
        $draft = new TextDraft('中文');

        self::assertSame(TextChange::Caret, $draft->moveCaret(1));
        self::assertSame(0, $draft->caretOffset());
    }

    /**
     * `snap` / `previousBoundary` / `nextBoundary` 是 O(簇长) 的局部扫描，
     * 而 `boundaries()` 是整串前进的**参照定义** —— 两者必须逐值等价。
     *
     * ★ 判据对着参照算，不重复实现的算法：否则"两边一起错"照样全绿。
     * ★ 输入含孤立续字节（`A\x80`）与截断序列：那种串上"是续字节"不足以判断
     *   "是边界"，只有拿参照比才咬得住。
     * ★ 必须含**多码位簇**（emoji / 组合记号 / 谚文 / 国旗）：只放单码位样本时，
     *   吸附口径退回码位也全绿 —— 这条判据就白写了。
     */
    public function testBoundaryNavigationMatchesReferenceOnEveryOffset(): void
    {
        $samples = [
            '',
            'a',
            'abc',
            '中文',
            'a中b',
            '🙂x',
            "A\x80",
            "\xE4\xBD",
            "A\xE4\xBD",
            "A\x80B",
            '中a文b',
            "e\u{0301}",
            "\u{1F44D}\u{1F3FD}",
            "\u{1F1E8}\u{1F1F3}",
            "\u{1F1E8}\u{1F1F3}\u{1F1FA}\u{1F1F8}",
            "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}",
            "a\u{1F468}\u{200D}\u{1F469}b",
            "\u{1100}\u{1161}\u{11A8}",
            "\u{0915}\u{094D}\u{0924}",
            "a\u{0D}\u{0A}b",
        ];

        foreach ($samples as $text) {
            $bounds = (new TextDraft($text))->boundaries();
            $length = \strlen($text);

            for ($offset = -2; $offset <= $length + 2; $offset++) {
                $clamped = \max(0, \min($length, $offset));

                // 参照：不大于 $clamped 的最近边界
                $snapExpected = 0;
                foreach ($bounds as $bound) {
                    if ($bound <= $clamped) {
                        $snapExpected = $bound;
                    }
                }

                $draft = new TextDraft($text);
                $draft->moveCaret($offset);
                self::assertSame($snapExpected, $draft->caretOffset(), \sprintf('snap(%d) on %s', $offset, \bin2hex($text)));

                // previousBoundary：严格小于插入符的最近边界
                $draft->moveCaret($length);
                $previousExpected = 0;
                foreach ($bounds as $bound) {
                    if ($bound < $length) {
                        $previousExpected = $bound;
                    }
                }
                if ($length > 0) {
                    self::assertSame($previousExpected, $draft->previousBoundary(), \sprintf('previousBoundary on %s', \bin2hex($text)));
                }

                // nextBoundary：严格大于插入符的最近边界（末尾 ⇒ len）
                $nextExpected = $length;
                foreach ($bounds as $bound) {
                    if ($bound > $clamped) {
                        $nextExpected = $bound;
                        break;
                    }
                }
                $draft->moveCaret($offset);
                self::assertSame($nextExpected, $draft->nextBoundary(), \sprintf('nextBoundary(%d) on %s', $offset, \bin2hex($text)));
            }
        }
    }

    /**
     * 退格只删一个字素簇、绝不劈开多字节字符 —— 大缓冲区下也成立。
     *
     * ★ 旧实现每次按键解码整串找边界（32 KB 退格 14.2 ms）；改成局部扫描后这条
     *   判据守着"快路径没有顺手改错吸附口径"。
     */
    public function testDeleteBackwardOnLargeBufferStillRemovesOneCodePoint(): void
    {
        $text = \str_repeat('中文abc', 2000) . '中';
        $draft = new TextDraft($text);
        $draft->moveCaretToEnd();

        self::assertSame(TextChange::Text, $draft->deleteBackward());
        self::assertSame(\substr($text, 0, -3), $draft->text(), '删掉的必须是最后一个完整的“中”');
        self::assertSame(\strlen($text) - 3, $draft->caretOffset());
    }

    public function testMoveToSamePositionIsNone(): void
    {
        $draft = new TextDraft('abc');
        $draft->moveCaret(3);

        // ★ 同位置 ⇒ None（不重画、不通知）。报 Caret 会让每帧都标脏。
        self::assertSame(TextChange::None, $draft->moveCaret(3));
    }

    public function testSelectAllIsIdempotent(): void
    {
        $draft = new TextDraft('abc');
        $draft->selectAll();

        self::assertSame('abc', $draft->selectedText());
        self::assertSame(TextChange::None, $draft->selectAll());
    }

    /** 有选区时键入 ⇒ 整段替换（不是"在插入符处再插一段"） */
    public function testInsertReplacesSelection(): void
    {
        $draft = new TextDraft('abcd');
        $draft->moveCaret(0);
        $draft->extendSelectionTo(2);
        $draft->insert('XY');

        self::assertSame('XYcd', $draft->text());
        self::assertFalse($draft->hasSelection());
    }

    // ── 按词 / 段选（双击 / 三击的手感来源）────────────────────────────

    /**
     * 活动端落在**选区末尾**。
     *
     * ★ 这条不报"选了什么"，报的是"接下来按 Shift+→ 从哪走"：活动端若在词首，
     *   扩选会从词首往右重选，用户看到的是"选区缩回去再长出来"。
     */
    public function testSelectWordLeavesActiveEndAtSelectionEnd(): void
    {
        $draft = new TextDraft('hello world');
        $draft->moveCaret(7);

        self::assertSame(TextChange::Caret, $draft->selectWordAt(7));
        self::assertSame('world', $draft->selectedText());
        self::assertSame(11, $draft->caretOffset(), '插入符（活动端）在选区末尾');
    }

    /** 同一处再选一次 ⇒ `None`（不重画）；否则双击连击的每一下都会标脏 */
    public function testSelectWordIsIdempotent(): void
    {
        $draft = new TextDraft('hello world');
        $draft->selectWordAt(7);

        self::assertSame(TextChange::None, $draft->selectWordAt(7));
    }

    /** 段 = 整串（单行编辑器），与 `selectAll()` 同结果但走的是另一条路 */
    public function testSelectParagraphCoversWholeSingleLine(): void
    {
        $draft = new TextDraft('用户 1');
        $draft->selectParagraphAt(3);

        self::assertSame('用户 1', $draft->selectedText());
    }

    /**
     * `selectRange` 的两个端点都吸附到字符边界，且**顺序反了要换过来**。
     *
     * ★ 不换的话 `selectionStart() > selectionEnd()`：高亮宽度为负，画面上是
     *   "什么都没选中"，而 `selectedText()` 返回空串 —— 两处都不知道自己错了。
     */
    public function testSelectRangeSnapsAndOrdersEndpoints(): void
    {
        $draft = new TextDraft('中文abc');
        // 0..9 反向给；1 落在"中"的字节中间 ⇒ 吸附到 0
        $draft->selectRange(9, 1);

        self::assertSame('中文abc', $draft->selectedText());
        self::assertSame(0, $draft->selectionStart());
        self::assertSame(9, $draft->selectionEnd());
    }

    /**
     * ★ 空区间 = 折叠（等于只挪插入符），不报错：空文本里双击、双击在边界上
     *   都会走到这里。若这里抛异常，双击空白格会崩在真机上。
     */
    public function testSelectRangeOfEmptySpanCollapses(): void
    {
        $draft = new TextDraft('');
        $draft->selectWordAt(0);

        self::assertFalse($draft->hasSelection());
        self::assertSame(0, $draft->caretOffset());
    }
}
