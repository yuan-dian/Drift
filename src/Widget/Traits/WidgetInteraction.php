<?php
declare(strict_types=1);

namespace Drift\Widget\Traits;

use Drift\Widget\Interaction\Draggable;
use Drift\Widget\Interaction\DragTarget;
use Drift\Widget\Interaction\InteractionSpec;
use Drift\Widget\Menu\ContextMenu;

/**
 * `Widget` 的**交互面**：回调槽的写侧 + 一个读侧 `interaction()`。
 *
 * 字段全住在 {@see InteractionSpec}（没接过交互的控件不为这些槽付内存）。
 * 写侧只在构建期调用；读侧给命中链 / 帧管线问"声明了什么"，应用不该读自己的槽。
 *
 * @internal 与 `Widget` 同生共死
 */
trait WidgetInteraction
{
    /**
     * 声明"本控件及其子树可被拖动"。
     * 拖动状态机住 `Drift\App\DragController`；指针驱动：down 记意图 → move 过阈值 begin → up 放置。
     * @api
     */
    public function draggable(Draggable $value): static
    {
        $this->mutate();
        $this->writeInteraction()->draggable = $value;

        return $this;
    }

    /**
     * 声明"本控件接受放置"。
     * @api
     */
    public function dragTarget(DragTarget $value): static
    {
        $this->mutate();
        $this->writeInteraction()->dragTarget = $value;

        return $this;
    }

    /**
     * 声明右键弹出的上下文菜单（挂在子树上，命中链向上找最近的声明者）。
     * @api
     */
    public function contextMenu(ContextMenu $value): static
    {
        $this->mutate();
        $this->writeInteraction()->contextMenu = $value;

        return $this;
    }

    /**
     * 声明"指针悬停在我上面时通知我"。
     * 只在目标变化时派发（进入 / 离开各一次）；回调签名 `function (bool $entered): void`。
     * @api
     */
    public function hover(\Closure $handler): static
    {
        $this->mutate();
        $this->writeInteraction()->hoverHandler = $handler;

        return $this;
    }

    /**
     * 声明"我要处理指针事件"。
     * ★ 捕获不是"能收到更多事件"：捕获期指针事件不再命中测试（拖到控件外仍归我）；
     *   抬起 / 捕获者卸载 / 窗口失焦时自动释放。
     * `$ownsPress = true` ⇒ 命中链上最近声明者接管按下，跳过 `activateFocusedWidget()`，
     *   焦点照旧落上（键盘可达）。坐标是客户区坐标，要局部坐标减 `RenderBox::absoluteOrigin()`；
     *   回调第二参是命中的 `Element`（盒每帧重建 ⇒ 现取 `effectiveBox()`，别缓存盒）。
     * @api
     */
    public function pointer(\Closure $handler, bool $ownsPress = false): static
    {
        $this->mutate();
        $spec = $this->writeInteraction();
        $spec->pointerHandler = $handler;
        $spec->pointerOwnsPress = $ownsPress;

        return $this;
    }

    /**
     * 声明"按住本控件 `$holdMs` 后通知我"。
     * 回调 `\Closure(float, float): void`（触发坐标）；位移过拖动阈值则让位给 drag。
     * @api
     */
    public function onLongPress(\Closure $handler, float $holdMs = 500.0): static
    {
        $this->mutate();
        $spec = $this->writeInteraction();
        $spec->longPressHandler = $handler;
        $spec->longPressMs = $holdMs;

        return $this;
    }

    /**
     * 声明"双击本控件时通知我"。
     * 回调 `\Closure(float, float): void`；仅声明了本槽时才把单击延迟到连击窗口过期。
     * @api
     */
    public function onDoubleTap(\Closure $handler): static
    {
        $this->mutate();
        $this->writeInteraction()->doubleTapHandler = $handler;

        return $this;
    }

    /**
     * 声明"按在本控件上就拖动窗口"（无边框窗的标题栏替代品）。
     * 只在命中的"本控件这一层"生效：沿父链遇到自己处理按下的控件（可聚焦 /
     * `Activatable` / 有 `pointer()`）就立刻让位，否则按钮会被一起拖走。
     * 闭包无参；只在按下时调一次，不捕获指针（拖窗鼠标循环归平台）。
     * @api
     */
    public function windowDrag(\Closure $handler): static
    {
        $this->mutate();
        $this->writeInteraction()->windowDragHandler = $handler;

        return $this;
    }

    /**
     * 声明"本控件（及其子树）接收系统拖放进来的文件"。
     * 落点是命中 → 沿父链冒泡找最近声明者（`InputRouter::dispatchFilesDropped`），
     * 所以包裹式控件也能挂。找不到声明者 ⇒ 静默丢弃（拖到不接收处是合法的）。
     * 闭包 `\Closure(FilesDroppedEvent): void`；异常由路由层兜住、不吞消息泵。
     * @api
     */
    public function onFilesDropped(\Closure $handler): static
    {
        $this->mutate();
        $this->writeInteraction()->filesDropHandler = $handler;

        return $this;
    }

    /**
     * 声明"我要处理键盘"。
     * ★ 沿焦点控件的父链找"最近的声明者"（`FocusManager::dispatchKey`）——
     *   所以包裹式控件也能挂：`ComboBox` 包 `TextField` 时焦点在 `TextField`，
     *   而 `ComboBox` 自己声明的 `keyboard()` 照样收得到。
     * 回调 `\Closure(KeyEvent, Element): (bool|KeyResult)`：
     * ★ 两个形参必须写全：AOT 校验实参个数、解释器忽略多余实参（lint `callback-arity` 守）。
     * - `true` / `KeyResult::Handled` ⇒ 吃掉这个键；
     * - `false` / `KeyResult::Owned` ⇒ 不吃，但**这个键仍归我**（下游各环照跑，
     *   框架的方向键导航不跑）。默认口径，`Select` 面板关着靠它让位给激活；
     * - `KeyResult::Declined` ⇒ 不要这个键，交回框架默认语义（方向键几何导航 /
     *   翻页键滚容器）。**只认一两个键的控件必须用它**，否则就等于整组按键归我
     *   （树只认 ←→、日历只认 PageUp/PageDown 都是这么写的）。
     * 第二个参数是**声明者自己**的 `Element`（拿 `effectiveBox()` 用）—— 不是焦点控件；
     * 焦点控件可能在这条链的更深处（`ComboBox` 包 `TextField` 时就是这个形状）。
     * 只对焦点控件那一支调（Tab / Shift+Tab 之后）。
     * @api
     */
    public function keyboard(\Closure $handler): static
    {
        $this->mutate();
        $this->writeInteraction()->keyHandler = $handler;

        return $this;
    }

    /**
     * 声明"悬停在我上面时显示这段提示"。
     * 浮层生命周期归 `Application`（控件只把文字交出去）。多行由 `\n` 表达，渲染侧负责换行。
     * @param string $text 单行提示文本
     * @api
     */
    public function tooltip(string $text): static
    {
        $this->mutate();
        $this->writeInteraction()->tooltipText = $text;

        return $this;
    }

    /**
     * 声明"激活我时，浮一个面板"。
     * 工厂收一个 `dismiss` 闭包（面板里的按钮拿不到 `Application`，只能由
     * `Application` 在开面板时注入）。声明了本字段 ⇒ 激活时开面板，不走 `onPressed` / 命令。
     * 面板的落位 / 锚点 / 归属 / 关闭归 `Application`。
     * @param \Closure(\Closure): Widget $factory 形参 = `dismiss`，返回值 = 面板内容
     * @param float|null $maxWidth 面板宽上限（逻辑像素）。`null` = 框架默认（320）；
     *        需要并排两块的面板必须自报，否则默认上限会把 `Row` 挤爆。
     * @api
     */
    public function overlayPanel(\Closure $factory, ?float $maxWidth = null): static
    {
        $this->mutate();
        $spec = $this->writeInteraction();
        $spec->overlayPanelFactory = $factory;
        $spec->overlayPanelMaxWidth = $maxWidth;

        return $this;
    }

    /**
     * 声明"我的面板在意什么" —— 一个字符串签名。
     * ★ 签名必须是"语义"而不是"身份"：应用每次重建都造新实例，用对象身份比
     *   必然"天天在变" ⇒ 面板每帧重建 ⇒ 列表滚动位置回顶部。
     * 求值时机：框架在锚点 Widget 换了之后才调一次，没重建就一次不调。
     * @param \Closure(): string $signature
     * @api
     */
    public function overlaySignature(\Closure $signature): static
    {
        $this->mutate();
        $this->writeInteraction()->overlaySignature = $signature;

        return $this;
    }

    /**
     * 交互声明的读侧。**永远非空**（没声明过就是共享的空实例）⇒ 调用方不必判空。
     *
     * @internal 输入路由 / 浮层管理读它
     */
    public function interaction(): InteractionSpec
    {
        return $this->interaction;
    }

    /**
     * 写侧拿一份**可改的副本**：`clone` 而不是原地改 —— `Widget` 会被 `clone`
     * （包装器贴自己的东西时），共享一份声明就漏给另一处了。
     */
    private function writeInteraction(): InteractionSpec
    {
        $copy = clone $this->interaction;
        $this->interaction = $copy;

        return $copy;
    }
}
