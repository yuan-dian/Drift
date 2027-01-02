"""四场景帧时测量驱动（R3 / A287 触发判据回执）。

逐个场景写 `build/scenes.on` → 跑 `bench.exe`（AOT 产物）→ 读
`build/bench-scenes-<name>.txt`（页面文本）与 `.json`（回填进程资源）→ 按进程量
CPU / RSS（GetProcessTimes / GetProcessMemoryInfo，与 `tools/bench-coldstart.py` 同口径）→
汇总 `build/bench-scenes.txt`。

用法：
    python tools/bench-scenes.py                    # 全部四场景
    python tools/bench-scenes.py --scenes=scroll    # 只跑指定场景（逗号分隔）

场景：`anim4k` / `scroll` / `backdrop` / `multi`（定义见 dev/bench/src/Scenes.php）。
注意：`bench.exe` 必须是仓库根的新产物（`php tools/drift-build.php bench`）。
"""

import argparse
import ctypes
import json
import os
import subprocess
import sys
import time
from ctypes import wintypes

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
EXE = os.path.join(ROOT, "bench.exe")
OUT_TXT = os.path.join(ROOT, "build", "bench-scenes.txt")
SCENES = ("anim4k", "scroll", "backdrop", "multi")

kernel32 = ctypes.WinDLL("kernel32", use_last_error=True)
psapi = ctypes.WinDLL("psapi", use_last_error=True)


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


kernel32.OpenProcess.argtypes = [wintypes.DWORD, wintypes.BOOL, wintypes.DWORD]
kernel32.OpenProcess.restype = wintypes.HANDLE
kernel32.CloseHandle.argtypes = [wintypes.HANDLE]
kernel32.GetProcessTimes.argtypes = [wintypes.HANDLE, ctypes.POINTER(FILETIME),
                                     ctypes.POINTER(FILETIME), ctypes.POINTER(FILETIME),
                                     ctypes.POINTER(FILETIME)]
kernel32.GetProcessTimes.restype = wintypes.BOOL
psapi.GetProcessMemoryInfo.argtypes = [wintypes.HANDLE, ctypes.POINTER(PMC), wintypes.DWORD]
psapi.GetProcessMemoryInfo.restype = wintypes.BOOL

PROCESS_QUERY_INFORMATION = 0x0400
PROCESS_VM_READ = 0x0010


def ft_ticks(ft):
    return (ft.high << 32) | ft.low


def cpu_ms(handle):
    c, e, k, u = FILETIME(), FILETIME(), FILETIME(), FILETIME()
    if not kernel32.GetProcessTimes(handle, ctypes.byref(c), ctypes.byref(e),
                                    ctypes.byref(k), ctypes.byref(u)):
        return None
    return (ft_ticks(k) + ft_ticks(u)) / 10000.0


def mem_mb(handle):
    pmc = PMC()
    pmc.cb = ctypes.sizeof(PMC)
    if not psapi.GetProcessMemoryInfo(handle, ctypes.byref(pmc), pmc.cb):
        return None
    return pmc.PeakWorkingSetSize / 1048576.0, pmc.WorkingSetSize / 1048576.0


def run_scene(name, timeout=180.0):
    """跑一个场景，返回 (wall_s, cpu_s, cpu_pct, rss_peak_mb)。失败抛 RuntimeError。"""
    on_path = os.path.join(ROOT, "build", "scenes.on")
    with open(on_path, "w", encoding="utf-8", newline="\n") as f:
        f.write(name)
    proc = subprocess.Popen([EXE], cwd=ROOT)
    handle = None
    peak = 0.0
    t0 = time.perf_counter()
    try:
        while True:
            if handle is None:
                handle = kernel32.OpenProcess(
                    PROCESS_QUERY_INFORMATION | PROCESS_VM_READ, False, proc.pid)
            if proc.poll() is not None:
                break
            if time.perf_counter() - t0 > timeout:
                proc.kill()
                raise RuntimeError(f"{name}: 超过 {timeout}s 未退出")
            if handle:
                m = mem_mb(handle)
                if m is not None and m[0] > peak:
                    peak = m[0]
            time.sleep(0.01)
        wall = time.perf_counter() - t0
        cpu = 0.0
        if handle is None:
            handle = kernel32.OpenProcess(
                PROCESS_QUERY_INFORMATION | PROCESS_VM_READ, False, proc.pid)
        if handle:
            c = cpu_ms(handle)
            if c is not None:
                cpu = c / 1000.0
            m = mem_mb(handle)
            if m is not None and m[0] > peak:
                peak = m[0]
            kernel32.CloseHandle(handle)
        rc = proc.returncode
        if rc != 0:
            raise RuntimeError(f"{name}: bench.exe 退出码 {rc}")
        pct = (cpu / wall * 100.0) if wall > 0 else 0.0
        return wall, cpu, pct, peak
    finally:
        if handle is not None:
            try:
                kernel32.CloseHandle(handle)
            except Exception:
                pass
        try:
            os.remove(on_path)
        except OSError:
            pass


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--scenes", default=",".join(SCENES),
                    help="逗号分隔的场景名（默认全部）")
    ap.add_argument("--timeout", type=float, default=180.0)
    args = ap.parse_args()

    if not os.path.isfile(EXE):
        print(f"✗ 找不到 {EXE}（先 php tools/drift-build.php bench）", file=sys.stderr)
        return 2

    names = [s.strip() for s in args.scenes.split(",") if s.strip()]
    out = []
    out.append("## R3 四场景测量（A287 触发判据回执）")
    out.append(f"   驱动 tools/bench-scenes.py · {time.strftime('%Y-%m-%d %H:%M:%S')}")
    out.append(f"   本机逻辑核 {os.cpu_count()} · bench.exe mtime "
               f"{time.strftime('%Y-%m-%d %H:%M', time.localtime(os.path.getmtime(EXE)))}")
    out.append("")

    for name in names:
        print(f"[bench-scenes] {name} ...", flush=True)
        try:
            wall, cpu, pct, peak = run_scene(name, timeout=args.timeout)
        except RuntimeError as exc:
            print(f"✗ {exc}", file=sys.stderr)
            return 1
        txt_path = os.path.join(ROOT, "build", f"bench-scenes-{name}.txt")
        page = ""
        if os.path.isfile(txt_path):
            with open(txt_path, "r", encoding="utf-8") as f:
                lines = [ln for ln in f.read().rstrip("\n").splitlines()
                         if not ln.startswith("## Scenes") and not ln.startswith("   PHP ")]
            # 去掉场景页头前的空行（每页自带一份"## Scenes"抬头，汇总时只留一次）
            while lines and lines[0] == "":
                lines.pop(0)
            page = "\n".join(lines)
        res_line = (f"   进程资源：墙钟 {wall:.2f} s · CPU {cpu:.2f} s（{pct:.0f}% 一核，"
                    f"含启动/预热）· RSS 峰值 {peak:.1f} MB")
        out.append(page if page else f"## {name} —— （没有输出文件，场景失败）")
        out.append(res_line)
        out.append("")

        # 把资源量并回场景 JSON
        json_path = os.path.join(ROOT, "build", f"bench-scenes-{name}.json")
        if os.path.isfile(json_path):
            with open(json_path, "r", encoding="utf-8") as f:
                data = json.load(f)
            data["resources"] = {
                "wallSec": round(wall, 3),
                "cpuSec": round(cpu, 3),
                "cpuPercent": round(pct, 1),
                "rssPeakMB": round(peak, 1),
            }
            with open(json_path, "w", encoding="utf-8") as f:
                json.dump(data, f, ensure_ascii=False, indent=2)
                f.write("\n")
        print(f"   墙钟 {wall:.2f}s · CPU {cpu:.2f}s · RSS {peak:.1f}MB", flush=True)

    with open(OUT_TXT, "w", encoding="utf-8") as f:
        f.write("\n".join(out) + "\n")
    print(f"[bench-scenes] 已写 {OUT_TXT}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
