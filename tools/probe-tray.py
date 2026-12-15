"""真机托盘 / 系统通知 / 右键菜单验证（A240 / A242 / A243）。

    python tools/probe-tray.py

★ 验什么（全是**壳外可观察**的证据，不看应用内部）：
  ① 点「安装托盘」后出现托盘 helper 窗（隐藏顶层 tool window，A243）且
     `Shell_NotifyIconGetRect` 给出通知区图标矩形（图标真加了）；
  ② 真左键点通知区图标 ⇒ 应用窗口出现 Snackbar（像素变化，A240 激活回灌）；
  ③ 真右键点通知区图标 ⇒ 弹出系统原生菜单 `#32768`（不是窗口内浮层），
     逐项读回文字 / 分隔线 / 勾选态，与 `setTrayMenu()` 下发一致；
     点「安静模式」后菜单重建为已勾选；点「移除托盘」后图标真的消失（下标回灌命中回调）；
  ④ 清空菜单后右键不再弹 `#32768`，回到 `context` 激活事件（Snackbar）；
  ⑤ 发通知后应用存活（气泡能否显示取决于系统通知设置，不在判据里）。

★ 不判「通知气泡画出来了」：Win10 通知是系统 UI，受专注助手 / 通知开关影响，
  本探针不 fake 系统状态，只证明调用没弄崩应用。

★ 输入全走 `probe_win` 的真输入通道（`click_by_name` / `click_screen`）。
"""

import ctypes
import sys
import time
from ctypes import wintypes

import probe_win as win
from probe_check import NotMeasured, check, run

ROOT = win.ROOT
APP = "showcase.exe"
TITLE = "Drift 示例台"
SINK_CLASS = "DriftTraySink"

user32 = win.user32

# 托盘图标标识（同 `notifyicon.h`）；uID 与 `tray.cc` 的 kTrayId 一致
user32.FindWindowW.argtypes = [wintypes.LPCWSTR, wintypes.LPCWSTR]
user32.FindWindowW.restype = wintypes.HWND
user32.SendMessageW.argtypes = [wintypes.HWND, wintypes.UINT, wintypes.WPARAM, wintypes.LPARAM]
user32.SendMessageW.restype = ctypes.c_ssize_t
user32.GetMenuStringW.argtypes = [wintypes.HMENU, wintypes.UINT, wintypes.LPWSTR,
                                  ctypes.c_int, wintypes.UINT]
user32.GetMenuStringW.restype = ctypes.c_int
user32.GetMenuState.argtypes = [wintypes.HMENU, wintypes.UINT, wintypes.UINT]
user32.GetMenuState.restype = wintypes.UINT
user32.GetMenuItemCount.argtypes = [wintypes.HMENU]
user32.GetMenuItemCount.restype = ctypes.c_int
user32.GetMenuItemRect.argtypes = [wintypes.HWND, wintypes.HMENU, wintypes.UINT,
                                   ctypes.POINTER(wintypes.RECT)]
user32.GetMenuItemRect.restype = wintypes.BOOL
user32.IsWindowVisible.argtypes = [wintypes.HWND]
user32.IsWindowVisible.restype = wintypes.BOOL
user32.GetForegroundWindow.argtypes = []
user32.GetForegroundWindow.restype = wintypes.HWND
user32.GetWindowLongPtrW.argtypes = [wintypes.HWND, ctypes.c_int]
user32.GetWindowLongPtrW.restype = ctypes.c_ssize_t

shell32 = ctypes.WinDLL("shell32", use_last_error=True)


class NOTIFYICONIDENTIFIER(ctypes.Structure):
    _fields_ = [
        ("cbSize", wintypes.DWORD),
        ("hWnd", wintypes.HWND),
        ("uID", wintypes.UINT),
        ("guidItem", ctypes.c_byte * 16),
    ]


shell32.Shell_NotifyIconGetRect.argtypes = [ctypes.POINTER(NOTIFYICONIDENTIFIER),
                                            ctypes.POINTER(wintypes.RECT)]
shell32.Shell_NotifyIconGetRect.restype = ctypes.c_long

MN_GETHMENU = 0x01E1
MF_BYPOSITION = 0x400
MF_GRAYED = 0x1
MF_CHECKED = 0x8
MF_SEPARATOR = 0x800
GWL_EXSTYLE = -20
WS_EX_TOOLWINDOW = 0x80

from probe_pixels import diff_count  # noqa: E402  （同目录脚本，sys.path 由脚本目录提供）


def sink_hwnd():
    return int(user32.FindWindowW(SINK_CLASS, None) or 0)


def icon_state(sink):
    """(hr, rect)：hr==0 图标可见（rect 是图标矩形）；hr==1(S_FALSE) 图标在溢出区
    （rect 是「通知 V 形」按钮）；hr<0 图标不存在（未装 / 已移除）。"""
    nid = NOTIFYICONIDENTIFIER()
    nid.cbSize = ctypes.sizeof(NOTIFYICONIDENTIFIER)
    nid.hWnd = sink
    nid.uID = 1
    rect = wintypes.RECT()
    hr = shell32.Shell_NotifyIconGetRect(ctypes.byref(nid), ctypes.byref(rect))

    return hr, (rect.left, rect.top, rect.right, rect.bottom)


def icon_exists(sink):
    return icon_state(sink)[0] >= 0


def wait_for(fn, timeout=2.0, step=0.05):
    deadline = time.time() + timeout
    while time.time() < deadline:
        value = fn()
        if value:
            return value
        time.sleep(step)

    return None


def popup_menu():
    return int(user32.FindWindowW("#32768", None) or 0)


def menu_handle(menu):
    return int(user32.SendMessageW(menu, MN_GETHMENU, 0, 0) or 0)


def menu_labels(hmenu):
    count = user32.GetMenuItemCount(hmenu)
    labels = []
    for i in range(count):
        buf = ctypes.create_unicode_buffer(128)
        user32.GetMenuStringW(hmenu, i, buf, 128, MF_BYPOSITION)
        labels.append(buf.value)

    return labels


def menu_states(hmenu):
    return [user32.GetMenuState(hmenu, i, MF_BYPOSITION) for i in range(user32.GetMenuItemCount(hmenu))]


def click_item(hmenu, index, owner, settle=0.5):
    rect = wintypes.RECT()
    if not user32.GetMenuItemRect(owner, hmenu, index, ctypes.byref(rect)):
        raise NotMeasured(f"GetMenuItemRect 拿不到第 {index} 项矩形")
    win.click_screen((rect.left + rect.right) // 2, (rect.top + rect.bottom) // 2, settle=settle)


def _center(rect):
    return (rect[0] + rect[2]) // 2, (rect[1] + rect[3]) // 2


def click_tray_icon(sink, right=False, settle=0.5):
    """真点托盘图标：可见 ⇒ 直接点；在溢出区 ⇒ 先点「通知 V 形」展开面板，
    展开后 `Shell_NotifyIconGetRect` 会给出图标本体矩形（hr==0），再点它。"""
    hr, rect = icon_state(sink)
    if hr < 0:
        raise NotMeasured("托盘图标不存在（Shell_NotifyIconGetRect 失败）")
    if hr == 1:
        # S_FALSE：图标在溢出区，rect 是展开按钮。面板开着时重复点会关掉它 ⇒ 先等稳定
        win.click_screen(*_center(rect), settle=0.6)
        opened = wait_for(lambda: icon_state(sink)[0] == 0, 1.5)
        if not opened:
            raise NotMeasured("点开溢出面板后仍拿不到图标矩形")
        _, rect = icon_state(sink)
    win.click_screen(*_center(rect), right=right, settle=settle)


def changed_pixels(app, action, settle=0.5):
    """跑 `action` 前后抓客户区，返回变化像素数（先停光标，排除悬停态干扰）。"""
    app.park()
    time.sleep(0.5)
    w, h, before = app.grab()
    action()
    time.sleep(settle)
    _, _, after = app.grab()

    return diff_count(before, after, w, 0, 0, w, h)


def main():
    with win.App(APP, TITLE, settle=0.8) as app:
        hwnd = app.hwnd

        print("· 进入「托盘与系统通知」页")
        win.click_by_name(hwnd, "托盘与系统通知", settle=1.0)
        check("页面 · 装载前壳里没有托盘 helper 窗", sink_hwnd() == 0)

        print("· 安装托盘")
        win.click_by_name(hwnd, "安装托盘（app）", settle=0.8)
        sink = wait_for(sink_hwnd, 2.0)
        check("托盘 · 壳体建出引导窗（DriftTraySink）", bool(sink))

        ex_style = user32.GetWindowLongPtrW(sink, GWL_EXSTYLE)
        visible = bool(user32.IsWindowVisible(sink))
        check(
            "托盘 · helper 窗是隐藏顶层 tool window（A243）",
            not visible and bool(ex_style & WS_EX_TOOLWINDOW),
            f"visible={visible} exStyle=0x{ex_style:x}",
        )

        state = wait_for(lambda: icon_state(sink) if icon_exists(sink) else None, 2.0)
        if not check("托盘 · Shell_NotifyIconGetRect 给出通知区图标矩形", state is not None):
            return 1
        hr, rect = state
        print(f"  图标矩形 = {rect}（hr={hr}，{'可见' if hr == 0 else '溢出区'}）")

        print("· 左键点通知区图标 ⇒ Snackbar")
        moved = changed_pixels(app, lambda: click_tray_icon(sink))
        check("激活 · 真点托盘图标让应用窗口出现变化（Snackbar）", moved > 500, f"changed={moved}")

        print("· 设置托盘菜单")
        win.click_by_name(hwnd, "设置托盘菜单", settle=0.8)

        print("· 右键点通知区图标 ⇒ 系统原生菜单")
        click_tray_icon(sink, right=True, settle=0.35)
        menu = wait_for(popup_menu, 1.5)
        if not check("菜单 · 弹出系统原生菜单 #32768（不是窗口内浮层）", bool(menu)):
            return 1

        fg = int(user32.GetForegroundWindow() or 0)
        check("菜单 · 菜单期间前台是隐藏顶层 helper 窗（A243 owner）", fg == sink,
              f"fg=0x{fg:x} sink=0x{sink:x}")

        hmenu = menu_handle(menu)
        check("菜单 · MN_GETHMENU 取到菜单句柄", bool(hmenu))
        labels = menu_labels(hmenu)
        check(
            "菜单 · 项与顺序 == setTrayMenu 下发列表",
            labels == ["显示提示", "安静模式", "", "发送 info 通知", "移除托盘"],
            f"labels={labels}",
        )
        states = menu_states(hmenu)
        check("菜单 · 第 3 项是分隔线（MF_SEPARATOR）", len(states) > 2 and bool(states[2] & MF_SEPARATOR),
              f"states={[hex(s) for s in states]}")
        check("菜单 · 初始「安静模式」未勾选", len(states) > 1 and not (states[1] & MF_CHECKED))

        print("· 点「安静模式」（下标 1）⇒ 回调切状态并重建菜单（已勾选）")
        click_item(hmenu, 1, sink)
        time.sleep(0.6)
        check("菜单 · 点完自动关闭", popup_menu() == 0)
        click_tray_icon(sink, right=True, settle=0.35)
        menu2 = wait_for(popup_menu, 1.5)
        checked = False
        if menu2:
            states2 = menu_states(menu_handle(menu2))
            checked = len(states2) > 1 and bool(states2[1] & MF_CHECKED)
            print("· 关闭菜单（点外面）")
            win.click_screen(5, 5, settle=0.4)
        check("菜单 · 重设后「安静模式」带 MF_CHECKED（回调改了应用状态）", checked)

        print("· 再右键，点「移除托盘」（下标 4）⇒ 图标应消失")
        click_tray_icon(sink, right=True, settle=0.35)
        menu3 = wait_for(popup_menu, 1.5)
        if not menu3:
            check("菜单 · 第二次右键仍弹出菜单", False)
            return 1
        click_item(menu_handle(menu3), 4, sink, settle=1.0)
        gone = wait_for(lambda: not icon_exists(sink), 2.0)
        check("菜单 · 选中项回调真的执行（托盘图标被移走）", bool(gone))

        print("· 重装托盘 + 设置菜单 + 清除菜单 ⇒ 右键回到 context")
        win.click_by_name(hwnd, "安装托盘（app）", settle=0.8)
        rect2 = wait_for(lambda: icon_state(sink) if icon_exists(sink) else None, 2.0)
        if not check("托盘 · 重装后图标回来", rect2 is not None):
            return 1
        win.click_by_name(hwnd, "设置托盘菜单", settle=0.8)
        win.click_by_name(hwnd, "清除托盘菜单", settle=0.8)

        app.park()
        time.sleep(0.5)
        w, h, before = app.grab()
        click_tray_icon(sink, right=True, settle=0.6)
        menu4 = popup_menu()
        _, _, after = app.grab()
        moved_ctx = diff_count(before, after, w, 0, 0, w, h)
        check("清空菜单 · 右键不再弹 #32768", menu4 == 0)
        check("清空菜单 · 右键回到 context 激活事件（Snackbar 出现）", moved_ctx > 500,
              f"changed={moved_ctx}")

        print("· 发送系统通知（只验证壳不崩 / 图标仍在）")
        win.click_by_name(hwnd, "发送 info 通知", settle=0.8)
        check("通知 · 调 Shell_NotifyIcon 后窗口仍在", bool(win.is_window(hwnd)))
        check("通知 · 托盘图标仍有效", wait_for(lambda: icon_exists(sink), 1.0) is not None)

    return 0


if __name__ == "__main__":
    sys.exit(run(main))
