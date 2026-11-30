<?php
declare(strict_types=1);

namespace Drift\Widget\Table;

use Drift\Geometry\Rect;
use Drift\Input\KeyChord;
use Drift\Input\KeyEvent;
use Drift\Input\TextKeymap;
use Drift\Layout\RenderBox;
use Drift\Layout\RenderTable;
use Drift\Layout\RenderTextField;
use Drift\Text\TextChange;
use Drift\Text\TextDraft;
use Drift\Widget\Element;
use Drift\Widget\InlineEditorBox;

/**
 * `TableState` 的编辑面：单元格编辑会话 + `EditableText`。
 *
 * 控件只算"改成了什么"并交出去，写库由应用做。会话住 State（无外部读写者）。
 * 不放 `TextField`：它随虚拟化行回收，且 IME 靠
 * `focusedState() instanceof EditableText && isEditing()` 门控（`caretRect()`
 * 定位候选窗）。两边共用 `TextDraft`。
 *
 * ★ 宿主契约（都在 `TableState` 上，同一类展开后的私有访问）：字段 `$editingRef`
 *   / `$draft` / `$draftOrigin` / `$textDragging` / `$revealScrollInFlight` / `$focusedRow` /
 *   `$focusedCol`，方法 `view()` / `keyIndex()` / `columnIndexOf()` /
 *   `pointerCaretOffset()` / `moveFocusTo()` / `revealFocus()`（`element()` /
 *   `markDirty()` / `setState()` 来自 `State`）。单宿主 trait 不设 abstract
 *   钩子 —— 那只会把同一份签名抄两遍。
 */
trait TableStateEdit
{
    /**
     * 正在编辑的格（**下标**；没在编辑 / 那一格已不存在 ⇒ `null`）。对外报下标、内部存 key。
     *
     * @return array{row: int, col: int}|null
     */
    public function editingCell(): ?array
    {
        if ($this->editingRef === null) {
            return null;
        }

        $row = $this->keyIndex($this->editingRef['row']);
        $col = $this->columnIndexOf($this->editingRef['col']);
        if ($row === null || $col === null) {
            return null;
        }

        return ['row' => $row, 'col' => $col];
    }

    /** 在编辑中（`EditableText` 的门控；`Application` 的剪贴板环靠它） */
    public function isEditing(): bool
    {
        return $this->editingRef !== null;
    }

    /**
     * 进入编辑（键盘：`Enter` / `F2`；指针：双击）。返回 `false` = 这一格不能编辑 ⇒ **键不吃**。
     *
     * @param float|null $caretX 指针的内容坐标 x（`null` = 键盘进入 ⇒ 插入符落末尾）。
     *                           指针进编辑必须"点在哪字之间就落哪儿"。
     */
    private function beginEdit(int $row, int $col, ?float $caretX = null): bool
    {
        // 已有会话 ⇒ 先收口：同一行的另一格被双击时，旧草稿不能悄悄丢掉。
        if ($this->editingRef !== null) {
            $this->commitEditing();
        }

        $view = $this->view();
        $rows = $view->rowList();
        $columns = $view->columnList();

        if (!isset($rows[$row], $columns[$col])) {
            return false;
        }

        $column = $columns[$col];
        if (!$column->isEditable()) {
            return false;
        }

        $keyOf = $view->keyMapper();
        if ($keyOf === null) {
            // `build()` 已经为"没配 keyOf"响亮失败过，这里只是不崩
            return false;
        }

        // 起始文本与静态渲染同源（同一个 `textOf()`）⇒ 进入编辑的瞬间文字不跳。
        $seed = $column->editableText($rows[$row], $row);
        $rowKey = $keyOf($rows[$row]);
        $columnKey = $column->keyName();
        $caret = $caretX === null ? null : $this->pointerCaretOffset($column, $seed, $col, $caretX);

        $this->setState(function () use ($seed, $rowKey, $columnKey, $caret): void {
            $this->draft = new TextDraft($seed);
            $this->draftOrigin = $seed;

            if ($caret !== null) {
                $this->draft->moveCaret($caret);
            }

            $this->editingRef = ['row' => $rowKey, 'col' => $columnKey];
        });

        // 编辑格可能在视口外（键盘把光标移到这里之后又滚走了）
        $this->revealFocus();

        return true;
    }

    /**
     * 提交：**值真的变了才回调**，然后无条件结束会话。
     *
     * 先清会话再回调（应用在回调里重建表看到的是干净状态）；不夹取不校验（应用侧知识）。
     */
    private function commitEditing(): void
    {
        $ref = $this->editingRef;
        $draft = $this->draft;

        if ($ref === null || $draft === null) {
            return;
        }

        $value = $draft->text();
        $changed = $value !== $this->draftOrigin;

        $this->editingRef = null;
        $this->draft = null;
        $this->draftOrigin = '';
        $this->textDragging = false;

        $this->markDirty();

        if (!$changed) {
            return;   // 没改 ⇒ 不回调（G2：宁可少报，不可错报）
        }

        $handler = $this->view()->cellEditHandler();
        if ($handler !== null) {
            $handler($ref['row'], $ref['col'], $value);
        }
    }

    /** 取消：丢弃草稿，不回调（`Esc`） */
    private function cancelEditing(): void
    {
        if ($this->editingRef === null) {
            return;
        }

        $this->editingRef = null;
        $this->draft = null;
        $this->draftOrigin = '';
        $this->textDragging = false;

        $this->markDirty();
    }

    /** 草稿变了 ⇒ 只重画（草稿不是应用数据，提交时才通知） */
    private function settleDraft(TextChange $change): void
    {
        if ($change === TextChange::None) {
            return;
        }

        $this->markDirty();
    }

    /** 用户滚动 ⇒ 提交编辑（框架自己的 `ensureVisible()` 不算，见字段注释） */
    private function commitIfUserScrolled(): void
    {
        if ($this->revealScrollInFlight || $this->editingRef === null) {
            return;
        }

        $this->commitEditing();
    }

    /**
     * 编辑中的键位（**只在这一格可编辑时才有机会跑到**）。
     *
     * 字符 / 退格 / 方向 / Home / End / Shift+方向 / Ctrl+A 走 `TextKeymap`（与 `TextField`
     * 同一张表）；表格特有的收口只剩：Enter / ↑ / ↓ / F2 **提交**，Esc **取消**。
     */
    private function editKey(KeyEvent $event): bool
    {
        $draft = $this->draft;
        if ($draft === null) {
            return false;
        }

        $chord = $event->chord;

        if ($chord->is(KeyChord::escape())) {
            $this->cancelEditing();

            return true;
        }

        // ★ 提交 + 下移（Excel 的"回车往下走"）：连打几十行时手不用回键盘上半区。
        //   `F2` 只提交不移动 —— 它本来就是"进出编辑"的开关键。
        if ($chord->is(KeyChord::enter())) {
            $this->commitEditing();
            $this->moveFocusTo($this->focusedRow + 1, $this->focusedCol);

            return true;
        }

        if ($chord->is(KeyChord::f(2))) {
            $this->commitEditing();

            return true;
        }

        if ($chord->is(KeyChord::up())) {
            $this->commitEditing();
            $this->moveFocusTo($this->focusedRow - 1, $this->focusedCol);

            return true;
        }

        if ($chord->is(KeyChord::down())) {
            $this->commitEditing();
            $this->moveFocusTo($this->focusedRow + 1, $this->focusedCol);

            return true;
        }

        $change = TextKeymap::apply($draft, $event);

        if ($change !== null) {
            $this->settleDraft($change);

            return true;
        }

        return false;   // 其余（含加速键）放行 —— 编辑中也要能按 Ctrl+S
    }

    /**
     * 插入符矩形（表盒内容坐标；`null` = 不在编辑 / 还没出盒）。
     * 只给几何，不给屏幕位置。要跨一层：插入符在编辑盒里，而 `TextEditingBridge`
     * 加的是表盒原点 ⇒ 先减掉编辑盒原点。
     */
    public function caretRect(): ?Rect
    {
        if ($this->draft === null) {
            return null;
        }

        $element = $this->element();
        if ($element === null) {
            return null;
        }

        /** @var RenderTable|null $tableBox */
        $tableBox = $element->effectiveBoxOf(RenderTable::class);
        if ($tableBox === null) {
            return null;
        }

        // ★ 按**编辑盒的 Widget** 找，不按"第一个 `RenderTextField`"：应用完全可以
        //   在别的列用 `cell()` 放一个输入框，那时"第一个"是别人的盒 ⇒ IME 候选窗
        //   贴到另一格（画面错位、不报错、只有真机能看出来）。
        $editor = $element->findElement(
            static fn(Element $candidate): bool => $candidate->widget() instanceof InlineEditorBox,
        );
        /** @var RenderTextField|null $editorBox */
        $editorBox = $editor?->effectiveBoxOf(RenderTextField::class);
        if ($editorBox === null) {
            return null;   // 编辑行被滚出窗口 / 还没 build 出盒
        }

        $local = $editorBox->caretRect();
        [$tableX, $tableY] = RenderBox::absoluteOrigin($tableBox);
        [$editorX, $editorY] = RenderBox::absoluteOrigin($editorBox);

        return new Rect(
            $editorX - $tableX - $tableBox->contentOriginX() + $local->left,
            $editorY - $tableY - $tableBox->contentOriginY() + $local->top,
            $local->width,
            $local->height,
        );
    }

    /**
     * `EditableText` 的按键入口。
     * 常规路径走不到：`Table` 声明了 `keyboard()`，`dispatchKey()` 先问它；
     * `handleFocusKey()` 已转给 `editKey()`。实现它是接口要求，也是不声明
     * `keyboard()` 时的兜底。
     */
    public function handleKey(KeyEvent $event): bool
    {
        return $this->editKey($event);
    }

    public function moveCaret(int $offset): void
    {
        $draft = $this->draft;
        if ($draft !== null) {
            $this->settleDraft($draft->moveCaret($offset));
        }
    }

    public function extendSelectionTo(int $offset): void
    {
        $draft = $this->draft;
        if ($draft !== null) {
            $this->settleDraft($draft->extendSelectionTo($offset));
        }
    }

    /**
     * 选中 `$offset` 所在的词（接口要求）。
     * 指针多击走 `selectInEditingDraft()`，算完偏移后调的正是本方法（一份实现）。
     * 留在公开面供 IME 等按偏移选单位的调用方使用，不必再学格子几何。
     */
    public function selectWordAt(int $offset): void
    {
        $draft = $this->draft;
        if ($draft !== null) {
            $this->settleDraft($draft->selectWordAt($offset));
        }
    }

    /** 选中 `$offset` 所在的段（接口要求；表格里的"段"是单元格文本按 `\n` 切的一段） */
    public function selectParagraphAt(int $offset): void
    {
        $draft = $this->draft;
        if ($draft !== null) {
            $this->settleDraft($draft->selectParagraphAt($offset));
        }
    }

    public function hasSelection(): bool
    {
        return $this->draft?->hasSelection() ?? false;
    }

    public function selectedText(): string
    {
        return $this->draft?->selectedText() ?? '';
    }

    public function replaceSelection(string $text): void
    {
        $draft = $this->draft;
        if ($draft !== null) {
            $this->settleDraft($draft->replaceSelection($text));
        }
    }

    public function deleteSelection(): void
    {
        $draft = $this->draft;
        if ($draft !== null) {
            $this->settleDraft($draft->deleteSelection());
        }
    }
}
