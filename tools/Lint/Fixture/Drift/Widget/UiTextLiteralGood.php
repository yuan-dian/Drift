<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\Widget;

/**
 * 夹具：`ui-text-literal` 的不该响 —— 六件"看着像但不是"。
 *
 * ① `text()` 的缺省实参**就是**允许写中文的位置；② 变量实参判不了（可能已翻好）；
 * ③ 英文字面量不是"漏翻"的证据；④ 诊断文案不上屏，不归这条规则管；
 * ⑤ **位置是判据的一部分**：`Option::of(string $value)` 的第 1 参是值，不是文案；
 * ⑥ `of` 的前后缀只在第 2、3 参 —— 变量实参同样判不了。
 */
final class UiTextLiteralGood
{
    public function build(BuildContext $ctx, mixed $w, string $label, object $source): void
    {
        Text::make($ctx->text('comboBox.placeholder', '请选择'));
        $w->title($label);
        $w->placeholder('Select…');
        \Drift\Errors::report('日历翻页越界（诊断，不上屏）');
        Option::of('未选中');
        Text::of($source, $label, $label);
    }
}
