<?php
declare(strict_types=1);

namespace Drift\Widget\Traits;

use Drift\Geometry\EdgeInsets;
use Drift\Layout\TextInputChrome;
use Drift\Rendering\BoxStyle;
use Drift\Rendering\ColorToken;
use Drift\Rendering\MetricToken;
use Drift\Text\TextRole;
use Drift\Text\TextStyle;
use Drift\Widget\BuildContext;
use Drift\Widget\TextEditorPalette;

/**
 * 输入类控件的**井外观**：单行 / 多行 / 格内编辑三个调用点共用一份解析。
 *
 * ★ 共用的是"取哪些 token、怎么组合"；差异只有行策略、出错描边、画不画井 ——
 *   走参数，不再各写一遍十二行前奏（每抄一遍就多一个漂移面）。
 * ★ 解析住 Widget 层：`Layout` 只吃解析好的值（两个输入盒的类注释是同一条）。
 */
trait ResolvesTextInputChrome
{
    /** 正文样式：唯一来源在 `TextEditorPalette`（建盒与量插入符必须同源） */
    protected function textInputStyle(BuildContext $context, bool $multiline): TextStyle
    {
        return TextEditorPalette::textStyle($context, $multiline);
    }

    /**
     * 井外观。
     *
     * @param bool $invalid 出错 ⇒ **只换描边色**：底与几何不动（盒还是同一个盒）
     * @param bool $boxed   false = 不画井、零内边距（格内编辑与静态格逐像素一致）
     * @param TextStyle|null $style 自带样式（格内编辑）；null ⇒ 按 `$multiline` 派生
     */
    protected function textInputChrome(
        BuildContext $context,
        bool $multiline = false,
        bool $invalid = false,
        bool $boxed = true,
        ?TextStyle $style = null,
    ): TextInputChrome {
        $border = $context->metric(MetricToken::BorderWidth);
        $borderColor = $invalid ? $context->color(ColorToken::Danger) : $context->color(ColorToken::Border);

        // 输入"井"：底用画布色、描边用边框色 —— 凹的观感，与按钮的凸区分。
        $box = $boxed
            ? new BoxStyle(
                $context->color(ColorToken::Pane),
                $borderColor,
                $border,
                $context->metric(MetricToken::Radius),
            )
            : BoxStyle::none();

        $insets = $boxed
            ? EdgeInsets::symmetric($context->metric(MetricToken::Padding), $context->metric(MetricToken::Gap) * 0.5)
            : EdgeInsets::zero();

        return new TextInputChrome(
            $style ?? $this->textInputStyle($context, $multiline),
            $box,
            $insets,
            $context->textColor(TextRole::Caption),   // 占位符 = 弱化色
            $context->color(ColorToken::Text),
            $border,                                   // 与井描边同宽，换主题一起变
            TextEditorPalette::selection($context),
            $borderColor,
        );
    }
}
