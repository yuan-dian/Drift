"""冷启动 / 空闲 bench（黑盒，A+B+D 面板）：起 AOT 产物 → 量首帧时间线
→ 量 10s 空闲 CPU 与 RSS 峰值。只复用 ``probe_win`` 的起窗/抓图，不改产品代码。

    python tools/bench-coldstart.py --rounds 5 --idle 10 --out build/bench-coldstart.json
    python tools/bench-coldstart.py --only hello --rounds 2

口径（时间点都相对**进程创建**，取 GetProcessTimes 的 creation FILETIME 换算）：
  · 启动头   = 创建 → 窗口被 FindWindowW 找到（CreateWindowExW 完成）
  · 可见     = 创建 → IsWindowVisible 首次为真（show() 开始）
  · 首墨     = 创建 → 首个非白像素
  · 内容     = 创建 → 画面连续两次采样一致（防抓到贴屏中途的半帧）
  · 首帧体   = 窗口创建 → 首墨；上屏尾 = 首墨 → 内容帧
  1ms 轮询找窗 / 看可见，~5ms 抓一次客户区；**只在窗口可见后才抓图**
  （隐藏期窗口 DC 是黑/垃圾，读它没有意义）。
  · 空闲 CPU = 10s 窗口内 GetProcessTimes 的 kernel+user 增量 / 墙钟秒。
  · RSS 峰值 = GetProcessMemoryInfo.PeakWorkingSetSize。

★ 已知口径差异：Drift 两档用各自 Bootstrap 声明的客户区（hello 640×400 /
  showcase 960×640），图里统一 1280×800；本探针不发输入、不抢前台。
★ 本机（VM/远程会话）首次 ShowWindow 约 170–250ms（空白原生窗口同样如此），
  属 OS/DWM 成本，与框架无关；报告里单独列可见时刻，不要混进"首帧体"。
"""

import argparse
import ctypes
import json
import os
import statistics
import sys
import time
from ctypes import wintypes

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from probe_check import NotMeasured  # noqa: E402
from probe_win import ROOT, launch, grab, new_profile  # noqa: E402

kernel32 = ctypes.WinDLL("kernel32", use_last_error=True)
psapi = ctypes.WinDLL("psapi", use_last_error=True)
user32 = ctypes.WinDLL("user32", use_last_error=True)

PROCESS_QUERY_INFORMATION = 0x0400
PROCESS_VM_READ = 0x0010
WM_CLOSE = 0x0010
FT_TICKS_PER_SEC = 10_000_000.0
CONTENT_RATIO = 0.0005
POLL_S = 0.001

APPS = {
    "hello": ("Hello Drift", "640x400", "hello"),
    "showcase": ("Drift 示例台", "960x640", "showcase"),
}


class FILETIME(ctypes.Structure):
    _fields_ = [("low", wintypes.DWORD), ("high", wintypes.DWORD)]


class PMC(ctypes.Structure):
    _fields_ = [
        ("cb", wintypes.DWORD), ("PageFaultCount", wintypes.DWORD),
        ("PeakWorkingSetSize", ctypes.c_size_t), ("WorkingSetSize", ctypes.c_size_t),
        ("QuotaPeakPagedPoolUsage", ctypes.c_size_t), ("QuotaPagedPoolUsage", ctypes.c_size_t),
        ("QuotaPeakNonPagedPoolUsage", ctypes.c_size_t), ("QuotaNonPagedPoolUsage", ctypes.c_size_t),
        ("PagefileUsage", ctypes.c_size_t), ("PeakPagefileUsage", ctypes.c_size_t),
    ]


# ★ 逐条声明签名：缺省 c_int 会截断 64 位句柄（CPU/RSS 恒 0、找不到窗口）
kernel32.OpenProcess.argtypes = [wintypes.DWORD, wintypes.BOOL, wintypes.DWORD]
kernel32.OpenProcess.restype = wintypes.HANDLE
kernel32.CloseHandle.argtypes = [wintypes.HANDLE]
kernel32.GetProcessTimes.argtypes = [wintypes.HANDLE, ctypes.POINTER(FILETIME),
                                    ctypes.POINTER(FILETIME), ctypes.POINTER(FILETIME),
                                    ctypes.POINTER(FILETIME)]
kernel32.GetProcessTimes.restype = wintypes.BOOL
kernel32.GetSystemTimeAsFileTime.argtypes = [ctypes.POINTER(FILETIME)]
psapi.GetProcessMemoryInfo.argtypes = [wintypes.HANDLE, ctypes.POINTER(PMC), wintypes.DWORD]
psapi.GetProcessMemoryInfo.restype = wintypes.BOOL
user32.FindWindowW.argtypes = [wintypes.LPCWSTR, wintypes.LPCWSTR]
user32.FindWindowW.restype = wintypes.HWND
user32.IsWindow.argtypes = [wintypes.HWND]
user32.IsWindow.restype = wintypes.BOOL
user32.IsWindowVisible.argtypes = [wintypes.HWND]
user32.IsWindowVisible.restype = wintypes.BOOL
user32.PostMessageW.argtypes = [wintypes.HWND, wintypes.UINT, wintypes.WPARAM, wintypes.LPARAM]
user32.PostMessageW.restype = wintypes.BOOL


def ft_ticks(ft):
    return (ft.high << 32) | ft.low


def now_ft_ticks():
    ft = FILETIME()
    kernel32.GetSystemTimeAsFileTime(ctypes.byref(ft))
    return ft_ticks(ft)


def process_times(handle):
    """返回 (creation_ticks, kernel+user 累计毫秒)"""
    c, e, k, u = FILETIME(), FILETIME(), FILETIME(), FILETIME()
    if not kernel32.GetProcessTimes(handle, ctypes.byref(c), ctypes.byref(e),
                                    ctypes.byref(k), ctypes.byref(u)):
        raise ctypes.WinError(ctypes.get_last_error())
    cpu_ms = (ft_ticks(k) + ft_ticks(u)) / 10000.0
    return ft_ticks(c), cpu_ms


def mem_mb(handle):
    pmc = PMC()
    pmc.cb = ctypes.sizeof(PMC)
    if not psapi.GetProcessMemoryInfo(handle, ctypes.byref(pmc), pmc.cb):
        raise ctypes.WinError(ctypes.get_last_error())
    return pmc.PeakWorkingSetSize / 1048576.0, pmc.WorkingSetSize / 1048576.0


GRID_STEP = 4


def grid_stats(data, w, h, step=None):
    """网格采样：返回 (非白比例, 颜色数)。只采 ~w*h/step² 点，避开全图遍历。"""
    step = GRID_STEP if step is None else step
    nonwhite = 0
    colors = set()
    ys = range(0, h, step)
    xs = range(0, w, step)
    for y in ys:
        base = y * w * 4
        for x in xs:
            i = base + x * 4
            color = (data[i + 2], data[i + 1], data[i])
            if color != (255, 255, 255):
                nonwhite += 1
                colors.add(color)
    total = len(ys) * len(xs)
    return (nonwhite / total if total else 0.0), len(colors)


def wait_timeline(title, proc, timeout=20.0):
    """1ms 轮询四个点；返回 (hwnd, w, h, 时间点字典)。时间都是 perf_counter 秒。"""
    deadline = time.perf_counter() + timeout
    hwnd = 0
    t_window = t_visible = t_ink = t_content = None
    prev_data = None
    prev_t = None
    prev_content = False
    w = h = 0
    while time.perf_counter() < deadline:
        if proc.poll() is not None:
            raise NotMeasured(
                f"进程在首帧完成前退出了（退出码 {proc.returncode}）—— "
                f"通常是 PHPRC / opcache 或产物过期"
            )
        if not hwnd:
            hwnd = user32.FindWindowW(None, title)
            if not hwnd:
                time.sleep(POLL_S)
                continue
            t_window = time.perf_counter()
            continue
        if t_visible is None:
            if not user32.IsWindowVisible(hwnd):
                time.sleep(POLL_S)
                continue
            t_visible = time.perf_counter()
        try:
            w, h, data = grab(hwnd)
        except NotMeasured:
            time.sleep(POLL_S)
            continue
        ratio, colors = grid_stats(data, w, h)
        now = time.perf_counter()
        content = ratio > CONTENT_RATIO and colors >= 2
        if content and t_ink is None:
            t_ink = now
        if content and prev_content and data == prev_data:
            # 连续两帧一致：取前一次的时刻（第一帧真正出现的时刻）
            t_content = prev_t
            break
        prev_data, prev_t, prev_content = data, now, content
        time.sleep(0.005)
    return hwnd, w, h, {
        "window": t_window, "visible": t_visible, "ink": t_ink, "content": t_content,
    }


def measure(app, idle_s):
    title, expect_viewport, _ = APPS[app]
    # ★ 窗口状态隔离由 `launch` 的临时 profile 保证：每轮新建 `DRIFT_PROFILE_DIR`，
    #   不会还原上次最大化/拖大的尺寸。
    proc = None
    handle = None
    try:
        proc = launch(os.path.join(ROOT, app + ".exe"),
                      env_extra={"DRIFT_PROFILE_DIR": new_profile()})
        handle = kernel32.OpenProcess(PROCESS_QUERY_INFORMATION | PROCESS_VM_READ, False, proc.pid)
        created_ticks, _ = process_times(handle)
        # 锚点：把进程创建的 FILETIME 映射到 perf_counter 域
        anchor_ft = now_ft_ticks()
        anchor_perf = time.perf_counter()
        t_create = anchor_perf - (anchor_ft - created_ticks) / FT_TICKS_PER_SEC

        hwnd, w, h, marks = wait_timeline(title, proc)
        _, cpu_at_content = process_times(handle)

        # 首帧后留 0.5s 让初始化/动画尾收口，再进 10s 稳态窗口
        time.sleep(0.5)
        _, cpu_a = process_times(handle)
        wall_a = time.perf_counter()
        time.sleep(idle_s)
        _, cpu_b = process_times(handle)
        wall_b = time.perf_counter()
        rss_peak, rss_end = mem_mb(handle)

        user32.PostMessageW(hwnd, WM_CLOSE, 0, 0)
        proc.wait(timeout=5)
        # 等窗口句柄真正消失，否则下一轮 FindWindowW 会抓到正在销毁的同名旧窗
        for _ in range(50):
            if not user32.IsWindow(hwnd):
                break
            time.sleep(0.02)

        def rel(t):
            return round((t - t_create) * 1000, 1) if t is not None else None

        result = {
            "app": app,
            "pid": proc.pid,
            "viewport": f"{w}x{h}",
            "viewport_ok": f"{w}x{h}" == expect_viewport,
            "exit_code": proc.returncode,
            "window_ms": rel(marks["window"]),
            "visible_ms": rel(marks["visible"]),
            "ink_ms": rel(marks["ink"]),
            "content_ms": rel(marks["content"]),
            "cpu_ms_at_content": round(cpu_at_content, 1),
            "idle_cpu_ms_per_s": round((cpu_b - cpu_a) / (wall_b - wall_a), 2),
            "rss_peak_mb": round(rss_peak, 1),
            "rss_end_mb": round(rss_end, 1),
        }
        result["startup_head_ms"] = result["window_ms"]
        result["first_body_ms"] = (round(result["ink_ms"] - result["window_ms"], 1)
                                   if result["ink_ms"] is not None and result["window_ms"] is not None else None)
        result["tail_ms"] = (round(result["content_ms"] - result["ink_ms"], 1)
                             if result["ink_ms"] is not None and result["content_ms"] is not None else None)
        return result
    finally:
        if handle:
            kernel32.CloseHandle(handle)
        if proc is not None and proc.poll() is None:
            proc.terminate()
            proc.wait(timeout=5)


def med(values):
    vals = [v for v in values if v is not None]
    return round(statistics.median(vals), 1) if vals else None


def summarize(runs):
    out = {}
    for app in APPS:
        rows = [r for r in runs if r["app"] == app]
        if not rows:
            continue
        good = [r for r in rows if r["viewport_ok"]]
        rows = good or rows   # 有合格轮就只算合格的，全不合格才退回全部并在报告里标脏
        out[app] = {
            "n": len([r for r in runs if r["app"] == app]),
            "n_valid": len(good),
            "exit_codes": sorted({r["exit_code"] for r in rows}),
            "window_ms_med": med([r["window_ms"] for r in rows]),
            "visible_ms_med": med([r["visible_ms"] for r in rows]),
            "visible_frame_ms_med": med([r["ink_ms"] for r in rows]),
            "content_frame_ms_med": med([r["content_ms"] for r in rows]),
            "startup_head_ms_med": med([r["startup_head_ms"] for r in rows]),
            "first_body_ms_med": med([r["first_body_ms"] for r in rows]),
            "tail_ms_med": med([r["tail_ms"] for r in rows]),
            "idle_cpu_ms_per_s_med": med([r["idle_cpu_ms_per_s"] for r in rows]),
            "rss_peak_mb_med": med([r["rss_peak_mb"] for r in rows]),
        }
    return out


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--rounds", type=int, default=5)
    ap.add_argument("--idle", type=float, default=10.0)
    ap.add_argument("--grid-step", type=int, default=4)
    ap.add_argument("--only", choices=sorted(APPS))
    ap.add_argument("--out", default="build/bench-coldstart.json")
    args = ap.parse_args()

    global GRID_STEP
    GRID_STEP = args.grid_step
    apps = [args.only] if args.only else list(APPS)
    runs = []
    try:
        for r in range(args.rounds):
            # 交替顺序：偶数轮 hello→showcase，奇数轮反过来，抵消系统级漂移
            order = apps if r % 2 == 0 else list(reversed(apps))
            for app in order:
                row = measure(app, args.idle)
                runs.append(row)
                print(json.dumps(row, ensure_ascii=False), flush=True)
    finally:
        report = {"spec": {"rounds": args.rounds, "idle_s": args.idle,
                           "grid_step": args.grid_step, "zero_point": "process creation FILETIME"},
                  "runs": runs, "median": summarize(runs)}
        path = os.path.join(ROOT, args.out)
        with open(path, "w", encoding="utf-8") as fh:
            json.dump(report, fh, ensure_ascii=False, indent=2)
        print("\n=== 中位 ===")
        print(json.dumps(report["median"], ensure_ascii=False, indent=2))
        print(f"\n写入 {path}")


if __name__ == "__main__":
    main()
