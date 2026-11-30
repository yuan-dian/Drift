<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Geometry\EdgeInsets;
use Drift\Input\CursorShape;
use Drift\Layout\RenderBox;
use Drift\Layout\RenderTextArea;
use Drift\Rendering\BoxStyle;
use Drift\Rendering\Color;
use Drift\Rendering\ColorToken;
use Drift\Rendering\MetricToken;
use Drift\Text\TextRole;
use Drift\Text\TextStyle;

/**
 * `TextArea` 的盒（与 `TextFieldBox` 同形，多行的那一份）。
 *
 * ★ 只做一件事：把主题 token 解析成值交给 `RenderTextArea`；`Drift\Layout`
 *   不碰 Theme。
 *
 * ★ 与 `TextFieldBox` 只差样式 `maxLines(0)`、多行的 `minHeight` 和 `scrollOffset`
 *   —— "多行"没有渗进颜色 / 圆角 / 描边那些与行数无关的决定。
 *
 * ★ 走 `*Box` 而不是 `createRenderObjectFromState()`：`TextArea` 有子（label + 输入区），
 *   那个钩子只用于不产子的控件。
 *
 * @internal
 */
final class TextAreaBox extends RenderBoxWidget
{
    private function __construct(
        private readonly string $text,
        private readonly string $placeholder,
        private readonly ?int $caretOffset,
        private readonly int $selectionStart,
        private readonly int $selectionEnd,
        private readonly int $minLines,
        /** 固定框高（行数；`0` = 按内容长）—— `TextArea::lines()` */
        private readonly int $lines,
        private readonly float $scrollOffset,
        /** 滚动条淡出透明度（`ScrollBarFade` 的值，`build()` 每帧递） */
        private readonly float $barOpacity = 1.0,
        /**
         * 这一帧要把哪个偏移处的插入符滚进视口（`null` = 不跟随）。
         *
         * ★ 语义与"要不要跟随"的决定都属于 State；盒只负责在 layout 执行。
         *   见 `RenderTextArea` 构造参数的同名注。
         */
        private readonly ?int $revealCaret = null,
    ) {
        parent::__construct();
        $this->cursor(CursorShape::IBeam);
    }

    /** @internal 由 `TextAreaState::build()` 调 */
    public static function make(
        string $text,
        string $placeholder,
        ?int $caretOffset,
        int $selectionStart,
        int $selectionEnd,
        int $minLines,
        int $lines,
        float $scrollOffset,
        float $barOpacity = 1.0,
        ?int $revealCaret = null,
    ): self {
        return new self(
            $text,
            $placeholder,
            $caretOffset,
            $selectionStart,
            $selectionEnd,
            $minLines,
            $lines,
            $scrollOffset,
            $barOpacity,
            $revealCaret,
        );
    }

    public function text(): string
    {
        return $this->text;
    }

    public function placeholder(): string
    {
        return $this->placeholder;
    }

    public function caretOffset(): ?int
    {
        return $this->caretOffset;
    }

    public function selectionStart(): int
    {
        return $this->selectionStart;
    }

    public function selectionEnd(): int
    {
        return $this->selectionEnd;
    }

    public function minLines(): int
    {
        return $this->minLines;
    }

    public function scrollOffset(): float
    {
        return $this->scrollOffset;
    }

    public function createRenderObject(BuildContext $context): RenderBox
    {
        // token → 值只在这里合并一次；`maxLines(0)` = 不限行（按宽度折行 + 按 `\n` 硬断）。
        $style = TextStyle::of($context->textSize(TextRole::Body))->withMaxLines(0);

        $gap = $context->metric(MetricToken::Gap);
        $radius = $context->metric(MetricToken::Radius);
        $border = $context->metric(MetricToken::BorderWidth);

        $borderColor = $context->color(ColorToken::Border);
        $box = new BoxStyle(
            $context->color(ColorToken::Pane),
            $borderColor,
            $border,
            $radius,
        );

        $insets = EdgeInsets::symmetric($context->metric(MetricToken::Padding), $gap * 0.5);
        $lineHeight = $style->size * $style->lineHeight;
        // 固定框高含内边距（`RenderTextArea` 的 size 是整盒）
        $fixedHeight = $this->lines > 0
            ? $this->lines * $lineHeight + $insets->vertical()
            : 0.0;

        $textColor = $context->color(ColorToken::Text);
        $render = new RenderTextArea(
            $this->text,
            $style,
            $context->textColor(TextRole::Body),
            $this->placeholder,
            $context->textColor(TextRole::Caption),
            $box,
            $insets,
            $this->caretOffset,
            $textColor,
            $border,
            // 选区高亮用不透明混色：软/硬后端对半透明处理不一致。
            Color::lerp(
                $context->color(ColorToken::Accent),
                $context->color(ColorToken::Pane),
                0.72,
            ),
            $this->selectionStart,
            $this->selectionEnd,
            $context->metrics(),
            $this->minLines * $lineHeight,
            $fixedHeight,
            $this->scrollOffset,
            // 滚动条是纯视觉层，颜色走主题 `Muted`（与 `ScrollView` 同 token）。
            $context->color(ColorToken::Muted),
            $this->barOpacity,
            $this->revealCaret,
        );

        // 与 `TextFieldBox` 同一份两档反馈（边框朝文字色递进）。
        $render->setInteraction(
            Color::lerp($borderColor, $textColor, 0.28),
            Color::lerp($borderColor, $textColor, 0.50),
        );

        return $render;
    }
}
