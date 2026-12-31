"""真机黑盒验证：启动一个应用 exe，找窗口、抓客户区像素、关窗。

    python tools/probe-window.py users        # 默认 users；也可 hello
    python tools/probe-window.py users 用户管理
    python tools/probe-window.py showcase --dev         # dev 壳（改 PHP 不用重编译）
    python tools/probe-window.py showcase --dev-runner  # 完整 drift-dev.php 运行器

三种形态共用这里的五条判据与 `App.close()` 的自动关窗：`--dev` / `--dev-runner`
是日常入口，`DRIFT_PROBE_EXE` / `DRIFT_PROBE_ARGS_JSON` / `DRIFT_PROBE_ENV_JSON`
留给自定义形态（显式 flag 覆盖环境变量）。`DRIFT_PROBE_SETTLE` 只放宽首帧等待，
不改任何判据。`--selftest-capture` 独立自检抓图兜底，不起窗口。

判据（五者缺一不可）：
  ① 找到窗口，标题 == Application::title()；
  ② 客户区尺寸 == Bootstrap 声明的逻辑尺寸；
  ③ 客户区有**非白像素**且不止一种颜色（白纸/纯色块会被判出来）。
     阈值只区分"画了"与"全白"，**不衡量内容多少**：hello 白底一行字实测 0.2%，
     users 带列表/顶条才 8.9%，拿 1% 当通用门槛会把正常的最小应用误判成空白窗。
  ④ **DPI 感知级别 == PER_MONITOR_AWARE_V2**（§6 / §24.1 #43）。★ 这条带**反例**：
     旧的 `SetProcessDPIAware()`（V1 = SYSTEM_AWARE=1）必须 FAIL —— 否则"跨屏不糊"
     这条判据就是空话（V1 进程跨屏会被系统位图拉伸，且收不到 `WM_DPICHANGED`）。
  ⑤ 关窗后**退出码 0**（2026-10-30 加）：引擎 shutdown 段曾有一次
     `php8ts.dll+0x24b30` 访问冲突（"窗口关得掉、画面也对，最后一步崩"），
     根因是组合根把应用对象图留到 shutdown 才释放。画面对了不算过，退出码也得是 0。

★ 本探针**不碰输入**（`interactive=False`）—— 它只量尺寸、颜色、DPI 感知级别。
  所以在桌面锁定 / 非交互会话里它照样能跑完，是这一层最好的"能跑通"证据。

★ 启动 / 截图 / 收尾 / 用户状态隔离全部走 `tools/probe_win.py`（唯一一份）。
  本文件原来自己抄了 `PHPRC` 临时 ini、`BitBlt`+`GetDIBits`、以及"先把
  `%APPDATA%\\<app>\\window.state` 挪开再还回去"那套 —— 前者 9 个探针各一份，
  后者只有这里做，其余 8 个都在改用户的窗口位置。现统一改为给子进程注入
  临时 `DRIFT_PROFILE_DIR`（A310），业务状态、激活 mailbox 与单实例锁一起隔离。
"""

import ctypes
import json
import os
import shutil
import sys
from ctypes import wintypes

from probe_app_contract import judge
from probe_pixels import content_stats
from probe_check import check, run
from probe_win import ROOT, App, grab, grab_client, grab_screen

DEV_ENTRY = os.path.join(ROOT, "dev", "dev-entry.php").replace("\\", "/")


def dev_profile(app: str, runner: bool):
    """dev 形态的启动参数；不另起进程管理，一律交给 probe_win.App。"""
    if runner:
        # drift-dev.php 自己设 DRIFT_DEV_ENTRY / PHPRC / PATH，这里只给应用名。
        return shutil.which("php") or "php", ["tools/drift-dev.php", "--no-watch", app], None
    return "dev.exe", [], {"DRIFT_DEV_ENTRY": DEV_ENTRY, "DRIFT_DEV_APP": app}

# Bootstrap 声明的客户区**逻辑**尺寸（判据 ② 的期望值）
LOGICAL = {
    "hello": (640, 400),
    "showcase": (960, 640),
    "tutorial": (720, 560),
    "users": (900, 640),
    # `examples/watermark/bin/Bootstrap.php` 的 WINDOW_WIDTH/HEIGHT
    "watermark": (960, 780),
}

# ★ 标题的唯一来源是 **`Application::title()`**（2026-10-30 裁决）：组合根给
#   `WindowSet::open()` 传 `null` ⇒ 用应用自己的；只有"同一个应用类开第二个
#   窗口"才在窗口这一层覆盖（`hello` 的第二窗）。
#   ⇒ 这张表里的值必须与各 `*Application::title()` **逐字相同**，
#     不一致的症状是 `FindWindowW` 返回 0（不是报错）。
TITLES = {
    "hello": "Hello Drift",
    "showcase": "Drift 示例台",
    "tutorial": "Drift 教程",
    "users": "用户管理",
    "watermark": "AI 图片处理工具",
}


def capture(hwnd):
    """抓客户区，返回 `(w, h, stats, source)`。

    主路径 `BitBlt(GetDC)`；判不出内容时依次试 `PrintWindow(2)`、`PrintWindow(0)`、
    屏幕 DC 直抓。托管 runner 上窗口 GDI 表面可能是全白或纯黑，而合成后的桌面有内容。
    兜底**不改判据**：每条路径都按同一 `content_stats` 判，白纸/纯色/抓取失败都不接管。
    ★ 不能用 `alt["nonwhite"] > stats["nonwhite"]` 比多少：主路径读到纯黑时 nonwhite 已满格，
      真正的文字只有几百像素，怎么比都小 ⇒ 兜底永远不生效，把「没抓到」报成「没画」。
    ★ 每次兜底都留一行日志；否则 CI 只知道「还是 BitBlt」，分不清是哪条路没抓到。
    """
    w, h, data = grab(hwnd)
    stats = content_stats(data, w, h)
    if stats["ok"]:
        return w, h, stats, "BitBlt"

    attempts = (
        ("PrintWindow", lambda: grab_client(hwnd, 2)),
        ("PrintWindow0", lambda: grab_client(hwnd, 0)),
        ("Screen", lambda: grab_screen(hwnd)),
    )
    for label, take in attempts:
        try:
            w2, h2, data2, ok = take()
        except Exception as exc:   # noqa: BLE001 —— 单条兜底失败就继续下一条
            print(f"    抓图兜底 {label}：异常 {type(exc).__name__}: {exc}")
            continue
        alt = content_stats(data2, w2, h2)
        usable = ok and alt["ok"]
        print(f"    抓图兜底 {label}：ok={ok} 非白={alt['nonwhite']} 色数={alt['colors']} 接管={usable}")
        if usable:
            return w2, h2, alt, label

    return w, h, stats, "BitBlt"


def capture_selftest() -> None:
    """证明 `capture()` 的三级兜底都按"有没有内容"接管。

    ★ 存在理由：主路径读到纯黑时 `nonwhite` 是满格，旧条件会把有效兜底永远挡掉；
      CI 还出现 `PrintWindow` 本身也读不到内容 ⇒ 必须继续试 flag=0 与屏幕 DC。
      这里用合成像素走真 `capture()`，不靠读源码或赌本机窗口。
    """
    from probe_check import check

    w = h = 4
    white = bytes((255, 255, 255, 0xFF)) * (w * h)
    black = bytes((0, 0, 0, 0xFF)) * (w * h)
    ink = bytearray(white)
    ink[0:4] = bytes((40, 35, 31, 0xFF))      # RGB(31,35,40)
    ink[4:8] = bytes((148, 145, 143, 0xFF))   # RGB(143,145,148)
    ink = bytes(ink)

    real_grab = globals()["grab"]
    real_grab_client = globals()["grab_client"]
    real_grab_screen = globals()["grab_screen"]
    try:
        globals()["grab"] = lambda hwnd: (w, h, black)
        globals()["grab_client"] = lambda hwnd, flags=2: (w, h, ink, True)
        globals()["grab_screen"] = lambda hwnd: (w, h, white, True)
        _, _, stats, source = capture(1)
        check("纯黑主路径能被 PrintWindow 的有效内容接管", source == "PrintWindow" and stats["ok"],
              f"source={source} ok={stats['ok']}")

        globals()["grab"] = lambda hwnd: (w, h, white)
        _, _, stats, source = capture(1)
        check("全白主路径仍能被 PrintWindow 接管", source == "PrintWindow" and stats["ok"],
              f"source={source} ok={stats['ok']}")

        globals()["grab"] = lambda hwnd: (w, h, black)
        globals()["grab_client"] = lambda hwnd, flags=2: (
            (w, h, white if flags == 2 else ink, True)
        )
        _, _, stats, source = capture(1)
        check("PrintWindow(2) 没内容时继续试 flag=0", source == "PrintWindow0" and stats["ok"],
              f"source={source} ok={stats['ok']}")

        globals()["grab_client"] = lambda hwnd, flags=2: (w, h, white, True)
        globals()["grab_screen"] = lambda hwnd: (w, h, ink, True)
        _, _, stats, source = capture(1)
        check("两路 PrintWindow 都没内容时继续试屏幕 DC", source == "Screen" and stats["ok"],
              f"source={source} ok={stats['ok']}")

        globals()["grab_client"] = lambda hwnd, flags=2: (w, h, black, True)
        globals()["grab_screen"] = lambda hwnd: (w, h, black, True)
        _, _, stats, source = capture(1)
        check("三路兜底都是纯色时不假绿", source == "BitBlt" and not stats["ok"],
              f"source={source} ok={stats['ok']}")

        globals()["grab_client"] = lambda hwnd, flags=2: (w, h, ink, False)
        globals()["grab_screen"] = lambda hwnd: (w, h, white, True)
        _, _, stats, source = capture(1)
        check("PrintWindow 报失败时不拿它的像素当证据", source == "BitBlt" and not stats["ok"],
              f"source={source} ok={stats['ok']}")

        globals()["grab"] = lambda hwnd: (w, h, ink)
        calls = []
        globals()["grab_client"] = lambda hwnd, flags=2: (calls.append(1) or (w, h, white, True))
        globals()["grab_screen"] = lambda hwnd: (calls.append(1) or (w, h, white, True))
        _, _, stats, source = capture(1)
        check("主路径已有内容时不白跑兜底", source == "BitBlt" and stats["ok"] and not calls,
              f"source={source} ok={stats['ok']} alt_calls={len(calls)}")
    finally:
        globals()["grab"] = real_grab
        globals()["grab_client"] = real_grab_client
        globals()["grab_screen"] = real_grab_screen


def dpr_of(hwnd) -> float:
    """该窗口所在显示器的缩放（96dpi = 1.0）；查不到按 1.0 算，判据容差会兜住。"""
    try:
        user32 = ctypes.WinDLL("user32", use_last_error=True)
        user32.GetDpiForWindow.restype = wintypes.UINT
        user32.GetDpiForWindow.argtypes = [wintypes.HWND]

        return user32.GetDpiForWindow(hwnd) / 96.0
    except Exception:  # noqa: BLE001
        return 1.0


def dpi_awareness(hwnd):
    """返回 `(awareness_int, is_v2)`。查不到就是 FAIL —— 不静默放过。

    `GetWindowDpiAwarenessContext(hwnd)` → 不透明 ctx；
    `GetAwarenessFromDpiAwarenessContext(ctx)` → 0=UNAWARE / 1=SYSTEM_AWARE(V1) /
    2=PER_MONITOR_AWARE。V1(system) 给 1，per-monitor(V1/V2) 都给 2 ⇒ 还要用
    `AreDpiAwarenessContextsEqual(ctx, PER_MONITOR_AWARE_V2)` 把 V2 从 V1 里分出来
    （V2 常量 = `(HANDLE)-4`）。
    """
    user32 = ctypes.WinDLL("user32", use_last_error=True)
    user32.GetWindowDpiAwarenessContext.restype = ctypes.c_void_p
    user32.GetWindowDpiAwarenessContext.argtypes = [wintypes.HWND]
    user32.GetAwarenessFromDpiAwarenessContext.restype = ctypes.c_int
    user32.GetAwarenessFromDpiAwarenessContext.argtypes = [ctypes.c_void_p]
    user32.AreDpiAwarenessContextsEqual.restype = wintypes.BOOL
    user32.AreDpiAwarenessContextsEqual.argtypes = [ctypes.c_void_p, ctypes.c_void_p]

    ctx = user32.GetWindowDpiAwarenessContext(hwnd)
    awareness = user32.GetAwarenessFromDpiAwarenessContext(ctx)
    is_v2 = bool(user32.AreDpiAwarenessContextsEqual(ctx, ctypes.c_void_p(-4)))

    return awareness, is_v2


def main() -> int:
    flags = {a for a in sys.argv[1:] if a.startswith("--")}
    positional = [a for a in sys.argv[1:] if not a.startswith("--")]
    app = positional[0] if positional else "users"
    title = positional[1] if len(positional) > 1 else TITLES.get(app, "Hello Drift")
    if "--dev" in flags and "--dev-runner" in flags:
        print("--dev 与 --dev-runner 只能选一个")
        return 2
    if "--selftest-capture" in flags:
        capture_selftest()
        return 0

    # 默认仍是 `<应用>.exe`；三种形态复用五条判据与自动关窗，不另起进程管理。
    exe = os.environ.get("DRIFT_PROBE_EXE", f"{app}.exe")
    args = json.loads(os.environ.get("DRIFT_PROBE_ARGS_JSON", "[]"))
    env_extra = json.loads(os.environ.get("DRIFT_PROBE_ENV_JSON", "null"))
    # 冷盘上系统字体目录扫描可能慢过默认 0.6s 首帧等待；门可以按需放宽等待，
    # 但"必须有非白像素"这条判据不变。
    settle = float(os.environ.get("DRIFT_PROBE_SETTLE", "0.6"))
    if flags & {"--dev", "--dev-runner"}:
        exe, args, env_extra = dev_profile(app, "--dev-runner" in flags)

    with App(exe, title, args=args, env_extra=env_extra, interactive=False,
             settle=settle) as win:
        hwnd = win.hwnd
        print(f"hwnd = {hwnd}  标题 = {title!r}")

        # 采集（本文件与 probe_win 负责），判定统一交给 probe_app_contract。
        cw, ch = win.size()
        want_w, want_h = LOGICAL.get(app, (cw, ch))
        dpr = dpr_of(hwnd)
        w, h, stats, source = capture(hwnd)
        print(f"  非白像素 = {stats['nonwhite']} / {w * h}  ({stats['ratio'] * 100:.1f}%)  抓图={source}")
        for (r, g, b), n in sorted(stats["distinct"].items(), key=lambda kv: -kv[1])[:6]:
            print(f"    rgb({r},{g},{b}) x {n}")
        if not stats["ok"]:
            print("  === 白窗诊断（只读，不改判据） ===")
            for d in (os.path.join(os.getcwd(), "fonts"),
                      os.path.join(os.getcwd(), "cpp", "fonts"),
                      os.path.join(ROOT, "cpp", "fonts")):
                files = [f for f in os.listdir(d) if f.lower().endswith((".ttf", ".ttc"))] if os.path.isdir(d) else []
                print(f"    字体目录 {d}: {files or '无'}")

        try:
            dpi = dpi_awareness(hwnd)
        except Exception as exc:   # noqa: BLE001 —— 查不到就是 FAIL
            print(f"  DPI 查询失败：{type(exc).__name__}: {exc}")
            dpi = (0, False)

        # 主动关窗后才能看退出码（`with` 退出时还会再关一次，是幂等的）。
        win.close()
        observed = {
            "window": hwnd, "size": (cw, ch), "expect_size": (want_w, want_h),
            "scale": dpr, "stats": stats, "source": source, "dpi": dpi,
            "exit_code": win.proc.returncode,
        }
        judge(observed, check)

    return 0


if __name__ == "__main__":
    sys.exit(run(main))
