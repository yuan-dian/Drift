<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Input\SemanticsRole;
use Drift\Layout\RenderBox;
use Drift\Layout\RenderToggle;
use Drift\Rendering\ColorToken;
use Drift\Rendering\MetricToken;
use Drift\Rendering\ToggleStyle;
use Drift\Text\TextRole;
use Drift\Widget\Interaction\Activatable;
use Drift\Widget\Interaction\ActivationContext;

/**
 * 开关类控件的共同基座：`Checkbox` / `Radio` / `Toggle`。
 *
 * ★ 开关叫 `Toggle` 而非 `Switch`（PHP 保留字）；三个控件是兄弟，共用这个抽象基座。
 * ★ 受控：值由应用给，点击只回调 `onChanged(新值)`；控件自持状态会让"提交读到的值"
 *   与"屏幕显示的值"分成两份真相。
 * ★ 一个基类 + 一个渲染盒（`int $kind` 分支）：三者布局/命中共构，只有图元不同；
 *   子类覆写会撞 tpc 去虚化被静默忽略。
 * ★ 字段用 `protected` 不用 `private`：tpc 按运行时类型查属性表，父类 private
 *   不进子类表 ⇒ 访问时动态建属性，值与语义全丢。
 * ★ 激活走 `InputRouter::activateFocusedWidget()`，与 `Button` 同一条路。
 *
 * @api
 */
abstract class ToggleBase extends RenderBoxWidget implements Activatable
{
    protected readonly string $label;

    /** `RenderToggle::KIND_*` */
    protected readonly int $kind;

    protected readonly SemanticsRole $role;

    protected bool $on = false;

    protected ?\Closure $onChanged = null;

    /**
     * 单选钮的值与所属组。
     *
     * ★ 住在**基类**而不是 `Radio`：`activate()` 要读它，而"基类调子类字段"在
     *   tpc 下是安全的（字段偏移查运行时类），"基类调子类**方法**"不是（去虚化）。
     */
    protected string $radioValue = '';

    protected string $radioGroup = '';

    public function __construct(string $label, int $kind, SemanticsRole $role)
    {
        parent::__construct();
        $this->label = $label;
        $this->kind = $kind;
        $this->role = $role;

        $this->markFocusable();
        $this->refreshSemantics();
    }

    /** 选中态（受控值） */
    public function checked(bool $on): static
    {
        $this->mutate();
        $this->on = $on;
        $this->refreshSemantics();

        return $this;
    }

    /**
     * 禁用 / 恢复 —— `disabled()` 的别名（`enabled(false)` ≡ `disabled()`），
     * 状态只有一份（`Modifier::$disabled`）。
     *
     * ★ 禁用后不进 Tab 序、不响应指针（`WS_DISABLED` 的控件 `SetFocus` 直接失败）。
     * ★ 外观由 `paintsDisabledLook()` 自己画，不叠框架的 0.38 alpha。
     */
    public function enabled(bool $enabled): static
    {
        return $this->disabled(!$enabled);
    }

    public function isEnabled(): bool
    {
        return !$this->mods()->disabled();
    }

    /** 点击/按键回调：收**新值**（不是"切换了"这个事件） */
    public function onChanged(callable $handler): static
    {
        $this->mutate();
        $this->onChanged = \Closure::fromCallable($handler);

        return $this;
    }

    public function label(): string
    {
        return $this->label;
    }

    public function isChecked(): bool
    {
        return $this->on;
    }

    /**
     * 禁用外观由本类自己画。
     * 为真 ⇒ 盒子的 Modifier 打上 `withoutDim()`；否则"灰"再"淡"一次看不见。
     */
    public function paintsDisabledLook(): bool
    {
        return true;
    }

    /**
     * 激活（`Activatable`）—— 键盘 Enter/Space 与指针按下的唯一落点。
     *
     * - 禁用 / 没接回调 ⇒ 什么都不做（**不**吞掉焦点变化）
     * - 单选钮已选中 ⇒ 不重复回调（与 HTML radio / Win32 `BM_CLICK` 一致）
     *
     * ★ 换值不需要 `$context` 里的任何东西（不派发命令、不用 element）—— 参数是
     *   接口契约带来的，不是本类需要。`ActivationContext::none()` 即可直接调用。
     */
    public function activate(ActivationContext $context): void
    {
        if ($this->mods()->disabled() || $this->onChanged === null) {
            return;
        }

        $handler = $this->onChanged;

        if ($this->kind === RenderToggle::KIND_RADIO) {
            if ($this->on) {
                return;
            }
            $handler($this->radioValue);

            return;
        }

        $handler(!$this->on);
    }

    /**
     * 语义快照的 `value` 字段：开关是 `checked`/`unchecked`，单选钮是**自己的值**。
     *
     * ★ 不用虚方法（去虚化会把子类覆写静默吞掉）—— 按 `kind` 分支，与 `activate()` 同源。
     * ★★ **不用三元表达式**：`$this->on ? $this->radioValue : ''` 的两支类型不同
     *   （`php::Var` vs 字面量），tpc 生成的 C++ 会撞 `operator?:` 没有重载
     *   （C2678，只有 T2 构建才看得到）。拆成 if/else 就没有类型统一问题。
     */
    final protected function refreshSemantics(): void
    {
        $enabled = !$this->mods()->disabled();

        if ($this->kind === RenderToggle::KIND_RADIO) {
            if ($this->on) {
                $this->semantics($this->role, $this->label, $this->radioValue, $enabled);

                return;
            }
            $this->semantics($this->role, $this->label, '', $enabled);

            return;
        }

        if ($this->on) {
            $this->semantics($this->role, $this->label, 'checked', $enabled);

            return;
        }

        $this->semantics($this->role, $this->label, 'unchecked', $enabled);
    }

    /**
     * 变体 → token → 值只在这里合并一次；经 `BuildContext` 取主题，Render 层只收值。
     */
    public function createRenderObject(BuildContext $context): RenderBox
    {
        // 三元拆成 if/else：`?:` 两支类型不同会撞 C2678，且只有 T2 构建看得到。
        $labelColor = $context->color(ColorToken::Muted);
        if (!$this->mods()->disabled()) {
            $labelColor = $context->color(ColorToken::Text);
        }

        $boxSize = 16.0;
        if ($this->kind === RenderToggle::KIND_SWITCH) {
            $boxSize = 18.0;
        }

        $style = new ToggleStyle(
            $context->color(ColorToken::Accent),
            $context->color(ColorToken::Border),
            $context->color(ColorToken::Surface),
            $context->color(ColorToken::Surface),
            $labelColor,
            $context->color(ColorToken::Muted),
            $boxSize,
            $context->metric(MetricToken::Gap),
            $context->textSize(TextRole::Body),
        );

        // 反馈色与按钮族同源：悬停浅一档、按下深一档（`ColorToken` 的唯一出处）。
        // 禁用态给 null ⇒ `acceptsHover()` 为假 ⇒ 连状态都不推，零成本。
        $hoverOverlay = null;
        $pressedOverlay = null;
        if (!$this->mods()->disabled()) {
            $hoverOverlay = $context->color(ColorToken::Hover);
            $pressedOverlay = $context->color(ColorToken::Pressed);
        }

        return new RenderToggle(
            $this->kind,
            $this->on,
            $this->label,
            $style,
            $context->metrics(),
            $hoverOverlay,
            $pressedOverlay,
        );
    }
}
