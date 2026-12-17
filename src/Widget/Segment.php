<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Input\SemanticsRole;
use Drift\Layout\RenderBox;
use Drift\Layout\RenderSegment;
use Drift\Rendering\ColorToken;
use Drift\Rendering\MetricToken;
use Drift\Rendering\SegmentedStyle;
use Drift\Text\TextRole;
use Drift\Widget\Interaction\Activatable;
use Drift\Widget\Interaction\ActivationContext;

/**
 * 分段控件的一段（`SegmentedControl` 的孩子，一般不单独用）。
 *
 * ★ 受控 + 单段即焦点：选中态由应用经 `SegmentedControl::selected()` 给，点击只回调
 *   `onChanged()`，控件不自持"选中了谁"。一段一个焦点，命中测试（取最深盒）才能把
 *   焦点落到被点的那段上 —— 整个控件共用一个焦点时，激活入口不知道点的是哪段。
 * ★ 已选中再点不回调（单选语义，与 `Radio` 一致），避免无意义的 setState。
 * ★ 语义复用 `Radio` 角色，不新增 `Tab` 角色（TabBar 是切页面，将来单独加）。
 *
 * @api
 */
final class Segment extends RenderBoxWidget implements Activatable
{
    private readonly string $label;

    /** 在组内的序号（`onChanged` 回调收它） */
    private readonly int $index;

    private bool $selected = false;

    private ?\Closure $onChanged = null;

    public function __construct(string $label, int $index)
    {
        parent::__construct();

        $this->label = $label;
        $this->index = $index;

        // §9.1：开关天然可聚焦（Tab 能到、Space 能选）
        $this->markFocusable();
        $this->refreshSemantics();
    }

    public static function make(string $label, int $index): self
    {
        return new self($label, $index);
    }

    /** 选中态（受控值，由 `SegmentedControl` 统一下发） */
    public function selected(bool $on): static
    {
        $this->mutate();
        $this->selected = $on;
        $this->refreshSemantics();

        return $this;
    }

    /**
     * 禁用 / 恢复 —— `disabled()` 的别名。
     *
     * 禁用后不进 Tab 序、不吃指针；外观由本类自己画（`paintsDisabledLook()`），
     * 字色与填充换 `Muted`，不叠框架的 0.38 alpha。
     */
    public function enabled(bool $enabled): static
    {
        $this->disabled(!$enabled);
        $this->refreshSemantics();

        return $this;
    }

    public function isEnabled(): bool
    {
        return !$this->mods()->disabled();
    }

    public function paintsDisabledLook(): bool
    {
        return true;
    }

    /** 点击/按键回调（无参 —— "选了哪段"由本段自己知道） */
    public function onChanged(callable $handler): static
    {
        $this->mutate();
        $this->onChanged = \Closure::fromCallable($handler);

        return $this;
    }

    public function index(): int
    {
        return $this->index;
    }

    public function isSelected(): bool
    {
        return $this->selected;
    }

    /** 激活（`Activatable`）—— 选中自己（one-of-N）；禁用 / 没接回调 / 已选中则不动。 */
    public function activate(ActivationContext $context): void
    {
        if ($this->mods()->disabled() || $this->onChanged === null || $this->selected) {
            return;
        }

        $handler = $this->onChanged;
        $handler();
    }

    /**
     * 语义：`role=radio`、`name` = 标签、`value` = 选中时自己的标签。
     *
     * ★ 不用三元：两支类型不同会撞 tpc `operator?:` C2678（只 T2 构建可见）。
     */
    private function refreshSemantics(): void
    {
        $value = '';
        if ($this->selected) {
            $value = $this->label;
        }

        $this->semantics(SemanticsRole::Radio, $this->label, $value, !$this->mods()->disabled());
    }

    public function createRenderObject(BuildContext $context): RenderBox
    {
        // 按标志选已解析值统一用 if，不用三元（与 ToggleBase 同构）。
        $labelColor = $context->color(ColorToken::Muted);
        $fill = $context->color(ColorToken::Muted);
        if (!$this->mods()->disabled()) {
            $labelColor = $context->color(ColorToken::Text);
            $fill = $context->color(ColorToken::Accent);
        }

        $style = new SegmentedStyle(
            $context->color(ColorToken::Chrome),
            $context->color(ColorToken::Border),
            $context->metric(MetricToken::BorderWidth),
            SegmentedStyle::DEFAULT_GAP,
            SegmentedStyle::DEFAULT_INSET,
            $fill,
            $context->color(ColorToken::Surface),
            $labelColor,
            $context->textSize(TextRole::Body),
        );

        // 反馈色跟底色走：选中段是 Accent 实底，灰档叠上去发浑 ⇒ 用 Overlay 只提亮。
        $hoverOverlay = null;
        $pressedOverlay = null;
        if (!$this->mods()->disabled()) {
            $hoverOverlay = $context->color(ColorToken::Hover);
            $pressedOverlay = $context->color(ColorToken::Pressed);
            if ($this->selected) {
                $hoverOverlay = $context->color(ColorToken::OverlayHover);
                $pressedOverlay = $context->color(ColorToken::OverlayPressed);
            }
        }

        return new RenderSegment(
            $this->selected,
            $style,
            $this->label,
            $context->metrics(),
            $hoverOverlay,
            $pressedOverlay,
        );
    }
}