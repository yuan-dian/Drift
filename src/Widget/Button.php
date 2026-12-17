<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Commands\CommandArg;
use Drift\Errors;
use Drift\Geometry\EdgeInsets;
use Drift\Input\SemanticsRole;
use Drift\Layout\RenderBox;
use Drift\Layout\RenderButton;
use Drift\Rendering\BoxStyle;
use Drift\Rendering\Color;
use Drift\Text\TextRole;
use Drift\Rendering\ColorToken;
use Drift\Rendering\Elevation;
use Drift\Rendering\MetricToken;
use Drift\Rendering\Path;
use Drift\Widget\Interaction\Activatable;
use Drift\Widget\Interaction\ActivationContext;

/**
 * 按钮：`onPressed()` 是纯 UI 回调，`command()` 走命令系统（冒泡链）；按下即激活。
 *
 * 继承 `RenderBoxWidget`，盒样式经通用修饰写进 `$mods`，`resolveBoxStyle()` 再派生
 * `BoxStyle`。`NavButton` 继承它，共享同一条链与渲染盒。
 *
 * @api
 */
class Button extends RenderBoxWidget implements Activatable
{
    // ★ 字段不能是 private：tpc 按**运行时类型**查属性表，父类的 `private` 不进子类
    //   属性表 ⇒ 子类实例（`NavButton` / `Menu` / `MenuItem`）访问它们会**动态创建
    //   属性**（值为 NULL ⇒ `RenderButton::__construct()` 第 1 参数 `$label` 未传）。
    protected ButtonVariant $variant = ButtonVariant::Default;

    protected ?\Closure $onPressed = null;

    protected ?string $command = null;

    protected ?CommandArg $commandArg = null;

    /**
     * 前置图标（`null` = 无图标）。
     *
     * 图标与标签排在同一个渲染盒里，不用 `Row` —— `Flex::createRenderObject()` 只建
     * 空壳、子盒由 Element 挂，手工拼 `Row` 会得到没有孩子的 `RenderFlex`。
     */
    protected ?IconName $icon = null;

    /**
     * 自绘前置图标（归一化 0..1 路径）；非 null 时**盖住** `$icon`。
     *
     * 尺寸口径与 `Icon::path()` 一致：建盒时按按钮自己的 `$iconSize`（随字号推）缩放，
     * 所以调用方不必预知按钮会画多大。
     */
    protected ?Path $iconGlyph = null;

    /**
     * 标签是否画出来（`false` = 纯图标按钮，标签只作可访问名）。
     *
     * 用字段而非让 `IconButton` 覆写虚方法：tpc 全程序去虚化会让覆写静默失效。
     */
    protected bool $labelVisible = true;

    /** 内容是否在盒内居中。`NavButton` 构造时置 `false`：菜单项左对齐，否则图标随标签长度漂移。 */
    protected bool $centerLabel = true;

    /** 紧凑内边距。被父容器等分的场景（如日历格）必须开，否则最小宽超过格宽 ⇒ 布局超界。 */
    protected bool $compactPadding = false;

    public function __construct(protected readonly string $label)
    {
        parent::__construct();
        // 按钮天然可聚焦（Tab 能到、回车/空格能触发）
        $this->markFocusable();
        // 按钮的可访问名 = label；字段赋值而非虚方法覆写（tpc 去虚化会让覆写静默失效）
        $this->semantics(SemanticsRole::Button, $label);
    }

    public static function make(string $label): self
    {
        return new self($label);
    }

    /**
     * 变体工厂，糖只转发。
     *
     * ★ 预设不是锁死：后续 `->background()` / `->border()` / `->radius()` 仍可覆盖
     *   （`resolveBoxStyle()` 字段级合并，用户设的优先）。要换主题色别手写整条链。
     */
    public static function primary(string $label): self
    {
        return self::make($label)->variant(ButtonVariant::Primary);
    }

    /** 同 `primary()`：预设可被后续修饰覆盖 */
    public static function danger(string $label): self
    {
        return self::make($label)->variant(ButtonVariant::Danger);
    }

    public function variant(ButtonVariant $variant): static
    {
        $this->mutate();
        $this->variant = $variant;

        return $this;
    }

    /** 纯 UI 回调（不依赖命令系统） */
    public function onPressed(callable $handler): static
    {
        $this->mutate();
        $this->onPressed = \Closure::fromCallable($handler);

        return $this;
    }

    /**
     * 禁用 / 恢复（`enabled(false)` ≡ `disabled()`）。
     * 状态只有一份（`Modifier::$disabled`），没有第二个 `enabled` 字段。
     * 禁用态做三件事：不激活、外观变淡、不进 Tab 序且语义上报 disabled。
     * @api
     */
    public function enabled(bool $enabled): static
    {
        return $this->disabled(!$enabled);
    }

    /** 见 {@see self::enabled()} */
    public function isEnabled(): bool
    {
        return !$this->mods()->disabled();
    }

    /** 走命令系统（键盘 Enter/Space 与指针按下两路径同激活） */
    public function command(string $name): static
    {
        $this->mutate();
        $this->command = $name;

        return $this;
    }

    /** 命令参数（`none/id/key` 三形态，不裸传 int/string） */
    public function arg(CommandArg $arg): static
    {
        $this->mutate();
        $this->commandArg = $arg;

        return $this;
    }

    /** 前置图标（工具条 / 导航项用）。 */
    public function icon(IconName $icon): static
    {
        $this->mutate();
        $this->icon = $icon;

        return $this;
    }

    /**
     * 自绘前置图标（归一化 0..1 路径），盖住 `icon()` 声明的那个。
     *
     * ★ 单独一个方法而不是把 `icon()` 放宽成 `IconName|Path`：AOT 下联合类型形参
     *   会退化成 `Variant`，而 `icon()` 是全仓最热的声明方法之一；且两入口的
     *   优先级（谁盖谁）比"类型分支"更容易讲清。
     */
    public function iconPath(Path $glyph): static
    {
        $this->mutate();
        $this->iconGlyph = $glyph;

        return $this;
    }

    public function iconValue(): ?IconName
    {
        return $this->icon;
    }

    /**
     * 内容左对齐（图标 + 标签靠左）。
     *
     * 与 `NavButton` 的区别：那个构造期置死（天生左对齐），本方法只设这一个。
     * `TreeView` 的行必须用它 —— 居中会让缩进层级读不出来。
     */
    public function alignLeft(): static
    {
        $this->mutate();
        $this->centerLabel = false;

        return $this;
    }

    /** 紧凑内边距。只解决"塞得进"，视觉间距仍由父容器的 gap 决定。 */
    public function compact(): static
    {
        $this->mutate();
        $this->compactPadding = true;

        return $this;
    }

    public function label(): string
    {
        return $this->label;
    }

    public function variantValue(): ButtonVariant
    {
        return $this->variant;
    }

    public function pressedHandler(): ?\Closure
    {
        return $this->onPressed;
    }

    public function commandName(): ?string
    {
        return $this->command;
    }

    public function commandArg(): ?CommandArg
    {
        return $this->commandArg;
    }

    /**
     * 激活（`Activatable`）—— 命令优先，`onPressed` 兜底。
     * 命令优先：`command('x')` 声明了就走全链（冒泡 → 注册表）；
     * `onPressed` 是纯 UI 回调，作为没声明命令时的兜底。
     */
    public function activate(ActivationContext $context): void
    {
        // 禁用 ⇒ 什么都不做（激活是"行为"，不该靠上游记得拦）。
        if ($this->mods()->disabled()) {
            return;
        }

        $name = $this->commandName();
        if ($name !== null) {
            $context->dispatch($name, $this->commandArg() ?? CommandArg::none());

            return;
        }

        $handler = $this->pressedHandler();
        if ($handler !== null) {
            $handler();
        }
    }

    public function createRenderObject(BuildContext $context): RenderBox
    {
        // 变体 → token → 值，只在这里合并一次（经 BuildContext 取，Render 层只收值）。
        $gap = $context->metric(MetricToken::Gap);
        $fontSize = $context->textSize(TextRole::Body);

        // 纯图标按钮要正方形：文字按钮横向内边距是纵向两倍，图标没字宽会撑成胶囊。
        // 不用三元：两支类型不同 ⇒ tpc 的 operator?: 编译失败（AOT）。
        $insets = EdgeInsets::symmetric($gap * 2.0, $gap);
        if (!$this->labelVisible) {
            $insets = EdgeInsets::all($gap * 1.5);
        }
        // 紧凑档最后覆盖：被父容器等分的按钮，最小宽必须让得出来
        if ($this->compactPadding) {
            $insets = EdgeInsets::all($gap);
        }

        // 图标与文字同高（+4 让笔画不显局促），线宽按图标渲染的同一口径推
        $iconSize = $fontSize + 4.0;

        $label = $this->label;
        if (!$this->labelVisible) {
            $label = '';
        }

        $iconPath = null;
        $glyph = $this->iconGlyph;
        $icon = $this->icon;
        if ($glyph !== null) {
            // clone：`scaled()` 就地改，不能动调用方那份归一化数据
            $iconPath = (clone $glyph)->scaled($iconSize);
        } elseif ($icon !== null) {
            $iconPath = IconSet::path($icon, $iconSize);
        }

        return new RenderButton(
            $label,
            $this->resolveBoxStyle($context) ?? BoxStyle::none(),
            $this->resolveForeground($context),
            $insets,
            $fontSize,
            $context->metrics(),
            $this->resolveHoverOverlay($context),
            $iconPath,
            $iconSize,
            $gap,
            max(1.0, $iconSize * 0.09),
            $this->centerLabel,
            $this->resolveHoverElevation(),
            $this->resolvePressedOverlay($context),
        );
    }

    /**
     * @internal 见 `RenderBoxWidget::paintsBoxChrome()`：`RenderButton::paintOwnChrome()`
     *   自己画底 / 边 / 浮起影子（两相位叠色由 `RenderBox::paint()` 统一画）
     *   ⇒ 交给盒的 `$mods` 要剥掉盒声明（`withoutBoxSpec()`），
     *   ★ 否则描边会画两遍（不幂等，golden 实测差 32 像素）。
     */
    public function paintsBoxChrome(): bool
    {
        return true;
    }

    /**
     * 悬停浮起档位（`Elevation` 口径）。
     *
     * `Flat` 不浮：它是"没有容器的文字/图标"，浮起来会凭空长出盒子。与变体绑定，不随主题变。
     */
    protected function resolveHoverElevation(): float
    {
        return match ($this->variant) {
            ButtonVariant::Flat => Elevation::Flat,
            ButtonVariant::Default, ButtonVariant::Primary, ButtonVariant::Danger => Elevation::Raised,
        };
    }

    /**
     * 变体 → 盒样式基线：主题表给值，用户经 `background()/border()/radius()` 逐轴覆盖。
     *
     * ★ 变体 → 字段的分派留在这里（枚举在这一层），**值**全在 `ButtonTheme` 里 ——
     *   应用一个 `withExtension(new ButtonTheme(default: ...))` 就能改"按钮默认长什么样"，
     *   不必在每个调用点重写整条 `->background()->border()->radius()`。
     * ★ `->radius(0)` / `->border($c, 0.0)` 现在都表达得出来（旧两态合并会把它们当
     *   "没设"而回退主题值，`Flat` 变体为此专门绕路写死了一整套 box）。
     */
    #[\Override]
    protected function themeBoxStyle(BuildContext $context): ?BoxStyle
    {
        $theme = $context->theme();
        $buttons = $theme->buttonTheme();

        return match ($this->variant) {
            ButtonVariant::Default => $buttons->defaultBox($theme),
            ButtonVariant::Primary => $buttons->primaryBox($theme),
            ButtonVariant::Danger => $buttons->dangerBox($theme),
            ButtonVariant::Flat => $buttons->flatBox($theme),
        };
    }

    /** 变体 → 前景色（标签与图标共用；强调底上用画布色 ⇒ 明暗自适应） */
    protected function resolveForeground(BuildContext $context): Color
    {
        return match ($this->variant) {
            ButtonVariant::Primary, ButtonVariant::Danger => $context->color(ColorToken::Surface),
            default => $context->color(ColorToken::Text),
        };
    }

    /**
     * 悬停状态色：实心的 Primary/Danger 叠 Hover 会发浑 ⇒ 用 `OverlayHover`（只提亮）。
     *
     * 在 Widget 层解析（能碰主题），RenderButton 只收值。
     */
    protected function resolveHoverOverlay(BuildContext $context): ?Color
    {
        return match ($this->variant) {
            ButtonVariant::Default, ButtonVariant::Flat => $context->color(ColorToken::Hover),
            ButtonVariant::Primary, ButtonVariant::Danger => $context->color(ColorToken::OverlayHover),
        };
    }

    /**
     * 按下态叠加色。
     *
     * ★ 两档必须递进：按下比悬停深，否则"按下去"和"指着"一样，用户会重复点。
     *   Primary / Danger 没有更深的主题档可退，用同一白更高 alpha（40 → 70）表达。
     *
     * @api
     */
    protected function resolvePressedOverlay(BuildContext $context): ?Color
    {
        return match ($this->variant) {
            ButtonVariant::Default, ButtonVariant::Flat => $context->color(ColorToken::Pressed),
            ButtonVariant::Primary, ButtonVariant::Danger => $context->color(ColorToken::OverlayPressed),
        };
    }
}
