<?php
declare(strict_types=1);

namespace Drift\Input;

/**
 * 托盘激活动作 —— C++ 桥 `toArray()` 输出的 `action` 字符串就是这里的 `value`。
 *
 * ★ `value` 是跨语言 wire 协议（同 `PointerPhase` 的 ABI 纪律）：改一个值必须同时
 *   改 `cpp-src/win32/drift_win32.cc` 的 `kEvTray` 分支，协议对账测试会咬红。
 *
 * @api
 */
enum TrayActivation: string
{
    case Click = 'click';
    case DoubleClick = 'double-click';
    case Context = 'context';
}
