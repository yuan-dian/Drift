<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Geometry\EdgeInsets;
use Drift\Layout\RenderBox;
use Drift\Layout\RenderAppBar;
use Drift\Rendering\BoxStyle;
use Drift\Rendering\ColorToken;
use Drift\Rendering\MetricToken;

/**
 * 顶条：左侧导航区 + 右侧动作区。
 *
 * ★ `children()` 是导航区、`actions()` 是动作区 —— 合成一组就得让每个调用点
 *   自己塞 `Spacer`。`actions()` 非空时内部自动插弹性占位，右侧那组仍贴右边。
 *   只有导航区时不插占位，少一个无意义的弹性项。
 *
 * ★ 溢出用 `Clip`（`RenderAppBar` 显式声明）：顶条宽度随窗口变化，拖窄窗口
 *   放不下是用户行为、不是编程错误；`Report` 会让缩窗直接 Fatal。窗口级
 *   兜底见 `LayoutTolerance::$windowDriven`。
 *
 * ★ 焦点跳过由 `Widget::skipFocus()` 提供，本类不重造焦点机制。
 *
 * @api
 */
final class AppBar extends MultiChildRenderObjectWidget
{
    private string $title = '';

    /** @var list<Widget> 导航区（左） */
    private array $kids = [];

    /** @var list<Widget> 动作区（右） */
    private array $actions = [];

    /** 是否在动作区右侧画三个窗口按钮（最小化 / 最大化 / 关闭）。 */
    private bool $windowButtons = false;

    public static function make(): self
    {
        return new self();
    }

    /**
     * 画三个窗口控制按钮（无边框窗 opt-in）。
     *
     * ★ 默认 `false`：有原生标题栏时再画一套会出现两排按钮，上面那排还是死的。
     * ★ 发标准命令名（`window.minimize` / `window.maximize` / `window.close`），
     *   由组合根注册；共享代码里不出现 `WindowHost`。
     * ★ 按钮必须是 `Activatable`：`InputRouter::windowDragOwner()` 遇到可激活控件
     *   就让位，点按钮不会被顶条拖动吃掉。
     * ★ 都用 `Flat`：关闭是常用但非破坏性动作，常驻红底会把注意力从内容拽走。
     *   `Danger` 留给真正的不可撤销操作。
     */
    public function windowButtons(bool $enabled = true): static
    {
        $this->mutate();
        $this->windowButtons = $enabled;

        return $this;
    }

    /** 条首标题（`''` = 不画，纯菜单栏形态） */
    public function title(string $text): static
    {
        $this->mutate();
        $this->title = $text;

        return $this;
    }

    /** @param list<Widget> $kids 导航区（左） */
    public function children(array $kids): static
    {
        $this->mutate();
        $this->kids = $kids;

        return $this;
    }

    /** 动作区（右）—— 通常是纯图标按钮。 */
    public function actions(array $kids): static
    {
        $this->mutate();
        $this->actions = $kids;

        return $this;
    }

    /**
     * 标题 + 导航 + （有动作时）弹性占位 + 动作。
     *
     * ★ 标题 Text 在这里现造：重建即换新描述，diff 按位置复用 Element，不缓存字段。
     * ★ 占位只在 `actions` 非空时出现，纯导航条的子序列不变。
     *
     * @internal
     */
    public function kidList(): array
    {
        $out = [];

        if ($this->title !== '') {
            $out[] = Text::make($this->title)->title();
        }
        foreach ($this->kids as $kid) {
            $out[] = $kid;
        }

        if ($this->actions !== [] || $this->windowButtons) {
            $out[] = Spacer::make();
            foreach ($this->actions as $kid) {
                $out[] = $kid;
            }
        }

        if ($this->windowButtons) {
            // 三个按钮走普通命令，组合根注册 `window.*` handler 即可，换应用不用改这里。
            $out[] = IconButton::of(IconName::Minus, '最小化')
                ->variant(ButtonVariant::Flat)->command('window.minimize');
            $out[] = IconButton::of(IconName::Square, '最大化')
                ->variant(ButtonVariant::Flat)->command('window.maximize');
            $out[] = IconButton::of(IconName::Close, '关闭')
                ->variant(ButtonVariant::Flat)->command('window.close');
        }

        return $out;
    }

    /** 用户设的 `->background()` / `->border()` / `->radius()` 逐字段覆盖主题盒。 */
    public function createRenderObject(BuildContext $context): RenderBox
    {
        $theme = $context;
        $pad = $theme->metric(MetricToken::Padding);

        $themeBox = new BoxStyle(
            $theme->color(ColorToken::Chrome),
            $theme->color(ColorToken::Border),
            $theme->metric(MetricToken::BorderWidth),
            0.0,
        );

        $userBox = $this->mods()->boxStyle();
        if ($userBox === null) {
            $style = $themeBox;
        } else {
            $hasBorder = $userBox->hasBorder();
            $style = new BoxStyle(
                $userBox->background ?? $themeBox->background,
                $hasBorder ? $userBox->borderColor : $themeBox->borderColor,
                $hasBorder ? $userBox->borderWidth : $themeBox->borderWidth,
                $userBox->radius > 0.0 ? $userBox->radius : $themeBox->radius,
                $userBox->backgroundGradient,
            );
        }

        return new RenderAppBar(
            $style,
            $theme->metric(MetricToken::Gap),
            EdgeInsets::symmetric($pad, $pad * 0.5),
        );
    }

    /** @internal 见 `RenderBoxWidget::paintsBoxChrome()`：`RenderAppBar` 画底与 1px 底边 */
    public function paintsBoxChrome(): bool
    {
        return true;
    }
}
