/**
 * 托盘图标与系统通知：`Shell_NotifyIconW`（A240 / A241 / A245）。
 *
 * ★ 两者共用一枚通知区图标：Win32 的 `NIF_INFO` 气泡只能挂在已装图标上。
 *   未装托盘时发通知会自动补一个默认图标（tooltip 空）。
 * ★ 回调走隐藏顶层 helper 窗（`WS_EX_TOOLWINDOW`、不显示、不绑业务窗）：托盘是
 *   应用级，窗口关掉 / 重建后图标还在；顶层才能 `SetForegroundWindow` 当菜单
 *   owner（A243），也才能收到 `TaskbarCreated` 广播（消息专用窗收不到，同 Qt / Electron）。
 * ★ 回调协议 `NOTIFYICON_VERSION_4`（同 Qt）：`LOWORD(lParam)` 是事件、`HIWORD(lParam)`
 *   是图标 id、`wParam` 是锚点坐标。v0 的双击会发 `UP, DBLCLK, UP` ⇒ 两次 click，
 *   键盘激活还会被当成右键；v4 一并解决（双击后多出的 `NIN_SELECT` 用标志吞掉）。
 * ★ 壳里不跑 PHP：回调只把命名事件入队（`drift::win32::enqueueTrayActivation`）。
 */

#define NOMINMAX

#include "string_conv.h"

#include <phpx.h>
#include <windows.h>
#include <shellapi.h>
#include <cwchar>
#include <string>
#include <vector>

#include "tray.h"

#ifndef NIF_SHOWTIP
#define NIF_SHOWTIP 0x00000080
#endif

using namespace php;

namespace {

constexpr UINT kTrayId = 1;
constexpr UINT kTrayCallbackMsg = WM_APP + 7;
const wchar_t *const kTraySinkClass = L"DriftTraySink";

HWND g_sinkHwnd = NULL;
bool g_trayInstalled = false;

/** `TaskbarCreated` 广播消息（Explorer 重启后重加图标）；0 = 尚未注册 */
UINT g_taskbarCreatedMsg = 0;

/** 双击的第二次释放会再送一次 `NIN_SELECT`：吞掉它（同 Qt） */
bool g_ignoreNextSelect = false;

/** 最后一次成功安装的参数：Explorer 重启后按它重建图标 */
std::wstring g_lastTooltip;
std::string g_lastIcon;

struct TrayMenuItem {
    int id = 0;
    std::wstring label;
    bool enabled = true;
    bool checked = false;
    bool separator = false;
};

/** 下发的右键菜单（空 = 没设菜单；右键回到 `context` 激活事件） */
std::vector<TrayMenuItem> g_menuItems;

/** 菜单文字按字面显示：系统把单个 `&` 当助记符前缀，双写成 `&&` */
std::wstring literalMenuText(const std::wstring &text) {
    std::wstring out;
    out.reserve(text.size());
    for (wchar_t ch : text) {
        if (ch == L'&') {
            out.push_back(L'&');
        }
        out.push_back(ch);
    }
    return out;
}

bool addOrUpdateTray(const std::wstring &tooltip, const std::string &icon);

/**
 * 弹系统原生菜单（模态：菜单开着时帧停，与拖边框的系统模态循环同类）。
 * 选中项经 `TPM_RETURNCMD` 的返回值入队（id = 项自带的稳定 id，0 = 取消）；
 * 分隔线不设 id。坐标来自回调 `wParam`：鼠标 = 光标位置，键盘 = 图标左上角（同 Qt）。
 */
void showTrayMenu(int x, int y) {
    HMENU menu = CreatePopupMenu();
    if (menu == NULL) {
        return;
    }

    for (size_t i = 0; i < g_menuItems.size(); ++i) {
        const TrayMenuItem &item = g_menuItems[i];
        if (item.separator) {
            AppendMenuW(menu, MF_SEPARATOR, 0, NULL);
            continue;
        }
        UINT flags = MF_STRING;
        if (!item.enabled) {
            flags |= MF_GRAYED;
        }
        if (item.checked) {
            flags |= MF_CHECKED;
        }
        AppendMenuW(menu, flags, (UINT_PTR)item.id, literalMenuText(item.label).c_str());
    }

    // ★ 不先 SetForegroundWindow，点菜单外面不会消失（KB135788）；sink 是隐藏顶层窗
    //   （可以成为前台），弹完投 WM_NULL 收尾
    HWND owner = g_sinkHwnd;
    SetForegroundWindow(owner);
    int cmd = TrackPopupMenuEx(
        menu, TPM_RETURNCMD | TPM_RIGHTBUTTON, x, y, owner, NULL);
    PostMessageW(owner, WM_NULL, 0, 0);
    DestroyMenu(menu);

    if (cmd > 0) {
        drift::win32::enqueueTrayMenu(cmd);
    }
}

LRESULT CALLBACK traySinkProc(HWND hwnd, UINT msg, WPARAM wp, LPARAM lp) {
    // Explorer 重启：旧任务栏连图标一起销毁 ⇒ MODIFY 会失败，addOrUpdateTray 内部回退 ADD
    if (g_taskbarCreatedMsg != 0 && msg == g_taskbarCreatedMsg) {
        if (g_trayInstalled && !addOrUpdateTray(g_lastTooltip, g_lastIcon)) {
            g_trayInstalled = false;   // 失败留给下次 install / notify 重试
        }
        return 0;
    }

    if (msg == kTrayCallbackMsg) {
        // NOTIFYICON_VERSION_4：LOWORD(lParam) = 事件，HIWORD(lParam) = 图标 id
        switch (LOWORD(lp)) {
            case NIN_SELECT:
            case NIN_KEYSELECT:
                if (g_ignoreNextSelect) {
                    g_ignoreNextSelect = false;
                } else {
                    drift::win32::enqueueTrayActivation(0);
                }
                return 0;
            case WM_LBUTTONDBLCLK:
                g_ignoreNextSelect = true;
                drift::win32::enqueueTrayActivation(1);
                return 0;
            case WM_CONTEXTMENU:
                if (g_menuItems.empty()) {
                    drift::win32::enqueueTrayActivation(2);
                } else {
                    showTrayMenu((int)(short)LOWORD(wp), (int)(short)HIWORD(wp));
                }
                return 0;
            default:
                return 0;
        }
    }

    return DefWindowProcW(hwnd, msg, wp, lp);
}

HWND ensureSinkWindow() {
    if (g_sinkHwnd != NULL) {
        return g_sinkHwnd;
    }

    if (g_taskbarCreatedMsg == 0) {
        g_taskbarCreatedMsg = RegisterWindowMessageW(L"TaskbarCreated");
    }

    HINSTANCE instance = GetModuleHandleW(NULL);
    WNDCLASSEXW wc = {};
    wc.cbSize = sizeof(wc);
    wc.lpfnWndProc = traySinkProc;
    wc.hInstance = instance;
    wc.lpszClassName = kTraySinkClass;
    RegisterClassExW(&wc);   // 重复注册返回 0，无害

    // 隐藏顶层 helper 窗（不是 HWND_MESSAGE）：回调、菜单 owner、TaskbarCreated 广播共用。
    // WS_POPUP + WS_EX_TOOLWINDOW + 不显示 ⇒ 顶层能收广播 / 能设前台，又不进任务栏 / Alt+Tab
    g_sinkHwnd = CreateWindowExW(
        WS_EX_TOOLWINDOW, kTraySinkClass, L"", WS_POPUP, 0, 0, 0, 0, NULL, NULL, instance, NULL);

    // 提权进程默认挡掉 explorer（中完整性）的广播：显式放行（动态取，不抬 WINVER）
    if (g_sinkHwnd != NULL && g_taskbarCreatedMsg != 0) {
        typedef BOOL (WINAPI *ChangeFilterFn)(HWND, UINT, DWORD, void *);
        HMODULE user32 = GetModuleHandleW(L"user32.dll");
        auto fn = user32 == NULL ? NULL
            : (ChangeFilterFn)(void *)GetProcAddress(user32, "ChangeWindowMessageFilterEx");
        if (fn != NULL) {
            fn(g_sinkHwnd, g_taskbarCreatedMsg, 1 /* MSGFLT_ALLOW */, NULL);
        }
    }

    return g_sinkHwnd;
}

/**
 * 内置图标名 → HICON（按 `cx×cy` 取：托盘用小图标、气泡用大图标）；`app` 取 PE 的
 * MAINICON（与 `loadModuleIcon()` 同一条约定）。
 */
HICON trayIcon(const std::string &name, int cx, int cy) {
    if (name == "app") {
        HINSTANCE instance = GetModuleHandleW(NULL);
        HICON icon = (HICON)LoadImageW(instance, L"MAINICON", IMAGE_ICON, cx, cy, LR_SHARED);
        if (icon == NULL) {
            icon = (HICON)LoadImageW(instance, MAKEINTRESOURCEW(101), IMAGE_ICON, cx, cy, LR_SHARED);
        }
        if (icon != NULL) {
            return icon;
        }
    }

    const LPCWSTR id = name == "warn" ? MAKEINTRESOURCEW(32515)
        : (name == "error" ? MAKEINTRESOURCEW(32513) : MAKEINTRESOURCEW(32516));
    HICON sys = (HICON)LoadImageW(NULL, id, IMAGE_ICON, cx, cy, LR_SHARED);

    return sys != NULL ? sys : LoadIconW(NULL, id);
}

NOTIFYICONDATAW makeNid(HWND sink) {
    NOTIFYICONDATAW nid = {};
    nid.cbSize = sizeof(nid);
    nid.hWnd = sink;
    nid.uID = kTrayId;

    return nid;
}

/** 回调协议切到 v4：`NIM_ADD` 后必须调一次，`NIM_MODIFY` 不用（版本随图标保持） */
void setTrayVersion(HWND sink) {
    NOTIFYICONDATAW nid = makeNid(sink);
    nid.uVersion = NOTIFYICON_VERSION_4;
    Shell_NotifyIconW(NIM_SETVERSION, &nid);
}

void copyWide(wchar_t *dst, size_t cap, const std::wstring &src) {
    if (cap == 0) {
        return;
    }
    wcsncpy_s(dst, cap, src.c_str(), _TRUNCATE);
}

bool addOrUpdateTray(const std::wstring &tooltip, const std::string &icon) {
    HWND sink = ensureSinkWindow();
    if (sink == NULL) {
        return false;
    }

    NOTIFYICONDATAW nid = makeNid(sink);
    nid.uFlags = NIF_ICON | NIF_TIP | NIF_MESSAGE | NIF_SHOWTIP;
    nid.uCallbackMessage = kTrayCallbackMsg;
    nid.hIcon = trayIcon(icon, GetSystemMetrics(SM_CXSMICON), GetSystemMetrics(SM_CYSMICON));
    copyWide(nid.szTip, 128, tooltip);

    BOOL ok = FALSE;
    if (g_trayInstalled) {
        ok = Shell_NotifyIconW(NIM_MODIFY, &nid);
        if (!ok) {
            // 资源管理器重启会丢掉图标：NIM_MODIFY 失败时回退重新 ADD
            ok = Shell_NotifyIconW(NIM_ADD, &nid);
            if (ok) {
                setTrayVersion(sink);
            }
        }
    } else {
        ok = Shell_NotifyIconW(NIM_ADD, &nid);
        if (ok) {
            setTrayVersion(sink);
        }
    }
    if (ok) {
        g_trayInstalled = true;
        g_lastTooltip = tooltip;
        g_lastIcon = icon;
    }

    return ok != FALSE;
}

}  // namespace

Bool php_drift_win_tray_install(String tooltip, String icon) {
    std::string iconName(icon.data(), icon.length());

    return Bool(addOrUpdateTray(toWide(tooltip), iconName));
}

void php_drift_win_tray_remove() {
    if (g_sinkHwnd == NULL || !g_trayInstalled) {
        return;
    }

    NOTIFYICONDATAW nid = makeNid(g_sinkHwnd);
    Shell_NotifyIconW(NIM_DELETE, &nid);
    g_trayInstalled = false;
}

Bool php_drift_win_notify(String title, String body, String icon) {
    std::string iconName(icon.data(), icon.length());
    if (!g_trayInstalled) {
        // 气泡挂在托盘图标上：未装时补一个默认图标
        if (!addOrUpdateTray(std::wstring(), iconName)) {
            return Bool(false);
        }
    }

    NOTIFYICONDATAW nid = makeNid(g_sinkHwnd);
    nid.uFlags = NIF_INFO | NIF_SHOWTIP;
    copyWide(nid.szInfoTitle, 64, toWide(title));
    copyWide(nid.szInfo, 256, toWide(body));
    if (iconName == "warn") {
        nid.dwInfoFlags = NIIF_WARNING;
    } else if (iconName == "error") {
        nid.dwInfoFlags = NIIF_ERROR;
    } else if (iconName == "app") {
        nid.dwInfoFlags = NIIF_USER | NIIF_LARGE_ICON;
        // NIIF_LARGE_ICON 要 32px 大图标（与托盘的小图标分开取）
        nid.hBalloonIcon = trayIcon(iconName, GetSystemMetrics(SM_CXICON), GetSystemMetrics(SM_CYICON));
    } else {
        nid.dwInfoFlags = NIIF_INFO;
    }
    nid.uTimeout = 5000;

    return Bool(Shell_NotifyIconW(NIM_MODIFY, &nid) != FALSE);
}

Bool php_drift_win_tray_set_menu(Array items) {
    std::vector<TrayMenuItem> next;
    size_t n = items.count();
    next.reserve(n);
    for (size_t i = 0; i < n; i++) {
        Variant v = items.get((zend_ulong)i);
        if (!v.isArray()) {
            continue;
        }
        Array a = v;
        TrayMenuItem item;
        item.id = (int)a.get("id").toInt();
        item.label = toWide(String(std::string(a.get("label").toCString())));
        item.enabled = a.get("enabled").toBool();
        item.checked = a.get("checked").toBool();
        item.separator = a.get("separator").toBool();
        next.push_back(item);
    }
    g_menuItems.swap(next);

    return Bool(true);
}
