<?php
declare(strict_types=1);

namespace Drift\Input;

use Drift\Text\TextChange;
use Drift\Text\TextDraft;

/**
 * 编辑键 → `TextDraft` 动作的**唯一**映射表（输入框与表格单元格共用）。
 *
 * ★ 为什么住 `Input` 而不是 `Text`：本表必须同时看见 `KeyEvent` 与 `TextDraft`，
 *   而 §4.3 不允许 `Text` 依赖 `Input`（`Rendering` 要 `Text`，会成环）。
 *   ⇒ 只能由 `Input` 向上看。这也正是"按键翻译"本来该在的层。
 *
 * ★ 返回 `null` = **这个键不归编辑管**，调用方继续找别的消费者。
 *   它与 `TextChange::None`（管了，但没改动）是两件事：合成一个 `bool` 会让
 *   "吞掉一个加速键"与"什么也没干"再也分不开。
 *
 * ★ 收口键（`Enter` / `Tab` / `Esc` / 上下移）**故意不在这里**：它们问的是
 *   "这次编辑怎么收场"，两个调用方答案不同 —— 输入框交给应用，表格是提交后下移。
 *
 * ★ 本表此前在 `TextFieldState::handleKey()` 与 `TableState::editKey()` 各写了一遍，
 *   且后者注释自认"编辑键**逐字同义**"。两处并存时，加一个键位要改两处，
 *   漏一处的表现是"输入框支持、表格不支持"且不报错。
 *
 * ★ 标 `@api` 不是为了"看起来完整"：第三方要写第三个可编辑控件（`TextArea` /
 *   树的重命名框），这里就是它该复用的入口。标 `@internal` 的实际后果是
 *   **下一个人再抄一遍** —— 那正是这条债的形成方式。
 *
 * @api
 */
final class TextKeymap
{
    /**
     * 把一次按键应用到草稿上。
     *
     * ★ 顺序有意义：`isText()` 必须在最后 —— 文本键的 chord 就是那个字符，
     *   放前面会把 `Esc` 之类永远挡在门外。
     *
     * @return TextChange|null `null` = 不是编辑键（调用方**不得**消费这次按键）
     */
    public static function apply(TextDraft $draft, KeyEvent $event): ?TextChange
    {
        $chord = $event->chord;

        // ── 撤销 / 重做 ──────────────────────────────────────────────────

        // ★ 栈空时返回 `TextChange::None` 而**不是** `null`。这个键归编辑管
        //   （焦点在输入框里按 `Ctrl+Z` 就是撤销输入），栈空只是"没得撤"。
        //   返回 `null` 会让它静默穿过编辑器落到应用的加速键上 —— 现象是
        //   "在输入框里按 `Ctrl+Z`，撤销的是表格里别的东西"，比"没反应"难查得多。
        if ($chord->is(KeyChord::ctrl('Z'))) {
            return $draft->undo() ?? TextChange::None;
        }

        // ★ 两种重做都要：Windows 上 `Ctrl+Y` 与 `Ctrl+Shift+Z` 都通行，
        //   GTK/macOS 主要用后者。`KeyChord::is()` 是**全字段比较** ⇒ 这两个
        //   与上面的 `Ctrl+Z` 不会互相误吞（`Ctrl+Shift+Z` 在 `Ctrl+Z` 不匹配）。
        if ($chord->is(KeyChord::ctrl('Y'))
            || $chord->is(KeyChord::make('Z', ctrl: true, shift: true))) {
            return $draft->redo() ?? TextChange::None;
        }

        // ── 删除 ────────────────────────────────────────────────────────

        if ($chord->is(KeyChord::backspace())) {
            return $draft->deleteBackward();
        }

        if ($chord->is(KeyChord::ctrl('Backspace'))) {
            return $draft->deleteBackwardTo($draft->previousWordStart());
        }

        if ($chord->is(KeyChord::delete())) {
            return $draft->deleteForward();
        }

        // ★ 按词删的两端**不对称**，这是故意的、也是三平台一致的形态：
        //   `Ctrl+Backspace` 删到上一个词**首**（不含词前空白），
        //   `Ctrl+Delete` 删到下一个词**尾**（含词后空白）。
        //   `hello |world` 上 Ctrl+Backspace 得到 `|world`，Ctrl+Delete 得到 `hello |`。
        //   若图对称让 Ctrl+Delete 也用 `nextWordStart()`，它只会删掉那个空格，
        //   用户看到的是"按了，但词还在"。
        if ($chord->is(KeyChord::ctrl('Delete'))) {
            return $draft->deleteForwardTo($draft->nextWordEnd());
        }

        // ── 移动插入符 ──────────────────────────────────────────────────

        if ($chord->is(KeyChord::left())) {
            return $draft->moveCaret($draft->previousBoundary());
        }

        if ($chord->is(KeyChord::right())) {
            return $draft->moveCaret($draft->nextBoundary());
        }

        if ($chord->is(KeyChord::home())) {
            return $draft->moveCaret(0);
        }

        if ($chord->is(KeyChord::end())) {
            return $draft->moveCaretToEnd();
        }

        // ★ 按词移动（`Ctrl+←/→`）与按词扩选（`Ctrl+Shift+←/→`）。
        //   缺了它们的现象不是"按了没反应"，而是按键**静默穿过**编辑器：
        //   `TextKeymap` 返回 null ⇒ 调用方继续找别的消费者 ⇒ 在某些应用里
        //   还会被当成加速键吃掉（例如 `Ctrl+←` 被当成"上一条"）。
        if ($chord->is(KeyChord::ctrl('Left'))) {
            return $draft->moveCaret($draft->previousWordStart());
        }

        if ($chord->is(KeyChord::ctrl('Right'))) {
            return $draft->moveCaret($draft->nextWordStart());
        }

        // ── 文档两端（含扩选版）─────────────────────────────────────────
        // 四条一起放，因为它们是同一族、将来也一起改（macOS 是 `⌘↑` / `⌘↓`）。
        // ★ 缺了它们的现象不是"按了没反应"：返回 `null` ⇒ 键静默穿过编辑器落到
        //   应用加速键上（与 `Ctrl+Z` 那条同族）。多行框还有第二道门 ——
        //   `TextAreaState::interceptKey()` 按**键名**匹配 `Home`/`End` 且不判修饰键，
        //   不加 `!$chord->ctrl` 的话这四条永远走不到。
        if ($chord->is(KeyChord::ctrl('Home'))) {
            return $draft->moveCaret(0);
        }

        if ($chord->is(KeyChord::ctrl('End'))) {
            return $draft->moveCaretToEnd();
        }

        if ($chord->is(KeyChord::make('Home', ctrl: true, shift: true))) {
            return $draft->extendSelectionTo(0);
        }

        if ($chord->is(KeyChord::make('End', ctrl: true, shift: true))) {
            return $draft->extendSelectionTo(\strlen($draft->text()));
        }

        // ── 选区 ────────────────────────────────────────────────────────

        if ($chord->is(KeyChord::ctrl('A'))) {
            return $draft->selectAll();
        }

        if ($chord->is(KeyChord::shift('Left'))) {
            return $draft->extendSelectionTo($draft->previousBoundary());
        }

        if ($chord->is(KeyChord::shift('Right'))) {
            return $draft->extendSelectionTo($draft->nextBoundary());
        }

        if ($chord->is(KeyChord::make('Left', ctrl: true, shift: true))) {
            return $draft->extendSelectionTo($draft->previousWordStart());
        }

        if ($chord->is(KeyChord::make('Right', ctrl: true, shift: true))) {
            return $draft->extendSelectionTo($draft->nextWordStart());
        }

        if ($chord->is(KeyChord::shift('Home'))) {
            return $draft->extendSelectionTo(0);
        }

        if ($chord->is(KeyChord::shift('End'))) {
            return $draft->extendSelectionTo(\strlen($draft->text()));
        }

        // ── 文本 ────────────────────────────────────────────────────────

        if ($event->isText()) {
            // 有选区 ⇒ `insert()` 内部走整段替换（见 `TextDraft::insert()`）
            return $draft->insert($event->text);
        }

        return null;
    }
}
