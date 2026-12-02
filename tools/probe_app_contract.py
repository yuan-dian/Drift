"""应用真机门的**公共判据** —— 平台无关的一份真相。

采集层（probe-window.py / probe-x11.py）只负责观测与注入，把结果交给这里判。
于是"窗口能不能真跑"这条契约在 Windows / Linux / 未来的平台上只有一份实现，
加平台 = 写一份采集层，判据不动。

判据按观测数据里**有哪些字段**动态编号，所以平台特有项（DPI / Skia / 字体）
不需要各自编号、也不会和公共项撞号：
  ① 窗口出来了，标题对得上
  ② 客户区尺寸 == Bootstrap 声明的逻辑尺寸 × 缩放
  ③ 客户区有内容（不是白纸 / 纯色块）
  ④+ 观测里有的平台特有项（Windows DPI；Linux Skia 后端 + 字体就绪）
  末 关窗后退出码 == 0（shutdown 段没崩）

★ ② 允许 2px 误差：客户区物理尺寸按 dpr 取整，不是精确乘出来的。
★ ③ 只区分"画了 / 全白"，不衡量多少：最小应用一行字实测 0.2%，
  拿 1% 当门槛会把正常应用误判成空白窗。
"""


def judge(observed: dict, check) -> None:
    """跑全部判据。`observed` 字段见各采集层的 `collect()`。"""
    check("① 窗口出来了，标题对得上", bool(observed["window"]),
          f"window={observed['window']}")

    w, h = observed.get("size") or (0, 0)
    want_w, want_h = observed["expect_size"]
    scale = observed.get("scale", 1.0)
    size_ok = abs(w - want_w * scale) <= 2 and abs(h - want_h * scale) <= 2
    check("② 客户区尺寸 == Bootstrap 声明的逻辑尺寸", size_ok,
          f"{w}x{h} 期望 {want_w}x{want_h} × {scale}")

    stats = observed.get("stats") or {}
    check("③ 客户区有内容（不是一张白纸）", bool(stats.get("ok")),
          f"{(stats.get('ratio') or 0) * 100:.1f}%，{stats.get('colors', 0)} 色，"
          f"抓图={observed.get('source', '?')}")

    # 平台特有项：观测里有才判。编号从这里递增，末位留给退出码。
    n = 4
    if "dpi" in observed:
        awareness, is_v2 = observed["dpi"]
        names = {0: "UNAWARE", 1: "SYSTEM_AWARE(V1)", 2: "PER_MONITOR_AWARE"}
        check(f"{['④','⑤','⑥','⑦'][n - 4]} DPI 感知 == PER_MONITOR_AWARE_V2",
              awareness == 2 and is_v2, f"{names.get(awareness, '?')} V2={is_v2}")
        n += 1
    if "backend" in observed:
        check(f"{['④','⑤','⑥','⑦'][n - 4]} 渲染后端 == skia（不是软光栅兜底）",
              observed["backend"] == "skia", f"backend={observed['backend']}")
        n += 1
    if "font_ready" in observed:
        check(f"{['④','⑤','⑥','⑦'][n - 4]} 字体就绪", bool(observed["font_ready"]),
              f"ready={observed['font_ready']}")
        n += 1

    code = observed.get("exit_code")
    check(f"{['④','⑤','⑥','⑦','⑧'][n - 4]} 关窗后退出码 == 0（shutdown 段没崩）",
          code == 0, f"code={code}")
