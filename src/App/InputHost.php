<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\Commands\CommandArg;
use Drift\Input\AcceleratorTable;
use Drift\Platform\Clipboard;
use Drift\Widget\Element;

/**
 * **输入域端口**：`InputRouter` / `InteractionRuntime` / `TextEditingBridge` 经它摸宿主。
 *
 * ```text
 * focus() / root()   —— 现读树状态（挂载前为 null，片每次现取不缓存）
 * dispatch()         —— 激活语义要派命令（@api，应用已有）
 * accelerators()     —— 加速键表（@api，应用已有）
 * clipboard()        —— 编辑命令的剪贴板口子（走应用覆写点）
 * ```
 *
 * ★ 第 6 步立时有 8 个口子；**第 8 步起浮层四口子移除**（`overlays()` /
 *   `dismissOverlay()` / `showMenu()` / `toggleWidgetPanel()`）—— 浮层栈的
 *   Owner 换成 {@see OverlayManager}，InputRouter 改经构造参数直连它
 *   （片间组合，同 `ScrollInputRouter` / `TextEditingBridge` 的口径）。
 * ★ **为什么是 getter 而不是构造期传值**：焦点 / 根都是"挂载后才有、重建会换"
 *   的状态（同 `FocusReadHost` 第 4 步立的口径）—— 构造期传一份副本就会陈旧。
 * ★ 输入域合成一个端口后，只读焦点链的片（`ScrollInputRouter`）仍只收
 *   {@see FocusReadHost} 这一窄面：接口宽度就是能力授予，滚动片不该拿到剪贴板。
 *
 * @internal S1 的拆分片接口 —— 不是应用契约
 */
interface InputHost extends FocusReadHost
{
    public function root(): ?Element;

    public function dispatch(string $name, ?CommandArg $arg = null): bool;

    public function accelerators(): AcceleratorTable;

    public function clipboard(): ?Clipboard;
}
