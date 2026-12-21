<?php
declare(strict_types=1);

namespace Drift\Input;

use Drift\Geometry\TextDirection;
use Drift\Text\TextChange;
use Drift\Text\TextDraft;

/**
 * 键位 → 文本动作（`TextIntent`）→ `TextDraft`。
 *
 * ★ 两层分开的理由：键位是平台事实（macOS 的 `⌘Backspace` 是删到行首，
 *   Win/Linux 的 `Ctrl+Backspace` 是删词），动作不是。`intentOf()` 只做映射，
 *   `applyIntent()` 只做执行 —— 平台差异集中在 `intentOf()` 的一处。
 * ★ 行级动作（`isLineScoped()`）要段落信息，`applyIntent()` 把它们降级成
 *   文档两端；多行框由 `TextAreaState` 先拦，单行框正好等价。
 * ★ 收口键（`Enter` / `Tab` / 上下移）不在这里：它们问的是"编辑怎么收场"，
 *   多行框与单行框答案不同，留在各自的 State。
 *
 * @api
 */
final class TextKeymap
{
    /**
     * 键位 → 动作。`null` = 不归文本编辑管（调用方继续找别的消费者）。
     *
     * ★ `$os` 只影响 `⌘Backspace` / `⌘Delete`：macOS 是行级删除，
     *   Win/Linux 的 `Ctrl+Backspace` 是删词 —— 同一个 chord，两个语义。
     */
    public static function intentOf(KeyChord $chord, ?OsFamily $os = null): ?TextIntent
    {
        $os ??= OsFamily::current();

        if ($os === OsFamily::Macos) {
            if ($chord->is(KeyChord::ctrl('Backspace'))) {
                return TextIntent::DeleteToLineStart;
            }
            if ($chord->is(KeyChord::ctrl('Delete'))) {
                return TextIntent::DeleteToLineEnd;
            }
        }

        // ── 撤销 / 重做 ────────────────────────────────────────────────
        if ($chord->is(KeyChord::ctrl('Z'))) {
            return TextIntent::Undo;
        }
        if ($chord->is(KeyChord::ctrl('Y'))
            || $chord->is(KeyChord::make('Z', ctrl: true, shift: true))) {
            return TextIntent::Redo;
        }

        // ── 删除 ────────────────────────────────────────────────────────
        if ($chord->is(KeyChord::backspace())) {
            return TextIntent::DeleteBackward;
        }
        if ($chord->is(KeyChord::ctrl('Backspace'))
            || $chord->is(KeyChord::alt('Backspace'))) {
            return TextIntent::DeleteWordBackward;
        }
        if ($chord->is(KeyChord::delete())) {
            return TextIntent::DeleteForward;
        }
        if ($chord->is(KeyChord::ctrl('Delete'))
            || $chord->is(KeyChord::alt('Delete'))) {
            return TextIntent::DeleteWordForward;
        }

        // ── 移动 ────────────────────────────────────────────────────────
        if ($chord->is(KeyChord::left())) {
            return TextIntent::MoveLeft;
        }
        if ($chord->is(KeyChord::right())) {
            return TextIntent::MoveRight;
        }
        if ($chord->is(KeyChord::ctrl('Left'))
            || $chord->is(KeyChord::alt('Left'))) {
            return TextIntent::MoveWordLeft;
        }
        if ($chord->is(KeyChord::ctrl('Right'))
            || $chord->is(KeyChord::alt('Right'))) {
            return TextIntent::MoveWordRight;
        }
        if ($chord->is(KeyChord::home())) {
            return TextIntent::MoveLineStart;
        }
        if ($chord->is(KeyChord::end())) {
            return TextIntent::MoveLineEnd;
        }
        if ($chord->is(KeyChord::ctrl('Home'))) {
            return TextIntent::MoveDocumentStart;
        }
        if ($chord->is(KeyChord::ctrl('End'))) {
            return TextIntent::MoveDocumentEnd;
        }

        // ── 扩选 ────────────────────────────────────────────────────────
        if ($chord->is(KeyChord::shift('Left'))) {
            return TextIntent::SelectLeft;
        }
        if ($chord->is(KeyChord::shift('Right'))) {
            return TextIntent::SelectRight;
        }
        if ($chord->is(KeyChord::make('Left', ctrl: true, shift: true))
            || $chord->is(KeyChord::make('Left', alt: true, shift: true))) {
            return TextIntent::SelectWordLeft;
        }
        if ($chord->is(KeyChord::make('Right', ctrl: true, shift: true))
            || $chord->is(KeyChord::make('Right', alt: true, shift: true))) {
            return TextIntent::SelectWordRight;
        }
        if ($chord->is(KeyChord::shift('Home'))) {
            return TextIntent::SelectLineStart;
        }
        if ($chord->is(KeyChord::shift('End'))) {
            return TextIntent::SelectLineEnd;
        }
        if ($chord->is(KeyChord::make('Home', ctrl: true, shift: true))) {
            return TextIntent::SelectDocumentStart;
        }
        if ($chord->is(KeyChord::make('End', ctrl: true, shift: true))) {
            return TextIntent::SelectDocumentEnd;
        }
        if ($chord->is(KeyChord::ctrl('A'))) {
            return TextIntent::SelectAll;
        }

        // ── macOS 的 ⌃（Emacs 风格）───────────────────────────────────
        return match (true) {
            $chord->is(KeyChord::control('F')) => TextIntent::MoveRight,
            $chord->is(KeyChord::control('B')) => TextIntent::MoveLeft,
            $chord->is(KeyChord::control('D')) => TextIntent::DeleteForward,
            $chord->is(KeyChord::control('H')) => TextIntent::DeleteBackward,
            $chord->is(KeyChord::control('A')) => TextIntent::MoveLineStart,
            $chord->is(KeyChord::control('E')) => TextIntent::MoveLineEnd,
            $chord->is(KeyChord::control('K')) => TextIntent::DeleteToLineEnd,
            default => null,
        };
    }

    /**
     * 执行非行级动作。行级动作（`isLineScoped()`）在这里**降级成文档两端**：
     * 单行框里"行首 = 文档首"，多行框在 `TextAreaState` 就被拦下，走不到这里。
     */
    public static function applyIntent(TextDraft $draft, TextIntent $intent): TextChange
    {
        return match ($intent) {
            TextIntent::Undo => $draft->undo() ?? TextChange::None,
            TextIntent::Redo => $draft->redo() ?? TextChange::None,
            TextIntent::DeleteBackward => $draft->deleteBackward(),
            TextIntent::DeleteForward => $draft->deleteForward(),
            TextIntent::DeleteWordBackward => $draft->deleteBackwardTo($draft->previousWordStart()),
            TextIntent::DeleteWordForward => $draft->deleteForwardTo($draft->nextWordEnd()),
            TextIntent::DeleteToLineStart => $draft->deleteBackwardTo(0),
            TextIntent::DeleteToLineEnd => $draft->deleteForwardTo(\strlen($draft->text())),
            TextIntent::MoveLeft => $draft->moveCaret($draft->previousBoundary()),
            TextIntent::MoveRight => $draft->moveCaret($draft->nextBoundary()),
            TextIntent::MoveWordLeft => $draft->moveCaret($draft->previousWordStart()),
            TextIntent::MoveWordRight => $draft->moveCaret($draft->nextWordStart()),
            TextIntent::MoveLineStart, TextIntent::MoveDocumentStart => $draft->moveCaret(0),
            TextIntent::MoveLineEnd, TextIntent::MoveDocumentEnd => $draft->moveCaretToEnd(),
            TextIntent::SelectLeft => $draft->extendSelectionTo($draft->previousBoundary()),
            TextIntent::SelectRight => $draft->extendSelectionTo($draft->nextBoundary()),
            TextIntent::SelectWordLeft => $draft->extendSelectionTo($draft->previousWordStart()),
            TextIntent::SelectWordRight => $draft->extendSelectionTo($draft->nextWordStart()),
            TextIntent::SelectLineStart, TextIntent::SelectDocumentStart
                => $draft->extendSelectionTo(0),
            TextIntent::SelectLineEnd, TextIntent::SelectDocumentEnd
                => $draft->extendSelectionTo(\strlen($draft->text())),
            TextIntent::SelectAll => $draft->selectAll(),
        };
    }

    /**
     * 便捷入口：动作键走 `intentOf` + `applyIntent`，文本键走 `insert`。
     *
     * @return TextChange|null `null` = 不是编辑键（调用方**不得**消费这次按键）
     */
    public static function apply(
        TextDraft $draft,
        KeyEvent $event,
        ?OsFamily $os = null,
        TextDirection $direction = TextDirection::Ltr,
    ): ?TextChange {
        $intent = self::intentOf($event->chord, $os);
        if ($intent !== null) {
            return self::applyIntent($draft, $intent->mirroredFor($direction));
        }

        if ($event->isText()) {
            return $draft->insert($event->text);
        }

        return null;
    }

    /**
     * IME 组字事件 → 草稿动作（与 `apply()` 并列的入口；不经键位表 / 加速键）。
     *
     * 预编辑串更新只重画不通知；提交走一次普通输入（进撤销栈、受长度与格式化约束）。
     */
    public static function applyIme(TextDraft $draft, ImeEvent $event): TextChange
    {
        if ($event->phase === ImePhase::Preedit) {
            return $draft->setComposing($event->text, $event->caret, $event->selectionLength);
        }

        return $draft->commitComposing($event->text);
    }
}
