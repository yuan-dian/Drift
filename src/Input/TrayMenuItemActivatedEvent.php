<?php
declare(strict_types=1);

namespace Drift\Input;

/**
 * 托盘右键菜单的某一项被选中（原生菜单点击后经泵回传）。
 *
 * ★ `index` = 该项在 `Tray::setMenu()` 列表里的下标（含分隔线，同序）；
 *   由 `AppShell` 查应用侧登记的回调并调用，应用不直接消费这条事件。
 * ★ 与 `TrayActivatedEvent` 分开：菜单项是数据不是「激活方式」，不塞进
 *   `TrayActivation` 的封闭枚举（A241）。
 *
 * @api
 */
final readonly class TrayMenuItemActivatedEvent implements InputEvent
{
    public function __construct(public int $index)
    {
    }
}
