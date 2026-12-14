// 单实例锁：命名 mutex 互斥 + 枚举窗口唤起。`Drift\Platform\InstanceLock` 的 Win32 实现。
//
// 两件事必须成对：**互斥**（谁是主）与**唤起**（后来者把主实例提到前台再退出）。
// 只做互斥 = 双击图标没反应，比多开更糟。
#include "string_conv.h"

#include <phpx.h>
#include <windows.h>
#include <map>
#include <string>

using namespace php;   // `String` 是 php::* —— ABI 入口 TU 必须自带

namespace {

/** 一个 id 的锁状态。句柄是值，拷进表后局部变量出作用域不影响。 */
struct Instance {
    HANDLE mutex = nullptr;
    HANDLE map = nullptr;
    DWORD pid = 0;          // 非主实例：读到的已有实例 pid（0 = 还没写）
    bool primary = false;
};

// ★ 按 id 缓存：同一 id 重复 acquire 必须幂等 —— 否则第二次调用会把自己
//   判成"已有实例"，症状是"第一次能起、第二次起不来"。
std::map<std::wstring, Instance> g_instances;

// `Local\` = 同一登录会话内可见：跨会话（另一用户 / 服务）互不影响，
// 与桌面应用的语义一致（`Global\` 会让两个用户抢同一把锁）。
std::wstring mutexName(const std::wstring &id) {
    return L"Local\\DriftInstance." + id;
}

std::wstring pidName(const std::wstring &id) {
    return L"Local\\DriftInstancePid." + id;
}

/** 读已有实例的 pid；0 = 还没写（主实例刚拿到锁、尚未落 pid）。 */
DWORD readPid(const std::wstring &id) {
    HANDLE map = OpenFileMappingW(FILE_MAP_READ, FALSE, pidName(id).c_str());
    if (map == NULL) {
        return 0;
    }
    DWORD pid = 0;
    void *view = MapViewOfFile(map, FILE_MAP_READ, 0, 0, sizeof(DWORD));
    if (view != nullptr) {
        pid = *(DWORD *)view;
        UnmapViewOfFile(view);
    }
    CloseHandle(map);
    return pid;
}

struct EnumCtx {
    DWORD pid;
    HWND found;
};

/**
 * 找"门面窗口"：该进程的、可见的、无 owner 的顶层窗口。
 *
 * ★ 跳过 owned 窗口：模态对话框会先被枚举到，把它提到前台等于只闪一下对话框。
 * ★ 跳过 `WS_EX_TOOLWINDOW`：托盘 / 提示类窗口不该被当成主窗口。
 */
BOOL CALLBACK enumTopLevel(HWND hwnd, LPARAM param) {
    EnumCtx *ctx = (EnumCtx *)param;

    DWORD pid = 0;
    GetWindowThreadProcessId(hwnd, &pid);
    if (pid != ctx->pid || !IsWindowVisible(hwnd)) {
        return TRUE;
    }
    if (GetWindow(hwnd, GW_OWNER) != nullptr) {
        return TRUE;
    }
    if ((GetWindowLongW(hwnd, GWL_EXSTYLE) & WS_EX_TOOLWINDOW) != 0) {
        return TRUE;
    }

    ctx->found = hwnd;
    return FALSE;   // 找到即停
}

} // namespace

Bool php_drift_win_instance_acquire(String id) {
    const std::wstring key = toWide(id);

    auto cached = g_instances.find(key);
    if (cached != g_instances.end()) {
        return Bool(cached->second.primary);
    }

    Instance state;

    // 不请求所有权（第二参数 FALSE）：这里只问"这个名字是否已存在"，
    // 所有权与 abandoned 语义（WAIT_ABANDONED）对本用途没有意义。
    state.mutex = CreateMutexW(nullptr, FALSE, mutexName(key).c_str());
    if (state.mutex == nullptr) {
        // 权限 / 资源耗尽 ⇒ 放行。宁可多开，也不要"起不来"。
        // ★ 缓存也必须记成 primary：否则第二次 acquire 命中缓存返回 primary=false，
        //   同一进程第一次放行、第二次被拒（自相矛盾）。
        state.primary = true;
        g_instances[key] = state;
        return Bool(true);
    }
    state.primary = (GetLastError() != ERROR_ALREADY_EXISTS);

    // pid 在拿锁这一刻就落盘，不等建窗 ⇒ 第二实例不需要等主实例"publish 窗口"。
    state.map = CreateFileMappingW(INVALID_HANDLE_VALUE, nullptr, PAGE_READWRITE, 0,
                                   sizeof(DWORD), pidName(key).c_str());
    if (state.map != nullptr) {
        void *view = MapViewOfFile(state.map, FILE_MAP_WRITE, 0, 0, sizeof(DWORD));
        if (view != nullptr) {
            if (state.primary) {
                *(DWORD *)view = GetCurrentProcessId();
            } else {
                state.pid = *(DWORD *)view;
            }
            UnmapViewOfFile(view);
        }
    }

    g_instances[key] = state;
    return Bool(state.primary);
}

Bool php_drift_win_instance_activate(String id) {
    const std::wstring key = toWide(id);

    DWORD pid = 0;
    auto cached = g_instances.find(key);
    if (cached != g_instances.end()) {
        pid = cached->second.pid;
    }

    // 主实例可能刚拿到锁、还没落 pid：有界重试（10 × 50ms）。
    for (int i = 0; i < 10 && pid == 0; i++) {
        Sleep(50);
        pid = readPid(key);
    }
    if (pid == 0) {
        return Bool(false);
    }

    EnumCtx ctx{pid, nullptr};
    EnumWindows(enumTopLevel, (LPARAM)&ctx);

    // 主实例拿到锁之后才建窗：窗口可能还没出来，同样有界重试。
    for (int i = 0; i < 10 && ctx.found == nullptr; i++) {
        Sleep(50);
        EnumWindows(enumTopLevel, (LPARAM)&ctx);
    }
    if (ctx.found == nullptr) {
        return Bool(false);
    }

    if (IsIconic(ctx.found)) {
        ShowWindow(ctx.found, SW_RESTORE);
    }

    // 前台锁：本进程是用户刚启动的，通常有 SetForegroundWindow 权限。
    // 失败不是错误 —— 退到任务栏闪烁，用户仍然看得到（不假装成功）。
    if (SetForegroundWindow(ctx.found)) {
        return Bool(true);
    }

    FLASHWINFO flash{};
    flash.cbSize = sizeof(FLASHWINFO);
    flash.hwnd = ctx.found;
    flash.dwFlags = FLASHW_ALL | FLASHW_TIMERNOFG;
    flash.uCount = 3;
    FlashWindowEx(&flash);
    return Bool(true);
}

void php_drift_win_instance_release(String id) {
    const std::wstring key = toWide(id);

    auto it = g_instances.find(key);
    if (it == g_instances.end()) {
        return;
    }
    if (it->second.map != nullptr) {
        CloseHandle(it->second.map);
    }
    if (it->second.mutex != nullptr) {
        CloseHandle(it->second.mutex);
    }
    g_instances.erase(it);
}
