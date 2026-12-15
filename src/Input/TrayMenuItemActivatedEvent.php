<?php
declare(strict_types=1);

namespace Drift\Input;

/**
 * 托盘右键菜单的某一项被选中（原生菜单点击后经泵回传）。
 *
 * ★ `id` 是 `Tray::setMenu()` 下发时每项自带的稳定身份（框架分配，菜单内唯一）——
 *   不是列表下标。壳里过滤 / 重排 / 插项不会让回灌落到别的回调上。
 * ★ 与 `TrayActivatedEvent` 分开：菜单项是数据不是「激活方式」，不塞进
 *   `TrayActivation` 的封闭枚举（A241）。
 *
 * @api
 */
final readonly class TrayMenuItemActivatedEvent implements InputEvent
{
    public function __construct(public int $id)
    {
    }
}
