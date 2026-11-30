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
     * 插入符矩形（盒内坐标）。
     *
     * ★ IME 定位候选窗的几何来源；窗口坐标要沿父链累积平移，属平台层。
     * ★ 读的是"最近一次 build 出来的盒"：编辑方法只标脏，重建发生在帧末 ⇒
     *   平台侧要在帧时读，别在事件处理中途读。
     *
     * @return Rect|null `null` = 还没挂载出盒，或本字段没有渲染盒
     */
    #[\Override]
    public function caretRect(): ?Rect
    {
        // 必须穿过包装层找 `RenderTextField`：有 label 时外层是 `Column`，
        // 用 `effectiveBox()` 判类型会得到 null ⇒ 候选框贴屏幕左上角。
        $box = $this->element()?->findBox(
            static fn(RenderBox $candidate): bool => $candidate instanceof RenderTextField,
        );

        return $box?->caretRect();
    }

    public function build(BuildContext $ctx): Widget
    {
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
        );

        $kids = [];
        $label = $field->labelText();
        if ($label !== null) {
            // 标签在字段上方：`Column` 负责间距，`Text` 负责排版 —— 字段盒不必
            // 知道"标签"这件事（它只管"一个输入井"）。
            $kids[] = Text::make($label)->caption();
        }
        $kids[] = $box;

        // 提示行：错误抢占辅助文本的位置（同一块地只放一句话）；计数恒在右端。
        $note = $invalid ? $error : $field->helperText();
        $max = $field->maxLengthValue();
        $counter = $max === null ? null : Utf8::length($this->text()) . '/' . $max;

        if ($note !== '' || $counter !== null) {
            $line = [];
            if ($note !== '') {
                $text = Text::make($note)->maxLines(1)->ellipsize();
                $line[] = Expanded::make($invalid ? $text->error() : $text->caption());
            } else {
                $line[] = Spacer::make();
            }
            if ($counter !== null) {
                $line[] = Text::make($counter)->caption();
            }
            $kids[] = Row::make()->spacing(8.0)->children($line);
        }

        return \count($kids) === 1 ? $box : Column::make()->spacing(4.0)->children($kids);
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
