<?php
declare(strict_types=1);

namespace Drift\Input;

use Drift\Geometry\TextDirection;

/**
 * 文本编辑的**动作**（平台无关）。
 *
 * ★ 存在的理由：键位是平台事实，动作不是。`⌘Backspace`（macOS）与
 *   `Ctrl+Backspace`（Win/Linux）落到同一个「删到行首 / 删词」语义之前，
 *   必须先有一个不受键位形状影响的名字。键位表见 `TextKeymap::intentOf()`。
 * ★ `isLineScoped()` 是分层的唯一判据：行级动作要段落信息，只有
 *   `TextAreaState` 能执行；其余由 `TextKeymap::applyIntent()` 落到 `TextDraft`。
 *
 * @api
 */
enum TextIntent
{
    case Undo;
    case Redo;

    case DeleteBackward;
    case DeleteForward;
    case DeleteWordBackward;
    case DeleteWordForward;
    case DeleteToLineStart;
    case DeleteToLineEnd;

    case MoveLeft;
    case MoveRight;
    case MoveWordLeft;
    case MoveWordRight;
    case MoveLineStart;
    case MoveLineEnd;
    case MoveDocumentStart;
    case MoveDocumentEnd;

    case SelectLeft;
    case SelectRight;
    case SelectWordLeft;
    case SelectWordRight;
    case SelectLineStart;
    case SelectLineEnd;
    case SelectDocumentStart;
    case SelectDocumentEnd;
    case SelectAll;

    /** RTL 下左右方向键语义互换（视觉方向不变） */
    public function mirroredFor(TextDirection $direction): self
    {
        if ($direction === TextDirection::Ltr) {
            return $this;
        }

        return match ($this) {
            self::MoveLeft => self::MoveRight,
            self::MoveRight => self::MoveLeft,
            self::MoveWordLeft => self::MoveWordRight,
            self::MoveWordRight => self::MoveWordLeft,
            self::SelectLeft => self::SelectRight,
            self::SelectRight => self::SelectLeft,
            self::SelectWordLeft => self::SelectWordRight,
            self::SelectWordRight => self::SelectWordLeft,
            default => $this,
        };
    }

    /** 需要段落信息（行首/行尾/行级删除）⇒ 由 `TextAreaState` 执行 */
    public function isLineScoped(): bool
    {
        return match ($this) {
            self::MoveLineStart, self::MoveLineEnd,
            self::SelectLineStart, self::SelectLineEnd,
            self::DeleteToLineStart, self::DeleteToLineEnd => true,
            default => false,
        };
    }
}
