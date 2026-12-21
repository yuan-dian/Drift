<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Input\CursorShape;
use Drift\Layout\RenderBox;
use Drift\Layout\RenderTextField;
use Drift\Widget\Traits\ResolvesTextInputChrome;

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
    use ResolvesTextInputChrome;

    private function __construct(
        private readonly string $text,
        private readonly string $placeholder,
        private readonly ?int $caretOffset,
        private readonly int $selectionStart,
        private readonly int $selectionEnd,
        private readonly bool $invalid,
        private readonly bool $obscure = false,
        private readonly ?int $composingStart = null,
        private readonly ?int $composingEnd = null,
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
        ?int $composingStart = null,
        ?int $composingEnd = null,
    ): self {
        return new self(
            $text,
            $placeholder,
            $caretOffset,
            $selectionStart,
            $selectionEnd,
            $invalid,
            $obscure,
            $composingStart,
            $composingEnd,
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

    public function createRenderObject(BuildContext $context): RenderBox
    {
        // 井外观（样式 / 底边 / 内边距 / 插入符 / 选区）只在这里解析一次
        $chrome = $this->textInputChrome($context, false, $this->invalid);

        $render = new RenderTextField(
            $this->text,
            $chrome,
            $this->placeholder,
            $this->caretOffset,
            $this->selectionStart,
            $this->selectionEnd,
            $context->metrics(),
            $this->obscure,
            $this->composingStart,
            $this->composingEnd,
        );

        // 反馈 = 边框朝文字色递进两档（亮主题变深、暗主题变亮，方向由主题自己给）。
        // 不叠主题 Hover/Pressed：输入井底就是 Pane，那两个 token 与它只差几级，
        // 填充叠色在亮主题下看不见，且 hover 变亮 / press 变暗与按钮的递进相反。
        $render->setInteraction(
            TextEditorPalette::hoverBorder($chrome->borderColor, $chrome->caretColor),
            TextEditorPalette::pressedBorder($chrome->borderColor, $chrome->caretColor),
        );

        return $render;
    }
}
