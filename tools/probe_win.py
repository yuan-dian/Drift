"""真机探针的 **Win32 唯一层** —— 启动 / 找窗 / 截图 / 真实输入 / 收尾。

★★ 存在的理由（2026-11-01，同一件事被写了五遍，其中三遍是错的）

  这一层原来散在 9 个探针里，各抄一份。抄出来的差异不是风格，是**真假**：

  | 探针 | 输入通道 | 后果 |
  |---|---|---|
  | 悬停探针（已删） | `SetCursorPos` + `mouse_event` | 对 |
  | `probe-scroll-diag.py`（已删） | 真的输入，但**不验前台** | 前台抢不到 ⇒ 假 SKIP |
  | 模态探针（已删） | 纯 `PostMessage`，光标都不挪 | **假红** |
  | `probe-uia.py` | 真光标 + 假消息，混着 | 半对，最贵的一种错 |
  | 滚动条探针（已删） | `PostMessage(WM_MOUSEWHEEL)` | **假红** |

  而 `PostMessage` 那条路已经被证伪过两次：它只让应用"知道"指针在哪，
  而 `TrackMouseEvent(TME_LEAVE)` 与 `ScrollBarFade::noteScroll()` 认的是
  **真实光标 / 真实消息** ⇒ 应用照常推进状态，画面却不变，探针报"一像素不动"。
  两次都白追了整轮。

  ⇒ 结论不是"提醒大家用真的"，是**把假的那条路删掉**：本模块只导出真实输入，
  `PostMessage` 连包装都不给。探针想再造一条假路，得自己 `ctypes` 重写一遍。

  ★ 2026-11-13 订正：这里原写的「那份 PHP 静态审计会红」已失效 —— 审计脚本
  已在 S4 显式退役（见 docs/guides/testing.md 的 `probe` 行，
  标为「已知缺口」），当前未 tracked，lint 也只扫 `.php` ⇒ 现在**没有机器判据**
  守这条，只剩「本模块不导出假通道」这一半。新增探针请手工核对输入只走这里的
  真实通道，别照旧文档去找已删的脚本。

★ 第二条纪律也落在这里：**真输入只送到前台窗口**。所以 `move/click/wheel`
  每次调用前都先验 `GetForegroundWindow() == hwnd`，不成立就抛
  `probe_check.NotMeasured`（= SKIP）。"输入没送到"从此不可能被写成"画面没变"。

★ 与成熟框架的对应：Playwright 只有**一个** `Input` domain，测试作者选不了
  "真发还是假发"；FlaUI / pyautogui 同理。本模块就是本仓的 `Input` domain。

★ 用法：

    from probe_win import App
    from probe_check import check, run

    def main():
        with App("showcase.exe", "Drift 示例台") as app:
            before = app.grab()
            app.click_nav("长列表 Big")
            ...
        return 0

    sys.exit(run(main))
"""

import atexit
import ctypes
import os
import subprocess
import sys
import tempfile
import time
from ctypes import wintypes

from probe_check import NotMeasured, check, run

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))

user32 = ctypes.WinDLL("user32", use_last_error=True)
gdi32 = ctypes.WinDLL("gdi32", use_last_error=True)
kernel32 = ctypes.WinDLL("kernel32", use_last_error=True)

# 句柄/BOOL 签名一次声明：默认 c_int 会把 64 位 HWND 截断（表现是"找不到窗口"）
user32.FindWindowW.argtypes = [wintypes.LPCWSTR, wintypes.LPCWSTR]
user32.FindWindowW.restype = wintypes.HWND
user32.IsWindow.argtypes = [wintypes.HWND]
user32.IsWindow.restype = wintypes.BOOL
user32.IsWindowVisible.argtypes = [wintypes.HWND]
user32.IsWindowVisible.restype = wintypes.BOOL
gdi32.BitBlt.argtypes = [wintypes.HDC, ctypes.c_int, ctypes.c_int, ctypes.c_int, ctypes.c_int,
                         wintypes.HDC, ctypes.c_int, ctypes.c_int, wintypes.DWORD]
gdi32.BitBlt.restype = wintypes.BOOL

SW_RESTORE = 9
WM_CLOSE = 0x0010
WHEEL_DELTA = 120
# 真实鼠标事件的 flag（`mouse_event` 的 dwFlags）
MOUSEEVENTF_LEFTDOWN = 0x0002
MOUSEEVENTF_LEFTUP = 0x0004
MOUSEEVENTF_RIGHTDOWN = 0x0008
MOUSEEVENTF_RIGHTUP = 0x0010
MOUSEEVENTF_WHEEL = 0x0800
# `keybd_event` 的 flag
KEYEVENTF_KEYUP = 0x0002


class BITMAPINFOHEADER(ctypes.Structure):
    _fields_ = [
        ("biSize", wintypes.DWORD), ("biWidth", wintypes.LONG), ("biHeight", wintypes.LONG),
        ("biPlanes", wintypes.WORD), ("biBitCount", wintypes.WORD), ("biCompression", wintypes.DWORD),
        ("biSizeImage", wintypes.DWORD), ("biXPelsPerMeter", wintypes.LONG), ("biYPelsPerMeter", wintypes.LONG),
        ("biClrUsed", wintypes.DWORD), ("biClrImportant", wintypes.DWORD),
    ]


# ─────────────────────────── 窗口 / 进程 ───────────────────────────

def launch(exe, args=(), cwd=None, env_extra=None, pipes=False):
    """起一个产物，并给它**必须的**运行环境。

    ★ `PHPRC` 指向一个 `opcache.enable=0` 的临时 ini：TypePHP 产物会拉起 opcache，
      而 ASLR 下 opcache 拒绝启动 ⇒ 进程秒退、`FindWindowW` 返回 0（不是报错）。
      这段环境设置原来在 9 个探针里各抄一份，其中两份写成 `encoding="ascii"`、
      七份 `utf-8` —— 内容一样纯属运气。

    `pipes=True` 把三条标准流接成管道，给走行协议的 worker 探针用；默认 False
    保持既有探针的继承语义（一个字节都不变）。
    """
    if not os.path.isfile(exe):
        raise NotMeasured(f"找不到 {exe} —— 先构建它（php tools/drift-build.php ...）")

    ini_dir = tempfile.mkdtemp(prefix="drift-run-")
    ini = os.path.join(ini_dir, "php.ini")

    # ★ 以**构建产物自己的运行时 ini** 为底，只覆盖 `opcache.enable`。
    #   以前这里只写 `opcache.enable=0` 一行 ⇒ AOT 产物缺 `extension=mbstring`
    #   ⇒ 启动即 Fatal，而且**退出码是 0**（`Errors::abort()` 的语义），
    #   表现为"窗口根本不出 / 客户区 0x0"，跟产品坏了一模一样。
    #   关 opcache 是必须的（ASLR 下它拒绝启动），但**不是为了裁掉扩展**。
    base = os.path.join(ROOT, "php.ini")
    lines = []
    if os.path.isfile(base):
        with open(base, encoding="utf-8") as fh:
            lines = [ln.rstrip() for ln in fh if ln.strip()]
    lines.append("opcache.enable=0")

    with open(ini, "w", encoding="utf-8") as fh:
        fh.write("\n".join(lines) + "\n")

    env = dict(os.environ)
    env["PHPRC"] = ini
    if env_extra:
        env.update(env_extra)

    streams = ({'stdin': subprocess.PIPE, 'stdout': subprocess.PIPE,
                'stderr': subprocess.PIPE} if pipes else {})
    return subprocess.Popen([exe, *args], cwd=cwd or ROOT, env=env, **streams)


def wait_window(title, proc=None, timeout=20.0, poll=0.02):
    """等窗口出来；进程先死就给**死因**，不是"找不到窗口"。"""
    deadline = time.time() + timeout
    while time.time() < deadline:
        hwnd = user32.FindWindowW(None, title)
        if hwnd:
            return hwnd
        if proc is not None and proc.poll() is not None:
            raise NotMeasured(
                f"进程在窗口出现前就退出了（退出码 {proc.returncode}）—— "
                f"通常是 PHPRC / opcache 或构建产物过期，不是窗口问题"
            )
        time.sleep(poll)

    raise NotMeasured(f"{timeout:.0f}s 内没等到窗口「{title}」")


def focus(hwnd):
    """把窗口顶到前台，**并确认真的到了**。返回 bool（不抛）。

    ★ `SetForegroundWindow` 对"非前台进程"会被系统**静默拒绝**（返回 0 也不报错）。
      解锁办法是把本线程的输入队列临时挂到目标线程上（`AttachThreadInput`），切完再摘。
    ★ 必须**回读** `GetForegroundWindow()` 确认：只信返回值是这里最贵的错
      （早先的 `probe-scroll-diag.py` 就只调不复核 ⇒ 抢不到前台时它报"滚轮没生效"，
      听起来像产品坏了）。
    """
    user32.ShowWindow(hwnd, SW_RESTORE)

    if user32.GetForegroundWindow() == hwnd:
        return True

    cur = kernel32.GetCurrentThreadId()
    fg = user32.GetForegroundWindow()
    if not fg:
        # 会话里**根本没有**前台窗口（桌面锁定 / 非交互会话 / 服务态运行）。
        # 这时 `SetForegroundWindow` 必然失败（实测 `GetLastError = 1400`），
        # 后面 40 次重试也全是空转 ⇒ 早点返回，让调用方把原因说准。
        return False

    target = user32.GetWindowThreadProcessId(fg, None)
    attached = False
    if target and target != cur:
        attached = bool(user32.AttachThreadInput(cur, target, True))

    try:
        for _ in range(40):
            user32.BringWindowToTop(hwnd)
            user32.SetForegroundWindow(hwnd)
            if user32.GetForegroundWindow() == hwnd:
                return True
            time.sleep(0.05)
    finally:
        if attached:
            user32.AttachThreadInput(cur, target, False)

    return False


def require_foreground(hwnd):
    """真输入的前置：窗口必须是前台，否则抛 `NotMeasured`。

    ★ 这是本模块存在的主要理由。真实按键/滚轮**只送到前台窗口**；不验就送，
      消息落在别的窗口上，而画面当然不变 —— 于是"输入没送到"被读成"产品坏了"。

    ★★ 两种"没前台"要分开报，因为**处置完全不同**：
      · 会话里**没有**前台窗口（`GetForegroundWindow() == 0`）⇒ 桌面锁定 /
        非交互会话，真实输入物理上送不到。换一台能看见桌面的机器，或在
        有人值守的会话里跑。
      · 有前台窗口但**抢不过来** ⇒ 被别的进程占着（前台锁），重试 / 切走再跑。
      合并成一句"抢不到前台"，下次还是得重查一遍。
    """
    if user32.GetForegroundWindow() == hwnd:
        return

    if not user32.GetForegroundWindow():
        raise NotMeasured(
            "这个会话没有前台窗口（桌面已锁定 / 非交互会话）—— 真实输入送不到任何窗口。"
            "把桌面解锁（或换一个有人值守的会话），或改用 `interactive=False` 的只读探针"
        )

    if not focus(hwnd):
        raise NotMeasured(
            "窗口抢不到前台（被别的进程占着）—— 真实输入会落到那个窗口上，先别测"
        )


# ─────────────────────────── 截图 ───────────────────────────

def client_size(hwnd):
    rect = wintypes.RECT()
    user32.GetClientRect(hwnd, ctypes.byref(rect))

    return rect.right - rect.left, rect.bottom - rect.top


def is_window(hwnd):
    """`IsWindow`（签名已在模块级声明）。"""
    return bool(user32.IsWindow(hwnd))


def grab(hwnd):
    """客户区截图 ⇒ `(w, h, data)`，data 是自顶向下 32bpp 行主序 BGRA。

    返回**元组**（不是对象）：调用方一律 `w, h, data = grab(hwnd)`，
    像素用 `probe_pixels.px(data, w, x, y)` 取 —— 那边已经有一份，别再造。
    """
    w, h = client_size(hwnd)
    if w <= 0 or h <= 0:
        raise NotMeasured(f"客户区尺寸异常 {w}x{h}（窗口最小化了？）")

    hdc = user32.GetDC(hwnd)
    mem = gdi32.CreateCompatibleDC(hdc)
    bmp = gdi32.CreateCompatibleBitmap(hdc, w, h)
    old = gdi32.SelectObject(mem, bmp)
    try:
        # ★ 失败必须抛：位图刚建出来是未初始化的，忽略返回值读回的是内存垃圾 ——
        #   冷启动抓首帧时会把它当成"已出内容"（实测假读数提前 ~200ms）。
        if not gdi32.BitBlt(mem, 0, 0, w, h, hdc, 0, 0, 0x00CC0020):
            raise NotMeasured("BitBlt 失败 —— 窗口表面尚未就绪")
        bi = BITMAPINFOHEADER()
        bi.biSize = ctypes.sizeof(BITMAPINFOHEADER)
        bi.biWidth = w
        bi.biHeight = -h          # 负 = 自顶向下（否则 y 是反的，扫出来的行全错位）
        bi.biPlanes = 1
        bi.biBitCount = 32
        buf = ctypes.create_string_buffer(w * h * 4)
        gdi32.GetDIBits(mem, bmp, 0, h, buf, ctypes.byref(bi), 0)
        return w, h, buf.raw
    finally:
        gdi32.SelectObject(mem, old)
        gdi32.DeleteObject(bmp)
        gdi32.DeleteDC(mem)
        user32.ReleaseDC(hwnd, hdc)


def grab_client(hwnd, flags=2):
    """客户区截图（`PrintWindow` 路径）⇒ `(w, h, data, ok)`，只用于 `grab()` 判不出内容时兜底（全白 / 纯色块）。

    ★ `grab()` 的 `BitBlt(GetDC)` 读的是窗口 GDI 表面。托管 runner 上窗口未必有可保留
      的桌面表面（非交互会话），读回全白；`PrintWindow` 会驱动一次重绘，不依赖表面保留。
    ★ `PrintWindow` 画的是**整个窗口**（含标题栏 / 边框），必须按 `ClientToScreen` 的
      偏移裁出客户区 —— 直接按客户区尺寸抓会把标题栏当成内容，白屏也能判绿。
    ★ 兼容位图用屏幕 DC 造：窗口 DC 在分层 / 不可见窗口上未必能造出可用位图。
    """
    user32.GetWindowRect.argtypes = [wintypes.HWND, ctypes.POINTER(wintypes.RECT)]
    user32.GetWindowRect.restype = wintypes.BOOL
    user32.ClientToScreen.argtypes = [wintypes.HWND, ctypes.POINTER(wintypes.POINT)]
    user32.ClientToScreen.restype = wintypes.BOOL
    user32.PrintWindow.argtypes = [wintypes.HWND, wintypes.HDC, wintypes.UINT]
    user32.PrintWindow.restype = wintypes.BOOL

    cw, ch = client_size(hwnd)
    if cw <= 0 or ch <= 0:
        raise NotMeasured(f"客户区尺寸异常 {cw}x{ch}（窗口最小化了？）")

    rect = wintypes.RECT()
    if not user32.GetWindowRect(hwnd, ctypes.byref(rect)):
        raise NotMeasured("GetWindowRect 失败 —— 拿不到整窗几何")
    ww, wh = rect.right - rect.left, rect.bottom - rect.top
    if ww < cw or wh < ch:
        raise NotMeasured(f"整窗 {ww}x{wh} 比客户区 {cw}x{ch} 还小 —— 几何异常")

    pt = wintypes.POINT(0, 0)
    if not user32.ClientToScreen(hwnd, ctypes.byref(pt)):
        raise NotMeasured("ClientToScreen 失败 —— 算不出客户区偏移")
    ox, oy = pt.x - rect.left, pt.y - rect.top
    if ox < 0 or oy < 0 or ox + cw > ww or oy + ch > wh:
        raise NotMeasured(f"客户区偏移 {ox},{oy} 超出整窗 {ww}x{wh} —— 几何异常")

    screen = user32.GetDC(None)
    mem = gdi32.CreateCompatibleDC(screen)
    bmp = gdi32.CreateCompatibleBitmap(screen, ww, wh)
    old = gdi32.SelectObject(mem, bmp)
    try:
        ok = bool(user32.PrintWindow(hwnd, mem, flags))   # 2=PW_RENDERFULLCONTENT，0=兼容旧路径
        bi = BITMAPINFOHEADER()
        bi.biSize = ctypes.sizeof(BITMAPINFOHEADER)
        bi.biWidth = ww
        bi.biHeight = -wh
        bi.biPlanes = 1
        bi.biBitCount = 32
        buf = ctypes.create_string_buffer(ww * wh * 4)
        gdi32.GetDIBits(mem, bmp, 0, wh, buf, ctypes.byref(bi), 0)
        raw = buf.raw
    finally:
        gdi32.SelectObject(mem, old)
        gdi32.DeleteObject(bmp)
        gdi32.DeleteDC(mem)
        user32.ReleaseDC(None, screen)

    out = bytearray(cw * ch * 4)
    for y in range(ch):
        src = ((oy + y) * ww + ox) * 4
        out[y * cw * 4:(y + 1) * cw * 4] = raw[src:src + cw * 4]

    return cw, ch, bytes(out), ok


def grab_screen(hwnd):
    """客户区截图（屏幕 DC 直接抓）⇒ `(w, h, data, ok)`，第三级兜底。

    ★ `BitBlt(GetDC(hwnd))` 读的是窗口自己的 GDI 表面；DWM 合成 / 无桌面表面时可能
      读回纯黑，而屏幕 DC 读的是合成后的桌面，能拿到窗口最终呈现的像素。只抓客户区
      （`ClientToScreen` 定位），不裁标题栏，避免把系统标题当内容。
    ★ `ok=False` 只表示这次没抓到，不伪造像素；调用方仍按同一 `content_stats` 判据。
    """
    user32.GetWindowRect.argtypes = [wintypes.HWND, ctypes.POINTER(wintypes.RECT)]
    user32.GetWindowRect.restype = wintypes.BOOL
    user32.ClientToScreen.argtypes = [wintypes.HWND, ctypes.POINTER(wintypes.POINT)]
    user32.ClientToScreen.restype = wintypes.BOOL

    cw, ch = client_size(hwnd)
    if cw <= 0 or ch <= 0:
        raise NotMeasured(f"客户区尺寸异常 {cw}x{ch}（窗口最小化了？）")
    pt = wintypes.POINT(0, 0)
    if not user32.ClientToScreen(hwnd, ctypes.byref(pt)):
        raise NotMeasured("ClientToScreen 失败 —— 屏幕兜底拿不到客户区原点")

    screen = user32.GetDC(None)
    mem = gdi32.CreateCompatibleDC(screen)
    bmp = gdi32.CreateCompatibleBitmap(screen, cw, ch)
    old = gdi32.SelectObject(mem, bmp)
    try:
        ok = bool(gdi32.BitBlt(mem, 0, 0, cw, ch, screen, pt.x, pt.y, 0x00CC0020))
        bi = BITMAPINFOHEADER()
        bi.biSize = ctypes.sizeof(BITMAPINFOHEADER)
        bi.biWidth = cw
        bi.biHeight = -ch
        bi.biPlanes = 1
        bi.biBitCount = 32
        bi.biCompression = 0  # BI_RGB
        buf = ctypes.create_string_buffer(cw * ch * 4)
        gdi32.GetDIBits(mem, bmp, 0, ch, buf, ctypes.byref(bi), 0)
        return cw, ch, buf.raw, ok
    finally:
        gdi32.SelectObject(mem, old)
        gdi32.DeleteObject(bmp)
        gdi32.DeleteDC(mem)
        user32.ReleaseDC(None, screen)


def to_screen(hwnd, x, y):
    """客户区坐标 ⇒ **屏幕**坐标。真输入只认屏幕坐标。"""
    pt = wintypes.POINT(int(x), int(y))
    user32.ClientToScreen(hwnd, ctypes.byref(pt))

    return pt.x, pt.y


def screen_to_client(hwnd, sx, sy):
    """屏幕坐标 ⇒ 客户区坐标（UIA 给的矩形是屏幕坐标，喂输入前要换回来）。

    ★ 两端必须是同一个语义：矩形若是客户区坐标、这里又换一次，就会**双重偏移**
      （2026-10-30 实测偏 108,131，点全落到窗口左上方的空白处）。
    """
    pt = wintypes.POINT(int(sx), int(sy))
    user32.ScreenToClient(hwnd, ctypes.byref(pt))

    return pt.x, pt.y


def dpr_of(hwnd) -> float:
    """该窗口所在显示器的缩放（96dpi = 1.0）；查不到按 1.0 算。

    ★ "客户区 == 声明尺寸 × dpr" 这一族判据都要它，原来 `probe-window.py` 与
      `probe-two-windows.py` 各写一份（后者连异常兜底注释都一样）。
    """
    try:
        user32.GetDpiForWindow.restype = wintypes.UINT
        user32.GetDpiForWindow.argtypes = [wintypes.HWND]

        return user32.GetDpiForWindow(hwnd) / 96.0
    except Exception:  # noqa: BLE001 —— 查不到按 1.0 算，调用方的容差会兜住
        return 1.0


# ─────────────────────────── 真实输入（唯一通道）───────────────────────────
#
# ★ 下面三个是**本仓唯一的输入实现**。它们都先验前台，且只走 `SetCursorPos` +
#   `mouse_event` —— 不提供 `PostMessage` 版本，见文件头。

def move(hwnd, x, y, settle=0.0):
    """把**系统光标**真移到客户区 (x,y)。

    ★ 不是伪造 `WM_MOUSEMOVE`：`TrackMouseEvent(TME_LEAVE)` 依据的是**真实光标
      位置**，伪造消息时应用照常推进悬停动画，但画面不变 ⇒ 悬停判据假红。
    """
    require_foreground(hwnd)
    sx, sy = to_screen(hwnd, x, y)
    user32.SetCursorPos(sx, sy)
    if settle > 0:
        time.sleep(settle)


def click(hwnd, x, y, settle=0.0):
    """真点击客户区 (x,y)。"""
    require_foreground(hwnd)
    sx, sy = to_screen(hwnd, x, y)
    user32.SetCursorPos(sx, sy)
    time.sleep(0.05)
    user32.mouse_event(MOUSEEVENTF_LEFTDOWN, 0, 0, 0, 0)
    time.sleep(0.05)
    user32.mouse_event(MOUSEEVENTF_LEFTUP, 0, 0, 0, 0)
    if settle > 0:
        time.sleep(settle)


def press(hwnd, x, y, settle=0.0):
    """按下左键并**保持**（不抬起）—— 用来拍"按下态"。

    ★ 与 `click()` 分开：`click` 是 down+up 一口气，中间的按下帧
      （`pressProgress` 从 0 爬到 1 的那两百来毫秒）根本拍不到。
    """
    require_foreground(hwnd)
    sx, sy = to_screen(hwnd, x, y)
    user32.SetCursorPos(sx, sy)
    time.sleep(0.05)
    user32.mouse_event(MOUSEEVENTF_LEFTDOWN, 0, 0, 0, 0)
    if settle > 0:
        time.sleep(settle)


def release(settle=0.0):
    """抬起左键（与 `press()` 配对）"""
    user32.mouse_event(MOUSEEVENTF_LEFTUP, 0, 0, 0, 0)
    if settle > 0:
        time.sleep(settle)


def wheel(hwnd, x, y, notches, settle=0.0):
    """真滚轮：`notches > 0` = **向下**滚（与"往后翻"同向）。

    ★ 伪造 `WM_MOUSEWHEEL` 走不到 `ScrollBarFade::noteScroll()` ⇒ 条从来没开始
      计算空闲，而画面看起来"滚过了"（内容确实动了）—— 淡出判据假红。
    ★ 调用方过去传的是 `delta`（±120），语义容易反；这里只收**格数**。
    """
    require_foreground(hwnd)
    sx, sy = to_screen(hwnd, x, y)
    user32.SetCursorPos(sx, sy)
    time.sleep(0.05)
    delta = -WHEEL_DELTA if notches > 0 else WHEEL_DELTA
    for _ in range(abs(int(notches))):
        user32.mouse_event(MOUSEEVENTF_WHEEL, 0, 0, delta, 0)
        time.sleep(0.05)
    if settle > 0:
        time.sleep(settle)


def key(hwnd, vk, settle=0.0):
    """按一次虚拟键（真实键盘事件）。

    ★ 与鼠标同一条纪律：只走 `keybd_event`，不伪造 `WM_KEYDOWN` —— 后者不经过
      `GetKeyboardState`，带修饰键的组合与 IME 全都对不上，而画面照样会动。
    ★ `keybd_event` 是**进程级**的：窗口不在前台，键就落到别人身上 ⇒ 先验前台。
    """
    require_foreground(hwnd)
    user32.keybd_event(vk, 0, 0, 0)
    time.sleep(0.02)
    user32.keybd_event(vk, 0, KEYEVENTF_KEYUP, 0)
    if settle > 0:
        time.sleep(settle)


def click_screen(sx, sy, right=False, settle=0.0):
    """真点击**屏幕坐标**（通知区图标 / 系统原生菜单这类不属于被测窗口的元素）。

    ★ 不验前台：目标不是被测窗口 —— 通知区与系统菜单按真实输入自会路由。
    """
    user32.SetCursorPos(int(sx), int(sy))
    time.sleep(0.05)
    user32.mouse_event(MOUSEEVENTF_RIGHTDOWN if right else MOUSEEVENTF_LEFTDOWN, 0, 0, 0, 0)
    time.sleep(0.05)
    user32.mouse_event(MOUSEEVENTF_RIGHTUP if right else MOUSEEVENTF_LEFTUP, 0, 0, 0, 0)
    if settle > 0:
        time.sleep(settle)


def _uia():
    """延迟加载 `probe-uia.py`（文件名带横线只能走 importlib）。

    ★ 必须在函数里加载：`probe-uia.py` 模块级 import 本模块，模块级加载会成环。
      缓存到 sys.modules 让 `click_by_name` / `click_by_id` 复用同一份。
    """
    mod = sys.modules.get("probe_uia")
    if mod is None:
        import importlib.util
        spec = importlib.util.spec_from_file_location("probe_uia", os.path.join(ROOT, "tools", "probe-uia.py"))
        mod = importlib.util.module_from_spec(spec)
        sys.modules["probe_uia"] = mod
        spec.loader.exec_module(mod)
    return mod


def click_by_name(hwnd, name, settle=0.0):
    """按 **UIA 语义名**定位控件并真点 —— 坐标是查出来的，不是记下来的。

    ★ 与 `click(x, y)` 的取舍：导航项按像素行号点时，插一页/重排一处，探针就静默
      点到别的页（画面还照样变，只是测的不是原来那页）。语义名是应用自己声明的，
      顺序变了也认得出来。UIA 原语复用 `probe-uia.py`，这里只做"查名字 → 换坐标 →
      走本模块唯一的真输入通道"。

    ★ 目标在滚动容器外时先滚到视口中部：`offscreen` 节点照样有几何（异步页导航项
      在侧栏 y=1241，客户区才 640），直接按那个坐标点会落到窗口外。滚轮位置取
      目标的 x —— 侧栏和内容是两套滚动容器，滚错地方目标永远进不了视口。
    """
    uia = _uia()
    api = uia.uia_create()
    walker = uia.walker(api)
    cw, ch = client_size(hwnd)
    rect = None

    for _ in range(12):
        root = uia.element_from_handle(api, hwnd)
        found = []

        def visit(elem):
            if uia.name_of(elem) == name:
                r = uia.rect_of(elem)
                if r.right - r.left > 0 and r.bottom - r.top > 0:
                    found.append(r)
                    return
            child = uia.child(walker, elem)
            while child:
                visit(child)
                child = uia.sibling(walker, child)

        visit(root)
        if not found:
            raise NotMeasured(f'UIA 树里没有可见的 {name!r}（先 python tools/probe-uia.py --dump 看真名）')

        r = found[0]
        cx_c, cy_c = screen_to_client(hwnd, (r.left + r.right) // 2, (r.top + r.bottom) // 2)
        # 滚到底时最后一项会停在 y≈531（客户区 640）——用"在客户区内"判可见，
        # 不能用"中部 12%~78%"，那会把已经可见的末项误判成还要继续滚。
        if 0 <= cx_c <= cw and 8 <= cy_c <= ch - 8:
            rect = r
            break
        step = 8 if cy_c > ch * 0.5 else -8
        wheel(hwnd, max(4, min(cx_c, cw - 4)), ch // 2, step)
        time.sleep(0.4)
    else:
        raise NotMeasured(f'{name!r} 在 UIA 树里，但滚不到视口中部')

    cx, cy = screen_to_client(hwnd, (rect.left + rect.right) // 2,
                              (rect.top + rect.bottom) // 2)
    click(hwnd, cx, cy, settle)


def click_by_id(hwnd, automation_id, settle=0.0):
    """按 **UIA AutomationId** 定位控件并真点 —— 身份由应用声明，与可见文案无关。

    ★ 与 `click_by_name()` 的分工：name 会随文案改（中英切换 / 措辞调整），
      AutomationId 是应用给控件的稳定 id（`NavEntry.id` 直接递下来）。导航项
      这类"测试要长期认得它"的控件走这里；两者各读各自属性、互不退化，
      这样改文案 / 改 id 的变异能分别被各自的判据咬到。
    ★ 找不到目标一律 `NotMeasured`（码 2）—— "没测到"不等于"没变化"。
    """
    uia = _uia()
    api = uia.uia_create()
    walker = uia.walker(api)
    root = uia.element_from_handle(api, hwnd)
    found = []

    def visit(elem):
        _, aid = uia.prop_of(elem, uia.UIA_AutomationIdPropertyId)
        if aid == automation_id:
            r = uia.rect_of(elem)
            if r.right - r.left > 0 and r.bottom - r.top > 0:
                found.append(r)
                return
        child = uia.child(walker, elem)
        while child:
            visit(child)
            child = uia.sibling(walker, child)

    visit(root)
    if not found:
        raise NotMeasured(
            f'UIA 树里没有可见的 AutomationId={automation_id!r}'
            '（先 python tools/probe-uia.py --dump 看应用是否声明）'
        )

    r = found[0]
    cx, cy = screen_to_client(hwnd, (r.left + r.right) // 2, (r.top + r.bottom) // 2)
    click(hwnd, cx, cy, settle)


def park_pointer():
    """把光标挪到屏幕角落，别让悬停态掺进后续截图。"""
    user32.SetCursorPos(5, 5)


# ─────────────────────────── 用户状态隔离 ───────────────────────────
#
# ★ 应用退出时会写 `%APPDATA%\<app>\window.state`（真实用户的窗口几何）。
#   探针要验的是**默认尺寸**，留着上次的几何会把正确行为判成 FAIL；
#   而"跑一次测试就把用户的窗口位置改掉"更不可接受。
#   ⇒ 起进程前挪开、收尾时原样还回去（`atexit` 兜异常路径）。
#   原来只有 `probe-window.py` 自己做这件事，其余 8 个探针都没做 —— 迟早出事。

def _state_path(app_name):
    appdata = os.environ.get("APPDATA")

    return os.path.join(appdata, app_name, "window.state") if appdata else None


class StateStash:
    def __init__(self, app_name):
        self.path = _state_path(app_name)
        self.saved = None
        self.done = False

    def take(self):
        if not self.path or not os.path.isfile(self.path):
            return
        with open(self.path, "rb") as fh:
            self.saved = fh.read()
        os.remove(self.path)

    def restore(self):
        if self.done or not self.path:
            return
        self.done = True
        if self.saved is None:
            if os.path.isfile(self.path):
                os.remove(self.path)
            return
        os.makedirs(os.path.dirname(self.path), exist_ok=True)
        with open(self.path, "wb") as fh:
            fh.write(self.saved)


# ─────────────────────────── 一个产物 = 一个 App ───────────────────────────

class App:
    """起产物 → 等窗 → （可选）抢前台 → 用 → 收尾。异常路径也保证不留进程。

    `interactive=False` 用于"只看不摸"的探针（量尺寸、投 `WM_CLOSE`）：它们
    不需要前台，抢前台反而会抢走用户正在用的窗口。
    """

    def __init__(self, exe, title, args=(), interactive=True, settle=0.6, timeout=20.0,
                 isolate_state=True, env_extra=None, state_name=None):
        self.exe = exe if os.path.isabs(exe) else os.path.join(ROOT, exe)
        self.title = title
        self.args = tuple(args)
        # dev 壳 / dev 运行器需要额外的运行期 env；不传时与原来逐字节一致。
        self.env_extra = env_extra
        self.interactive = interactive
        self.settle = settle
        self.timeout = timeout
        self.proc = None
        self.hwnd = None
        # ★ 状态文件按**应用名**命名（showcase.window），不是 exe 名。换运行形态
        #   （dev.exe / php.exe）时若按 exe 名隔离，隔离会落空 ⇒ 还原了上次的窗口
        #   尺寸，判据 ② 报「1130x640」，看起来像渲染不一致，其实只是状态没隔离。
        self._state = StateStash(state_name or os.path.splitext(os.path.basename(self.exe))[0]) \
            if isolate_state else None

    # ── 生命周期 ──
    def __enter__(self):
        if self._state is not None:
            self._state.take()
            atexit.register(self._state.restore)   # 崩了也要还回去
        self.proc = launch(self.exe, self.args, env_extra=self.env_extra)
        self.hwnd = wait_window(self.title, self.proc, self.timeout)
        if self.interactive:
            require_foreground(self.hwnd)
        time.sleep(self.settle)   # 首帧 + 首轮动画收口

        return self

    def __exit__(self, exc_type, exc, tb):
        self.close()

        return False

    def close(self, timeout=3.0):
        """先礼后兵：`WM_CLOSE` ⇒ 等 ⇒ `terminate`。"""
        if self.hwnd:
            user32.PostMessageW(self.hwnd, WM_CLOSE, 0, 0)
        if self.proc is not None:
            try:
                self.proc.wait(timeout=timeout)
            except Exception:
                self.proc.terminate()
                try:
                    self.proc.wait(timeout=timeout)
                except Exception:
                    pass
        if self._state is not None:
            self._state.restore()

    # ── 截图 / 输入（都转到模块函数，App 不另存一份逻辑）──
    def grab(self):
        return grab(self.hwnd)

    def size(self):
        return client_size(self.hwnd)

    def move(self, x, y, settle=0.0):
        move(self.hwnd, x, y, settle)

    def click(self, x, y, settle=0.0):
        click(self.hwnd, x, y, settle)

    def click_nav(self, nav_id, settle=0.0):
        """按侧栏导航项的稳定 id 定位（AutomationId，解文案锁）"""
        click_by_id(self.hwnd, nav_id, settle)

    def press(self, x, y, settle=0.0):
        press(self.hwnd, x, y, settle)

    def release(self, settle=0.0):
        release(settle)

    def wheel(self, x, y, notches, settle=0.0):
        wheel(self.hwnd, x, y, notches, settle)

    def park(self):
        park_pointer()


# ─────────────────────────── 量具自检 ───────────────────────────

def _selftest():
    """证明**这一层自己**能真把输入送进去 —— 否则下游探针的"没变"全是废话。

    做法：起示例台 → 点进「长列表 Big」（第 6 项）→ 真滚 3 格 → 内容区必须变。
    变不了有三种可能，输出里分得清：抢不到前台 / 点没落到导航 / 滚轮没生效。
    """
    def main():
        with App("showcase.exe", "Drift 示例台") as app:
            w, h = app.size()
            check("自检 · 客户区拿到了", w > 200 and h > 200, f"{w}x{h}")
            check("自检 · 窗口真在前台", user32.GetForegroundWindow() == app.hwnd)

            app.click_nav('big-list', settle=1.0)   # NavigationEntry.id，不是显示名（按名走 click_by_name）
            app.park()
            time.sleep(0.3)
            base = app.grab()[2]

            app.wheel(w // 2, h // 2, 3, settle=0.5)
            app.park()
            time.sleep(0.3)
            scrolled = app.grab()

            from probe_pixels import diff_count
            w2, h2, data = scrolled
            moved = diff_count(base, data, w2, 0, 60, int(w2 * 0.75), h2 - 40)
            check("自检 · 真滚轮让内容动了（否则下游判据全无意义）", moved > 50, f"changed={moved}")
        return 0

    return run(main)


if __name__ == "__main__":
    sys.exit(_selftest() if "--selftest" in sys.argv else 0)
