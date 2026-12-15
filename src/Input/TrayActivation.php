<?php
declare(strict_types=1);

namespace Drift\Input;

/**
 * 托盘激活动作 —— C++ 桥 `toArray()` 输出的 `action` 字符串就是这里的 `value`。
 *
 * ★ `value` 是跨语言 wire 协议（同 `PointerPhase` 的 ABI 纪律）：改一个值必须同时
 *   改 Win32 的 `kEvTray` 分支与 macOS 的 `pushTrayActivation()` 字面量，
 *   协议对账测试会咬红漏改的一侧。
 *
 * @api
 */
enum TrayActivation: string
{
    case Click = 'click';
    case DoubleClick = 'double-click';
    case Context = 'context';
}
