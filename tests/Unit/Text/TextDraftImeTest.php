<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Text;

use Drift\Input\ImeEvent;
use Drift\Input\ImePhase;
use Drift\Input\TextKeymap;
use Drift\Text\TextChange;
use Drift\Text\TextDraft;
use PHPUnit\Framework\TestCase;

/**
 * `TextDraft` 的 IME 组字状态机：预编辑串进 buffer 但不进已提交值、不进撤销栈，
 * 提交合成一次普通输入，取消还原组字前快照。
 */
final class TextDraftImeTest extends TestCase
{
    public function testPreeditStagesTextWithoutChangingCommittedValue(): void
    {
        $draft = new TextDraft('ab');

        self::assertSame(TextChange::Compose, $draft->setComposing('ni'));
        self::assertTrue($draft->isComposing());
        self::assertSame('abni', $draft->text());
        self::assertSame('ab', $draft->committedText());
        self::assertSame('ni', $draft->preeditText());
        self::assertSame(2, $draft->composingStart());
        self::assertSame(4, $draft->composingEnd());
        self::assertSame(4, $draft->caretOffset());
        // 组字中按撤销 = 取消组字（不进历史栈）
        self::assertSame(TextChange::Compose, $draft->undo());
        self::assertSame('ab', $draft->text());
        self::assertNull($draft->undo(), '没有可撤的历史');
    }

    public function testPreeditUpdateReplacesRangeAndCaretSnaps(): void
    {
        $draft = new TextDraft('ab');
        $draft->setComposing('ni');

        // 同一组字区整段替换；caret 是组字串内的字节偏移
        self::assertSame(TextChange::Compose, $draft->setComposing('nihao', 3));
        self::assertSame('abnihao', $draft->text());
        self::assertSame(2, $draft->composingStart());
        self::assertSame(7, $draft->composingEnd());
        self::assertSame(5, $draft->caretOffset(), 'ab + nih');
        self::assertSame(TextChange::None, $draft->setComposing('nihao', 3), '同串同光标 ⇒ 无重画');

        // 多字节：caret 落在码位中间时吸附到字素边界（'你' 的起点 = 字节 2）
        self::assertSame(TextChange::Compose, $draft->setComposing('你', 2));
        self::assertSame('ab你', $draft->text());
        self::assertSame(2, $draft->caretOffset());
    }

    public function testPreviewReplacingSelectionRestoresOnCancel(): void
    {
        $draft = new TextDraft('hello');
        $draft->selectRange(1, 4);   // 选中 "ell"

        self::assertSame(TextChange::Compose, $draft->setComposing('ni'));
        self::assertSame('hnio', $draft->text());
        self::assertSame('h' . 'o', $draft->committedText());

        // 空 preedit = 取消：文本与选区都还原
        self::assertSame(TextChange::Compose, $draft->setComposing(''));
        self::assertSame('hello', $draft->text());
        self::assertTrue($draft->hasSelection());
        self::assertSame(1, $draft->selectionStart());
        self::assertSame(4, $draft->selectionEnd());
        self::assertFalse($draft->isComposing());
    }

    public function testCommitReplacesComposingWithFinalTextAsOneUndoStep(): void
    {
        $draft = new TextDraft('ab');
        $draft->setComposing('nihao', 3);

        self::assertSame(TextChange::Text, $draft->commitComposing('你好'));
        self::assertSame('ab你好', $draft->text());
        self::assertSame('ab你好', $draft->committedText());
        self::assertFalse($draft->isComposing());
        self::assertSame(8, $draft->caretOffset());

        self::assertSame(TextChange::Text, $draft->undo());
        self::assertSame('ab', $draft->text(), '撤销一步回到组字前（不是中间拼音）');
    }

    public function testCommitDefaultUsesPreeditAndReplacesSelection(): void
    {
        $draft = new TextDraft('hello');
        $draft->selectRange(1, 4);   // "ell"
        $draft->setComposing('ni');
        self::assertSame('hnio', $draft->text());

        self::assertSame(TextChange::Text, $draft->commitComposing());
        self::assertSame('hni' . 'o', $draft->text());
        self::assertFalse($draft->isComposing());
    }

    public function testCommitWithoutCompositionFallsBackToInsert(): void
    {
        $draft = new TextDraft('a');

        self::assertSame(TextChange::Text, $draft->commitComposing('b'));
        self::assertSame('ab', $draft->text());
        self::assertSame(TextChange::None, $draft->commitComposing(''));
    }

    public function testCancelledOrRejectedCommitStillRequestsRedraw(): void
    {
        $draft = new TextDraft('ab');
        $draft->setComposing('ni');
        self::assertSame(TextChange::Compose, $draft->commitComposing(''));
        self::assertSame('ab', $draft->text());

        $limited = new TextDraft('ab');
        $limited->limit(0);
        $limited->setComposing('ni');
        // 提交被长度上限拒掉 ⇒ 组字区间已消失，必须返回 Compose 让画面重画
        self::assertSame(TextChange::Compose, $limited->commitComposing('ni'));
        self::assertSame('ab', $limited->text());
        self::assertFalse($limited->isComposing());
    }

    public function testControlledSetTextKeepsCompositionOnlyWhenValueMatchesCommitted(): void
    {
        $draft = new TextDraft('ab');
        $draft->setComposing('ni');

        // 受控组件每帧回灌的是上次提交值（不含组字）⇒ 保留组字
        self::assertSame(TextChange::None, $draft->setText('ab'));
        self::assertTrue($draft->isComposing());
        self::assertSame('abni', $draft->text());

        // 外部换值 ⇒ 取消组字并采纳新值
        self::assertSame(TextChange::Text, $draft->setText('xyz'));
        self::assertFalse($draft->isComposing());
        self::assertSame('xyz', $draft->text());
        self::assertSame(3, $draft->caretOffset());
    }

    public function testNonImeEditActionCancelsCompositionFirst(): void
    {
        $draft = new TextDraft('ab');
        $draft->setComposing('ni');

        self::assertSame(TextChange::Caret, $draft->moveCaret(0));
        self::assertFalse($draft->isComposing());
        self::assertSame('ab', $draft->text());
        self::assertSame(0, $draft->caretOffset());

        $draft->moveCaret(2);
        $draft->setComposing('ni');
        $draft->deleteBackward();   // 取消组字后删掉一个真实字符
        self::assertSame('a', $draft->text());
        self::assertSame(1, $draft->caretOffset(), '取消组字后从原位删掉 b');
    }

    public function testUndoDuringCompositionCancelsInsteadOfPoppingHistory(): void
    {
        $draft = new TextDraft('ab');
        $draft->insert('c');
        $draft->setComposing('ni');

        self::assertSame(TextChange::Compose, $draft->undo());
        self::assertSame('abc', $draft->text());
        self::assertFalse($draft->isComposing());

        self::assertSame(TextChange::Text, $draft->undo());
        self::assertSame('ab', $draft->text());
    }

    public function testImeEventClampsOffsetsAndEncodesPhase(): void
    {
        $event = ImeEvent::preedit('abc', 99, 99);
        self::assertSame(ImePhase::Preedit, $event->phase);
        self::assertSame(3, $event->caret);
        self::assertSame(3, $event->selectionLength);
        self::assertTrue($event->isPreedit());

        $empty = ImeEvent::preedit('');
        self::assertSame('', $empty->text);
        self::assertSame(0, $empty->caret);

        $commit = ImeEvent::commit('你好');
        self::assertSame(ImePhase::Commit, $commit->phase);
        self::assertFalse($commit->isPreedit());
    }

    public function testKeymapApplyImeRoutesPreeditAndCommit(): void
    {
        $draft = new TextDraft('ab');

        self::assertSame(
            TextChange::Compose,
            TextKeymap::applyIme($draft, ImeEvent::preedit('ni', 2)),
        );
        self::assertSame('abni', $draft->text());

        self::assertSame(
            TextChange::Text,
            TextKeymap::applyIme($draft, ImeEvent::commit('你')),
        );
        self::assertSame('ab你', $draft->text());
    }

    public function testCommitAfterTypingIsItsOwnUndoStep(): void
    {
        $draft = new TextDraft('ab');
        $draft->insert('c');
        $draft->setComposing('ni');
        $draft->commitComposing('你');

        self::assertSame('abc你', $draft->text());
        self::assertSame(TextChange::Text, $draft->undo());
        self::assertSame('abc', $draft->text(), 'IME 提交不能和前一次普通输入合并');
    }

    public function testConsecutiveCommitsAreSeparateUndoSteps(): void
    {
        $draft = new TextDraft('ab');
        $draft->setComposing('ni');
        $draft->commitComposing('你');
        $draft->setComposing('hao');
        $draft->commitComposing('好');

        self::assertSame('ab你好', $draft->text());
        self::assertSame(TextChange::Text, $draft->undo());
        self::assertSame('ab你', $draft->text());
        self::assertSame(TextChange::Text, $draft->undo());
        self::assertSame('ab', $draft->text());
    }

    public function testCancelCompositionBreaksMerge(): void
    {
        $draft = new TextDraft('ab');
        $draft->insert('c');
        $draft->setComposing('ni');
        $draft->cancelComposing();
        $draft->insert('d');

        self::assertSame(TextChange::Text, $draft->undo());
        self::assertSame('abc', $draft->text(), '取消组字后新输入独立成一步');
    }
}
