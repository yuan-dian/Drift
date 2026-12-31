"""X11 应用真机门：启动 ELF，抓真实窗口像素，注入关窗，交给公共判据。

    python tools/probe-x11.py <elf> [--title "Hello Drift"] [--size 640x400]

与 Windows 的 probe-window.py 同构：采集层不同（XGetImage / xwininfo / WM_DELETE_WINDOW），
判定层是同一份 `probe_app_contract.judge`。所以"应用能不能真跑"这条契约两岸一致。

判据见 probe-app-contract.py；本层额外观测 Skia 后端与字体就绪（Linux 特有两项）。
★ 后端必须真是 skia：产物过期退回软光栅时应用照样能画，只有读启动日志才能分出来。
"""

import atexit
import ctypes
import json
import os
import shutil
import struct
import subprocess
import sys
import tempfile
import time
import zlib

from probe_app_contract import judge
from probe_check import check, need, run
from probe_pixels import content_stats

x11 = ctypes.CDLL("libX11.so.6")
x11.XOpenDisplay.restype = ctypes.c_void_p
x11.XOpenDisplay.argtypes = [ctypes.c_char_p]
x11.XCloseDisplay.argtypes = [ctypes.c_void_p]
x11.XGetImage.restype = ctypes.c_void_p
x11.XGetImage.argtypes = [ctypes.c_void_p, ctypes.c_ulong, ctypes.c_int, ctypes.c_int,
                          ctypes.c_uint, ctypes.c_uint, ctypes.c_ulong, ctypes.c_int]
x11.XDestroyImage.argtypes = [ctypes.c_void_p]
x11.XInternAtom.restype = ctypes.c_ulong
x11.XInternAtom.argtypes = [ctypes.c_void_p, ctypes.c_char_p, ctypes.c_int]
x11.XSendEvent.restype = ctypes.c_int
x11.XSendEvent.argtypes = [ctypes.c_void_p, ctypes.c_ulong, ctypes.c_int,
                           ctypes.c_long, ctypes.c_void_p]


def find_window(title: str, timeout: float) -> int:
    """轮询 xwininfo -tree，找标题完全匹配的窗口 id。"""
    deadline = time.time() + timeout
    while time.time() < deadline:
        out = subprocess.run(["xwininfo", "-root", "-tree"], capture_output=True, text=True)
        for line in out.stdout.splitlines():
            if '"' + title + '"' in line:
                return int(line.split()[0], 16)
        time.sleep(0.1)

    return 0


def geometry(win: int):
    """返回客户区物理尺寸 `(w, h)`。"""
    out = subprocess.run(["xwininfo", "-id", hex(win)], capture_output=True, text=True, check=True)
    w = h = 0
    for line in out.stdout.splitlines():
        line = line.strip()
        if line.startswith("Width:"):
            w = int(line.split()[1])
        elif line.startswith("Height:"):
            h = int(line.split()[1])
    return w, h


def capture(win: int, w: int, h: int):
    """XGetImage(ZPixmap) → BGRA bytes → probe_pixels 的 RGB 统计。"""
    d = need(x11.XOpenDisplay(None), "XOpenDisplay 失败（DISPLAY 未就绪）")
    try:
        img = x11.XGetImage(d, win, 0, 0, w, h, 0xFFFFFFFF, 2)
        if not img:
            return None
        try:
            header = ctypes.string_at(ctypes.c_void_p(img), 96)
            pix = ctypes.cast(struct.unpack_from("Q", header, 16)[0], ctypes.POINTER(ctypes.c_ubyte))
            bpl = struct.unpack_from("i", header, 44)[0]
            bpp = struct.unpack_from("i", header, 48)[0]
            r_mask, _g_mask, b_mask = struct.unpack_from("QQQ", header, 56)
            byte_order = struct.unpack_from("i", header, 24)[0]
            if bpp != 32 or byte_order != 0:   # 0 = LSBFirst（x86/x64 恒为此值）
                return None
            # ★ 通道序：XImage mask 是 R=0xff0000/G=0xff00/B=0xff（位序），
            #   在小端内存里字节布局是 B,G,R,A —— 正好是 probe_pixels 吃的
            #   DIB BGRA 序，原样拷贝即可。历史上有过一次红蓝互换：那是**渲染侧**
            #   把 B 写进了 R 的位段，不是抓图侧；这里再交换一次会两次取反。
            #   用 masks 自证口径，不硬编码假设（踩过一次就不赌第二次）。
            if not (r_mask == 0xFF0000 and b_mask == 0xFF):
                return None
            rows = bytearray()
            for y in range(h):
                rows.append(0)  # probe_pixels 按 4B/px 顺序读，不用 PNG filter
                base = y * bpl
                for x in range(w):
                    i = base + x * 4
                    rows += bytes((pix[i], pix[i + 1], pix[i + 2], pix[i + 3]))
            return bytes(rows)
        finally:
            x11.XDestroyImage(img)
    finally:
        x11.XCloseDisplay(d)


def send_close(win: int) -> None:
    """发 WM_DELETE_WINDOW —— 与探针门同一条真实关窗路径。"""
    d = x11.XOpenDisplay(None)
    if not d:
        return
    try:
        atom = x11.XInternAtom(d, b"WM_DELETE_WINDOW", 0)
        buf = ctypes.create_string_buffer(192)
        struct.pack_into("i", buf, 0, 33)          # ClientMessage
        struct.pack_into("i", buf, 16, 1)          # format 32
        struct.pack_into("Q", buf, 24, d)
        struct.pack_into("Q", buf, 32, win)
        struct.pack_into("Q", buf, 40, atom)
        struct.pack_into("i", buf, 48, 32)
        struct.pack_into("Q", buf, 56, atom)
        x11.XSendEvent(d, win, 0, 0, buf)
        x11.XFlush(d)
    finally:
        x11.XCloseDisplay(d)


def main() -> int:
    argv = [a for a in sys.argv[1:] if not a.startswith("--")]
    opts = {}
    for a in sys.argv[1:]:
        if a.startswith("--") and "=" in a:
            k, v = a[2:].split("=", 1)
            opts[k] = v
    if not argv:
        print("用法: python tools/probe-x11.py <elf> [--title=...] [--size=640x400]")
        return 2

    elf = argv[0]
    title = opts.get("title", "Hello Drift")
    ew, eh = (int(v) for v in opts.get("size", "640x400").split("x"))
    log = os.environ.get("DRIFT_PROBE_LOG", "")

    observed = {
        "window": 0, "expect_size": (ew, eh), "scale": 1.0,
        "stats": {}, "source": "XGetImage", "exit_code": None,
    }
    win = 0
    env = dict(os.environ)
    # 与 probe_win.launch 同口径：持久化 / 单实例锁 / mailbox 整套指向临时 profile，
    # 不碰用户真实配置，也不受外层 shell 同名变量影响；退出清理。
    profile = tempfile.mkdtemp(prefix="drift-x11-probe-profile-")
    atexit.register(shutil.rmtree, profile, ignore_errors=True)
    env["DRIFT_PROFILE_DIR"] = profile
    with open(log or os.devnull, "w", encoding="utf-8", errors="replace") as logf:
        proc = subprocess.Popen([elf], stdout=logf, stderr=subprocess.STDOUT, env=env)
        try:
            win = find_window(title, float(os.environ.get("DRIFT_PROBE_TIMEOUT", "20")))
            observed["window"] = win
            if win:
                w, h = geometry(win)
                observed["size"] = (w, h)
                data = capture(win, w, h)
                if data is not None:
                    observed["stats"] = content_stats(data, w, h)

            # Skia / 字体：从启动日志读（应用真打印，不打桩）。
            # 子进程直接写 fd，不经 Python 缓冲；应用关窗后已冲刷，再读是安全的。
            if log and os.path.isfile(log):
                text = open(log, encoding="utf-8", errors="replace").read()
                if "[BACKEND]" in text:
                    observed["backend"] = text.split("[BACKEND]", 1)[1].split()[0].strip()
                if "[FONT]" in text:
                    observed["font_ready"] = "ready=1" in text.split("[FONT]", 1)[1].split("\n")[0]
        finally:
            if win:
                send_close(win)
            try:
                code = proc.wait(timeout=10)
            except subprocess.TimeoutExpired:
                proc.kill()
                code = proc.wait()
            observed["exit_code"] = code

    judge(observed, check)

    return 0


if __name__ == "__main__":
    sys.exit(run(main))
