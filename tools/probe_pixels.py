"""像素探针的**共享定位件** —— 只放"怎么在一幅客户区截图里找到某样东西"。

★★ 存在的理由（2026-11-01，连续两轮假红）：

  1. 悬停那一轮：早期那条悬停探针（已删）用 `PostMessage` 伪造鼠标 ⇒ 应用"知道指针
     在哪"但 `TME_LEAVE` 不认，探针报"一像素不变"，产品其实是好的。
  2. 滚动条那一轮：两个探针都在**窗口右缘**（`x ∈ [w-40, w)`）找条 —— 那里是
     **页面底色**，整列恒 238.9 ⇒ "滚动前后完全一样"必然成立。而条在**列表视口**
     的右缘（真机 x=1370..1375，离窗口右缘 39px），画着、也在淡。

  两次的共性是同一条：**判据没有先证明"我落在了目标内部"**。

★ 这里只留**还有外部消费者**的量具：`px` / `near` / `diff_count` / `color_blocks` /
  `content_stats`。悬停浮起与滚动条形状的判据已搬进 `HoverPixelTest` /
  `ScrollBarFadePixelTest`（A140），随之退役的 `find_scrollbar` / `column_luma` /
  `nonwhite_ratio` 一并删掉 —— 零消费者的量具只会让下一个人以为它在守着什么。
"""


def px(data, width, x, y):
    """取一点，返回 **`(r, g, b)`**（与主题色常量 / `Color::fromRgb` / CSS 同一顺序）。

    ★ DIB 的字节序是 **BGRA**，翻序**只在这一个函数里发生**。调用方拿到的是 RGB 元组，
      可以直接跟 `PRIMARY = (0x00, 0x96, 0x88)` 这种常量比。

    ★★ 这条注释是被一次**假红**换来的（2026-11-02）：本轮把 9 个探针收进共享件时，
      已删的悬停探针原来自己那份 `px()` 返回 RGB（`data[i+2], data[i+1], data[i]`），
      换成这里返回 BGR 的版本后**通道悄悄对调**，而 `PRIMARY` 仍按 RGB 写 ⇒
      `near()` 拿 `(136,150,0)` 比 `(0,150,136)` 永远不等 ⇒ 第 1 条判据报
      "找不到墨绿按钮块"。同族的非白占比量具一直按 RGB 读 ⇒ 同一份字节流
      在同一个文件里有**两种语义**，这才是它没被当场发现的理由。
      灰度判据（亮度 / 低饱和）对翻序**不敏感** ⇒ 滚动条那几条一直是绿的，
      掩盖了整个迁移期。契约自检见 `selftest()`。
    """
    i = (y * width + x) * 4

    return data[i + 2], data[i + 1], data[i]


def diff_count(a, b, width, x0, y0, x1, y1, step=2):
    """两块图的点差（步长 `step`）。"""
    n = 0
    for y in range(y0, y1, step):
        for x in range(x0, x1, step):
            if px(a, width, x, y) != px(b, width, x, y):
                n += 1

    return n


def color_blocks(data, width, height, ref, x_min=0, tol=26, row_step=2, col_step=2,
                 break_gap=45, min_run=20):
    """把**同色像素**聚成矩形块，返回 `[(x0, y0, x1, y1), ...]`（按出现顺序）。

    ★ 不能用全图 bbox：左侧导航的选中带与页面里的按钮是同一个主题色，
      bbox 会把它们连成一大片，中心落空。
    ★★ 也不能只按"行"取 min/max（2026-11-01 假红）：同一行里**两个并排的按钮**
      会被合成一个块，块中心正好落在两者的**空隙**上 ⇒ 悬停测试点到空处，
      判据永远红，而它看起来像"悬停坏了"。
      正确做法：先把每行的同色像素切成**连续段**（间距 > `break_gap` 就断开），
      再按 x 有重叠把相邻行的段接成块。
    ★ 断段阈值取 45px：按钮**内部**的标签文字会把段打断（十来像素），
      而两个并排按钮之间是几十像素的空白 —— 阈值必须落在两者中间。
    """
    blocks = []        # 每个块是可变 list，随扫描继续扩
    open_blocks = []   # 上一行还活着的块（本行有重叠段就续上）

    for y in range(0, height, row_step):
        xs = [x for x in range(x_min, width, col_step) if near(px(data, width, x, y), ref, tol)]
        if not xs:
            open_blocks = []
            continue

        runs = []
        start = prev = xs[0]
        for x in xs[1:]:
            if x - prev > break_gap:
                runs.append((start, prev))
                start = x
            prev = x
        runs.append((start, prev))
        runs = [r for r in runs if r[1] - r[0] >= min_run]

        next_open = []
        for r in runs:
            hit = None
            for b in open_blocks:
                if not (r[0] > b[2] + 4 or r[1] < b[0] - 4):
                    hit = b
                    break
            if hit is not None:
                open_blocks.remove(hit)
                hit[0] = min(hit[0], r[0])
                hit[2] = max(hit[2], r[1])
                hit[3] = y
            else:
                hit = [r[0], y, r[1], y]
                blocks.append(hit)
            next_open.append(hit)
        open_blocks = next_open

    return [tuple(b) for b in blocks]


def near(color, ref, tol=26):
    """两个 RGB 是否在容差内（抗锯齿边 / 主题微调不算变）。

    ★ 原来已删的悬停探针与已删的模态探针各写一份，默认容差一个 26 一个 14。
      同一件事两个默认值，读的人无从判断哪个是"对"的 —— 这里统一成 26，需要更紧的
      调用方显式传 `tol=`。
    """
    return all(abs(color[i] - ref[i]) <= tol for i in range(3))


def content_stats(data, width, height):
    """客户区"画了东西"的判据：**只排除白纸与纯色块，不衡量内容多少**。

    ★ 阈值 0.0005 与 `probe-two-windows.py` 同一口径：hello 白底一行字实测 0.2%，
      users 带列表/顶条 8.9%。拿 1% / 5% 当通用门槛会把正常的最小应用判成空白窗。
    ★ 颜色数 ≥ 2 再排除"非白占比 100% 的纯色块"—— 那不是内容多，是画面崩了。
    返回 `nonwhite` / `colors` / `ratio` / `distinct` / `ok`，调用方只消费 `ok`。
    """
    total = width * height
    if total <= 0:
        return {"nonwhite": 0, "colors": 0, "ratio": 0.0, "distinct": {}, "ok": False}

    distinct = {}
    for i in range(0, total * 4, 4):
        key = (data[i + 2], data[i + 1], data[i])
        if key != (255, 255, 255):
            distinct[key] = distinct.get(key, 0) + 1

    nonwhite = sum(distinct.values())
    ratio = nonwhite / float(total)
    return {
        "nonwhite": nonwhite,
        "colors": len(distinct),
        "ratio": ratio,
        "distinct": distinct,
        "ok": ratio > 0.0005 and len(distinct) >= 2,
    }


def selftest():
    """**契约自检**：这个文件导出的语义必须被证明一次，否则它只是个会绿的函数。

    ★ 存在理由（2026-11-02 假红）：`px()` 的通道顺序**没有任何判据守着**。
      探针里凡是用到颜色的断言都靠它，而灰度断言（亮度 / 低饱和）对翻序不敏感
      ⇒ 顺序错了之后滚动条那几条照样绿，只有"找墨绿按钮"那一条会红，还很容易
      被当成"页面变了"。**量具的契约要自己证，不能靠下游碰巧红。**

    ★ selftest 是独立入口（`python tools/probe_pixels.py --selftest`），不走
      `probe_check.run()`，所以要自己钉 UTF-8 —— CI runner 的 stdout 是 cp1252，
      下面 check() 里的中文判据名会直接抛 UnicodeEncodeError（2026-11-17 实测）。
    """
    from probe_check import _utf8_output

    _utf8_output()
    fails = []

    def check(name, ok, detail=""):
        print(("  ok    " if ok else "  FAIL  ") + name + (f"  —— {detail}" if detail else ""))
        if not ok:
            fails.append(name)

    # ── ① 通道顺序：合成一块已知颜色的 BGRA 缓冲 ──
    w, h = 8, 8
    buf = bytearray(w * h * 4)
    # RGB #009688 ⇒ DIB 字节序 (b, g, r, a) = (0x88, 0x96, 0x00, 0xFF)
    i = (3 * w + 5) * 4
    buf[i:i + 4] = bytes((0x88, 0x96, 0x00, 0xFF))
    got = px(bytes(buf), w, 5, 3)
    check("px() 返回 (r,g,b) —— 与主题色常量同一顺序", got == (0x00, 0x96, 0x88), f"got={got}")
    check("px() 没把 R/B 对调（翻序后恰好也是合法颜色，只能靠这条抓）",
          got != (0x88, 0x96, 0x00), f"对调值 {(0x88, 0x96, 0x00)}")
    check("near() 认同一顺序的常量", near(got, (0x00, 0x96, 0x88), 0))
    check("near() 不认对调过的常量（否则上面几条都是恒真）",
          not near(got, (0x88, 0x96, 0x00), 0))

    # ── ③ 内容判据：白纸 / 纯色块 / 最小应用 / 零星噪点 ──
    W, H = 640, 400
    white = bytes((255, 255, 255, 0xFF)) * (W * H)
    check("content_stats 白纸判无内容", not content_stats(white, W, H)["ok"])
    black = bytes((0, 0, 0, 0xFF)) * (W * H)
    check("content_stats 纯黑块判无内容（非白占比 100% 也不是内容）",
          not content_stats(black, W, H)["ok"])

    # hello 实测形态：白底 + 484 个非白像素、6 档灰阶（0.2%）
    hello = bytearray(white)
    inks = [((31, 35, 40), 151), ((143, 145, 148), 87), ((214, 215, 216), 12),
            ((254, 254, 254), 10), ((243, 243, 244), 10), ((198, 199, 201), 9)]
    pos = 0
    for (r, g, b), n in inks:
        for _ in range(n):
            i = pos * 4
            hello[i:i + 4] = bytes((b, g, r, 0xFF))
            pos += 1
    stat = content_stats(bytes(hello), W, H)
    check("content_stats 认得 hello 的 0.2% 六色文字（原 1% 阈值误判的正是它）",
          stat["ok"], f"ratio={stat['ratio']:.4f} colors={stat['colors']}")
    check("content_stats 报告的数字与合成数据一致（前 6 色共 279 像素）",
          stat["nonwhite"] == 279 and stat["colors"] == 6,
          f"{stat['nonwhite']} / {stat['colors']}")

    speck = bytearray(white)
    speck[0:4] = bytes((40, 35, 31, 0xFF))
    check("content_stats 不把零星噪点当内容（阈值在比例，不只是 >0）",
          not content_stats(bytes(speck), W, H)["ok"])

    if fails:
        print(f"\n✗ 像素契约 {len(fails)} 条不过")
        return 1

    print("\n✓ 像素契约全过（px 顺序 / 内容判据）")
    return 0


if __name__ == "__main__":
    import sys

    sys.exit(selftest() if "--selftest" in sys.argv else 0)
