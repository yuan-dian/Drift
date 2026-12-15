#pragma once

#include <windows.h>

namespace drift {
namespace win32 {

/**
 * 托盘激活入队（由 `tray.cc` 的隐藏顶层 helper 窗过程调；UI 线程）。
 *
 * @param int action 0 = click / 1 = double-click / 2 = context
 */
void enqueueTrayActivation(int action);

/**
 * 托盘菜单项被选中（同上；由 `TrackPopupMenuEx` 的返回值入队）。
 *
 * @param int index 菜单项下标（来自 `drift_win_tray_set_menu` 的顺序）
 */
void enqueueTrayMenu(int index);

}  // namespace win32
}  // namespace drift
