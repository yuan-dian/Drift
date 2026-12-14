<?php
declare(strict_types=1);

namespace Drift\Widget;

/**
 * 带标签的字段：标签在上、控件在中、提示行在下。
 *
 * ```php
 * Field::make(Select::make($cities)->value($id))
 *     ->label('城市')
 *     ->note('按拼音排序')
 *     ->error($errors['city'] ?? '');
 * ```
 *
 * ★ **为什么不是给每个输入控件各加 `label()`**：`TextField` / `TextArea` 有
 *   `label()`，`Select` / `ComboBox` / `DatePicker` 没有 —— 差异的根不是"漏了
 *   setter"，是**排版**这件事散在 `TextFieldState::build()` 里。把排版收进本类，
 *   所有控件（含应用自造的）一种写法，且不会随控件数量线性扩散。
 * ★ **不持值、不校验**：`error()` 只显示应用给的那句话（校验规则属业务状态）。
 *   这守住了"不做拥有值的 Form"那条边界 —— 本类连"这个字段有没有错"都不知道，
 *   它只知道"要不要把这句话画成红色"。
 * ★ `layout()` 是**唯一排版实现**：`TextFieldState` 与 `build()` 都调它。单子时
 *   原样返回控件（不套 `Column`）—— 没标签没提示的字段不该多一层 Element。
 *
 * @api
 */
final class Field extends StatelessWidget
{
    private Widget $control;
    private ?string $label = null;
    private string $note = '';
    private string $error = '';
    private ?string $counter = null;

    private function __construct(Widget $control)
    {
        $this->control = $control;

        parent::__construct();
    }

    public static function make(Widget $control): self
    {
        return new self($control);
    }

    /** 字段标签（画在控件上方） */
    public function label(string $text): static
    {
        $this->mutate();
        $this->label = $text;

        return $this;
    }

    /** 辅助说明；有 `error()` 时让位 */
    public function note(string $text): static
    {
        $this->mutate();
        $this->note = $text;

        return $this;
    }

    /** 错误消息（空串 = 无错误）。非空 ⇒ 提示行转红并抢占 `note()` 的位置 */
    public function error(string $message): static
    {
        $this->mutate();
        $this->error = $message;

        return $this;
    }

    /** 右端计数（如 `12/20`） */
    public function counter(string $text): static
    {
        $this->mutate();
        $this->counter = $text;

        return $this;
    }

    public function build(BuildContext $context): Widget
    {
        return self::layout($this->control, $this->label, $this->note, $this->error, $this->counter);
    }

    /**
     * 排版本身（`TextFieldState` 直接调，省掉一层 Element）。
     *
     * @param string $error 非空 ⇒ 提示行画成错误色并抢占 `$note` 的位置
     */
    public static function layout(
        Widget $control,
        ?string $label = null,
        string $note = '',
        string $error = '',
        ?string $counter = null,
    ): Widget {
        // 空串与 `null` 同义（不画）：四个文本参数保持同一条口径，
        //   免得 `label('')` / `counter('')` 画出占位的空 Text。
        $label = $label === '' ? null : $label;
        $counter = $counter === '' ? null : $counter;

        $children = [];

        if ($label !== null) {
            $children[] = Text::make($label)->caption();
        }

        $children[] = $control;

        // 同一块地只放一句话：错误抢占辅助文本的位置
        $invalid = $error !== '';
        $line = $invalid ? $error : $note;

        if ($line !== '' || $counter !== null) {
            $row = [];
            if ($line !== '') {
                $text = Text::make($line)->maxLines(1)->ellipsize();
                $row[] = Expanded::make($invalid ? $text->error() : $text->caption());
            } else {
                // 只有计数时把左侧推开，让计数贴右
                $row[] = Spacer::make();
            }

            if ($counter !== null) {
                $row[] = Text::make($counter)->caption();
            }

            $children[] = Row::make()->spacing(8.0)->children($row);
        }

        return \count($children) === 1 ? $control : Column::make()->spacing(4.0)->children($children);
    }
}
