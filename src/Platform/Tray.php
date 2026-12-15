<?php
declare(strict_types=1);

namespace Drift\Platform;

/**
 * 托盘图标（壳服务，§5.1 纪律 2）。
 *
 * ★ 只有**一个**托盘图标（应用级，不是每窗口一个）⇒ 方法不收句柄：多图标是
 *   "每个通知一个图标"的形态，而 Drift 的通知模型（M5+）还没定，先不发明。
 *
 * ★ `install()` 返回 `bool` 而不是 `void`：托盘创建会因为"资源管理器还没起来"
 *   而失败（Windows 上有名的一类时序问题），调用方需要能决定"重试 / 降级到无托盘"。
 *
 * ★ 激活事件走 `Input\TrayActivatedEvent`（`click` / `double-click` / `context`），
 *   由 `Application::onTrayActivated()` 接收；托盘本身是应用级（无窗口归属）。
 * ★ 右键菜单是原生菜单（系统画、系统管交互），**不是**窗口内浮层：托盘可在所有窗口
 *   关掉/隐藏时存在，自绘浮层没有承载点。设了菜单后右键弹菜单，选中项经
 *   `Input\TrayMenuItemActivatedEvent` 回灌（带回该项的 `id`），此时不再发 `context`
 *   激活事件。
 *
 * @api platform
 */
interface Tray
{
    /**
     * 装上（或更新）托盘图标。
     *
     * @param string $icon 内置图标名（`app` / `info` / `warn` / `error`）——
     *        不收文件路径：托盘图标必须随 exe 走，指向外部文件会在安装后失效
     */
    public function install(string $tooltip, string $icon = 'app'): bool;

    /** 移除图标；**未装过不是错误**（幂等）。不动已设菜单（重装后菜单仍在，同 Qt）。 */
    public function remove(): void;

    /**
     * 设置右键菜单；**空数组 = 清除菜单**（右键回到 `context` 激活事件）。
     *
     * `true` = 已设置（壳里存下这份菜单，下次右键弹出）；`false` = 平台未实现菜单或
     * 系统拒绝 —— 此时菜单与已登记的回调都**不变**。
     *
     * ★ 项是**标量数组**（同 §5.1「只传标量」）：`id`（int）/ `label`（string）/
     *   `enabled`（bool）/ `checked`（bool）/ `separator`（bool）；五键都给
     *   （`onSelect` 回调不跨端口）。
     * ★ `id` 由框架分配、菜单内唯一且 >= 1（0 留给"取消"）：选中回灌的就是它，
     *   不靠位置下标 —— 壳侧跳过任意项也不移位。
     *
     * @param list<array{id: int, label: string, enabled: bool, checked: bool, separator: bool}> $items
     */
    public function setMenu(array $items): bool;
}
