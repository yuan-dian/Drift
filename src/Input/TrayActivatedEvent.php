<?php
declare(strict_types=1);

namespace Drift\Input;

/**
 * 托盘图标被激活（左键 / 双击 / 右键）。
 *
 * ★ 托盘是应用级（无窗口归属），事件走窗口级系统事件通道，由
 *   `Application::onTrayActivated()` 接收（默认空实现）。
 * ★ `action` 是强类型：C++ 桥的字符串在 `Win32Platform::translate()` 一处解析，
 *   未知值在那里报 Diagnostic 并丢弃，不会带着野字符串流到应用层。
 *
 * @api
 */
final readonly class TrayActivatedEvent implements InputEvent
{
    public function __construct(public TrayActivation $action = TrayActivation::Click)
    {
    }
}
