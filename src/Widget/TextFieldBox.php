<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Geometry\EdgeInsets;
use Drift\Geometry\Scale;
use Drift\Input\CursorShape;
use Drift\Layout\RenderBox;
use Drift\Layout\RenderTextField;
use Drift\Rendering\BoxStyle;
use Drift\Rendering\Color;
use Drift\Rendering\ColorToken;
use Drift\Rendering\MetricToken;
use Drift\Text\TextRole;
use Drift\Text\TextStyle;

/**
 * `TextField` 的盒。
 *
 * ★ 有态 + 有盒 + **有子**才需要它：`createRenderObjectFromState()` 的钩子
 *   只适用于无子的叶子，套到有子的 `TextField`（label + 输入框）会静默丢子层。
 * ★ 只做一件事：把主题 token 解析成值交给 `RenderTextField`，Layout 不碰 Theme。
 *
 * @internal 应用不直接用它；公共面在 `TextField` / `TextFieldState`
 */
final class TextFieldBox extends RenderBoxWidget
{
    private function __construct(
        private readonly string $text,
        private readonly string $placeholder,
        private readonly ?int $caretOffset,
        private readonly int $selectionStart,
        private readonly int $selectionEnd,
        private readonly bool $invalid,
        private readonly bool $obscure = false,
    ) {
        parent::__construct();
        // IBeam 声明在这里而非 `TextField`：`Element::syncBox()` 只把光标
        // 落在自己产盒的 Widget 上，`StatefulWidget` 那边的声明静默无效。
        $this->cursor(CursorShape::IBeam);
    }

    /** @internal 由 `TextFieldState::build()` 调 */
    public static function make(
        string $text,
        string $placeholder,
        ?int $caretOffset,
        int $selectionStart,
        int $selectionEnd,
        bool $invalid = false,
        bool $obscure = false,
    ): self {
        return new self($text, $placeholder, $caretOffset, $selectionStart, $selectionEnd, $invalid, $obscure);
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

    public function createRenderObject(BuildContext $context): RenderBox
    {
        // token → 值只在这里合并一次；`maxLines(1)` 由这里保证
        // （`RenderTextField` 的插入符几何依赖它）。
        $style = TextStyle::of($context->textSize(TextRole::Body))->withMaxLines(1);

        $gap = $context->metric(MetricToken::Gap);
        $radius = $context->metric(MetricToken::Radius);
        $border = $context->metric(MetricToken::BorderWidth);

        // 输入"井"：底色用画布色、描边用边框色（与 Button::Default 的 Chrome 底区分开
        // —— 输入区应当是"凹"的观感，按钮是"凸"的）。出错只换描边色，底与几何不动。
        $borderColor = $this->invalid
            ? $context->color(ColorToken::Danger)
            : $context->color(ColorToken::Border);
        $box = new BoxStyle(
            $context->color(ColorToken::Pane),
            $borderColor,
            $border,
            $radius,
        );

        $textColor = $context->color(ColorToken::Text);
        $render = new RenderTextField(
            $this->text,
            $style,
            $context->textColor(TextRole::Body),
            $this->placeholder,
            $context->textColor(TextRole::Caption),   // 占位符 = 弱化色
            $box,
            EdgeInsets::symmetric($context->metric(MetricToken::Padding), $gap * 0.5),
            $this->caretOffset,
            $textColor,
            $border,
            // 选区高亮：强调色向画布色混 72%（不透明混色，不用 alpha ——
            // 软/硬两个后端对半透明处理不一致）；主题换表自动跟随。
            Color::lerp(
                $context->color(ColorToken::Accent),
                $context->color(ColorToken::Pane),
                0.72,
            ),
            $this->selectionStart,
            $this->selectionEnd,
            $context->metrics(),
            new Scale(1.0),
            $this->obscure,
        );

        // 反馈 = 边框朝文字色递进两档（亮主题变深、暗主题变亮，方向由主题自己给）。
        // 不叠主题 Hover/Pressed：输入井底就是 Pane，那两个 token 与它只差几级，
        // 填充叠色在亮主题下看不见，且 hover 变亮 / press 变暗与按钮的递进相反。
        $render->setInteraction(
            Color::lerp($borderColor, $textColor, 0.28),
            Color::lerp($borderColor, $textColor, 0.50),
        );

        return $render;
    }
}
