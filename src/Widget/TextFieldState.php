<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Errors;
use Drift\Geometry\Rect;
use Drift\Input\KeyChord;
use Drift\Input\KeyEvent;
use Drift\Layout\RenderBox;
use Drift\Layout\RenderTextField;
use Drift\Text\Utf8;

/**
 * `TextField` 的纯 UI 态。
 *
 * ★ 编辑缓冲在 `State` 而非 Store：草稿与插入符必须跨 build 活、且只影响这棵子树；
 *   落库是 `onChanged` 之后调用方的事。
 * ★ 字节数学在 `TextDraft`（与表格单元格编辑共用），焦点 / 通知 / 重画在
 *   `EditableTextState`（与 `TextAreaState` 共用）；本类只剩单行特有的三件事：
 *   `build()` 出哪个盒、`caretRect()` 从哪个盒取、`Enter` 算提交。
 * ★ `FocusManager` 落焦调 `beginEditing()`、走开调 `endEditing()`，
 *   按键经 `handleKey()` 翻译成编辑动作。
 *
 * @api
 */
final class TextFieldState extends EditableTextState
{
    #[\Override]
    protected function controlledValue(): string
    {
        return $this->field()->valueText();
    }

    #[\Override]
    protected function adoptValue(Widget $widget): void
    {
        if (!$widget instanceof TextField) {
            return;
        }

        // 同值不动由 `TextDraft::setText()` 保证：否则每帧重传同一个值
        // 都会把插入符打回末尾。
        $this->draft()->setText($widget->valueText());
    }

    #[\Override]
    protected function notifyChanged(string $text): void
    {
        $handler = $this->field()->changedHandler();
        if ($handler !== null) {
            $handler($text);
        }
    }

    /** ★ 没接 `onSubmitted()` ⇒ 不吞 `Enter`：`activateFocused()` 的浮层开关还等着它。 */
    #[\Override]
    protected function interceptKey(KeyEvent $event): bool
    {
        if (!$event->chord->is(KeyChord::enter())) {
            return false;
        }

        $handler = $this->field()->submittedHandler();
        if ($handler === null) {
            return false;
        }

        $handler($this->text());

        return true;
    }

    /**
     * 插入符矩形（**窗口逻辑坐标**）。
     *
     * ★ IME 定位候选窗的几何来源；绝对原点由 `windowRect()` 加，坐标契约归 `EditableText`。
     * ★ 读的是"最近一次 build 出来的盒"：编辑方法只标脏，重建发生在帧末 ⇒
     *   平台侧要在帧时读，别在事件处理中途读。
     *
     * @return Rect|null `null` = 还没挂载出盒，或本字段没有渲染盒
     */
    #[\Override]
    public function caretRect(): ?Rect
    {
        // 必须穿过包装层找 `RenderTextField`：有 label 时外层是 `Column`，
        // 用 `effectiveBox()` 会拿到 Column 的盒 ⇒ 候选框偏一个 label 高。
        $box = $this->element()?->findBox(
            static fn(RenderBox $candidate): bool => $candidate instanceof RenderTextField,
        );

        /** @var RenderTextField|null $box */
        return $box === null ? null : $this->windowRect($box, $box->caretRect());
    }

    public function build(BuildContext $ctx): Widget
    {
        $this->textDirection = $ctx->textDirection();
        $field = $this->field();

        $error = $field->errorText();
        $invalid = $error !== '';

        $box = TextFieldBox::make(
            $this->text(),
            $field->placeholderText(),
            $this->isEditing() ? $this->caretOffset() : null,
            // 选区恒给（相等即"无选区"）；焦点走开时 endEditing() 已清掉
            $this->selectionStart(),
            $this->selectionEnd(),
            $invalid,
            $field->obscureValue(),
            $this->draft()->composingStart(),
            $this->draft()->composingEnd(),
        );

        // 标签 / 提示行 / 计数的排版唯一来源是 `Field::layout()` —— 这里只备料。
        $max = $field->maxLengthValue();
        $counter = $max === null ? null : Utf8::length($this->text()) . '/' . $max;

        return Field::layout($box, $field->labelText(), $field->helperText(), $error, $counter);
    }

    #[\Override]
    protected function maxLength(): ?int
    {
        return $this->field()->maxLengthValue();
    }

    #[\Override]
    protected function inputFormatters(): array
    {
        return $this->field()->formatters();
    }

    private function field(): TextField
    {
        $widget = $this->widget();
        if (!$widget instanceof TextField) {
            // 框架不变量：StatefulElement 按 get_class 配对，配错不可能发生
            Errors::report('TextFieldState 只能配 TextField（框架内部不变量被破坏）');
        }

        /** @var TextField $widget */
        return $widget;
    }
}
