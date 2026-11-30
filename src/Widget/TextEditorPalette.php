<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Rendering\Color;
use Drift\Rendering\ColorToken;

/**
 * 输入类控件的共用配色：选区高亮与两档描边反馈。
 *
 * ★ 三处（单行 / 多行 / 单元格内联）必须同色：换主题或调对比度只改这里。
 *
 * @internal
 */
final class TextEditorPalette
{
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
