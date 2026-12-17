<?php
declare(strict_types=1);

namespace Drift\Widget\Interaction;

/**
 * **可粘贴面**的 State：焦点在它身上、又没在编辑时，`Ctrl+V` 的纯文本归它（A102）。
 *
 * ★ 为什么不并进 `EditableText`：两者在文本控件上重合（在编辑 ⇒ 拥有剪贴板），
 *   在网格上不重合 —— 表格有选区、能复制，却大多数时候没在编辑任何单元格。
 *   用 `isEditing()` 当剪贴板门控，`Ctrl+V` 会静默落空：环放行、键表里没有 V、
 *   落到加速键，没有任何东西变红。
 * ★ 只收 V 不收 C/X：复制在 `Table` 已由 `onCopy()` 交付给应用，路径不同，
 *   不需要为"统一"而多一个接口方法（A102 的失效条件里写了什么时候才泛化）。
 *
 * @api
 */
interface PasteTarget
{
    /**
     * 收一段纯文本（TSV 由调用方拼，本接口不认识结构）。
     *
     * ★ 返回 `false` = 这一环没吃，**不改任何状态**（没有接收者 / 没有落点），
     *   调用方原样继续往加速键走 —— 同 `EditableText::handleKey()` 的纪律。
     */
    public function pasteText(string $text): bool;
}
