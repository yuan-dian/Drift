<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Rendering\Color;
use Drift\Rendering\ColorToken;
use Drift\Text\TextRole;
use Drift\Geometry\TextDirection;
use Drift\Text\TextStyle;

/**
 * 输入类控件的共用外观：选区高亮、两档描边反馈、正文样式。
 *
 * ★ 三处（单行 / 多行 / 单元格内联）必须同色同字：换主题或调对比度只改这里。
 *
 * @internal
 */
final class TextEditorPalette
{
    /**
     * 正文样式 —— **唯一来源**：颜色进 `argb`（A160），行数由单行 / 多行决定。
     *
     * ★ 建盒与"建盒之前量插入符"（表格双击）必须用同一份：差一点字号，
     *   量出的宽度与排版就差一点 ⇒ 插入符落到相邻字符上。
     */
    public static function textStyle(BuildContext $context, bool $multiline): TextStyle
    {
        return TextStyle::of($context->textSize(TextRole::Body))
            ->withMaxLines($multiline ? 0 : 1)
            ->withArgb($context->textColor(TextRole::Body)->toArgb())
            ->withDirection($context->textDirection());
    }

    /** 选中色 = 强调色向画布色混 72%（不透明，软/硬后端一致） */
    public static function selection(BuildContext $context): Color
    {
        return Color::lerp(
            $context->color(ColorToken::Accent),
            $context->color(ColorToken::Pane),
            0.72,
        );
    }

    /** 悬停描边：向文字色递进 28% */
    public static function hoverBorder(Color $border, Color $text): Color
    {
        return Color::lerp($border, $text, 0.28);
    }

    /** 按下描边：向文字色递进 50% */
    public static function pressedBorder(Color $border, Color $text): Color
    {
        return Color::lerp($border, $text, 0.50);
    }
}
