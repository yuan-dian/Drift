<?php
declare(strict_types=1);

namespace Drift\Layout;

use Drift\Geometry\EdgeInsets;
use Drift\Rendering\BoxStyle;
use Drift\Rendering\Color;
use Drift\Text\TextStyle;

/**
 * 输入盒的**解析后外观**：井（底 / 边 / 圆角）、内边距、文本样式、插入符与选区色。
 *
 * ★ 两个输入盒曾并列 14 个位置参数，其中 4 个 `Color`、3 个 `int`、2 个 `float` ——
 *   传错位不报错，只表现为"插入符看不见""描边串成选中色"。外观收成一份值对象后，
 *   错位变成类型不匹配。
 * ★ 只收外观：文本、插入符偏移、选区、度量器、滚动偏移是内容与运行时量，每帧都可能变；
 *   外观只在换主题 / 换状态时变。
 *
 * @internal 只给输入类控件与两个输入盒
 */
final class TextInputChrome
{
    public function __construct(
        public readonly TextStyle $style,
        public readonly BoxStyle $box,
        public readonly EdgeInsets $insets,
        public readonly Color $placeholderColor,
        /** 插入符色；也是交互反馈递进的**目标色**（两者同取正文色） */
        public readonly Color $caretColor,
        /** 插入符宽（恒 > 0：0 宽在画面里等于没有插入符，且不报错；与井描边同 token） */
        public readonly float $caretWidth,
        public readonly Color $selectionColor,
        /**
         * 交互反馈的**起点色**。有井时与 `box->borderColor` 同源；`boxed=false` 时
         * `box` 是 `BoxStyle::none()`（无描边），这里仍是 Border 色 —— 反馈不随井消失。
         */
        public readonly Color $borderColor,
    ) {
    }

    /** 行高 = 字号 × 行距：由样式推出、与内容无关 ⇒ 空盒也有高度，不塌成 0 */
    public function lineHeight(): float
    {
        return $this->style->size * $this->style->lineHeight;
    }
}
