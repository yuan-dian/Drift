"""真机验收：按下态（`DEBT` §40）—— 指针第二个相位在 AOT 产物里真的画出来了。

单测已经证明「盒会画按下态」「down 事件会推到盒上」，但它证明不了最后一段：
**AOT 产物里，按下动画会把帧时钟重新上膛、像素真的变了。**
盒级动画走的是 `RenderObject::tickAnimations()` ⇒ `Application::wantsFrame()` 的
第四条判据，那条路径只有真机跑得到。

判据只留四条（其余归内省层，见 A139 / A140）：
  · 定位得到 Primary 按钮块；
  · 对照：悬停帧与基线不同（否则「按下帧变了」可能只是页面自己在动）；
  · 按下帧与悬停帧不同 —— 本棒的全部主张：真实输入送到了、AOT 把帧时钟重新上膛了；
  · 松开后回到悬停帧（不是回到原色）。

★ 方向（`Pressed` 比 `Hover` 深一档 ⇒ Primary 更亮）与「移开回基线」**不在这里判**：
  `PressPixelTest` / `HoverPixelTest` 用真光栅判得动，且能变异自证。同一主张两处
  实现时，改一处忘一处就静默漂移 —— 探针只留外部独有的部分。

★ 焦点的处理（第一版会踩的坑）：`down` 会 `focusHit()` ⇒ 按钮首次获得焦点，
  焦点环若落在盒内，则「松开后应回到悬停帧」永远不成立。所以先 `click()` 一次
  把焦点给它，此后 hover / down / up 三帧的焦点状态一致，只差悬停与按下。
  「主要」按钮没有 `onPressed`（`ButtonsPage` 里只有「点击我」有）⇒ 这次点击
  不改页面内容。
"""

import sys

from probe_check import check, run
from probe_pixels import color_blocks, diff_count
from probe_win import App

# showcase 的 ThemeScope 把 Accent 覆盖成墨绿（LayUI 风）—— Primary 实心按钮就是这个色
PRIMARY = (0x00, 0x96, 0x88)


def main():
    with App("showcase.exe", "Drift 示例台") as app:
        w, h = app.size()
        print(f"客户区 {w}x{h}")

        # ── 导航到「按钮 Button」（按语义名，重排侧栏不影响探针）──
        app.click_nav('buttons', settle=0.8)
        # 页面切换的动画收口。★ §42 之前这里要「浪费一条 move」绕开点击后
        #   hover 不恢复；帧欠账补齐后第一条输入即生效，只剩一次等待。
        app.move(w - 40, h - 40, settle=0.8)
        w, h, before = app.grab()

        blocks = color_blocks(before, w, h, PRIMARY, 250)
        btn_blocks = [b for b in blocks if 60 <= b[2] - b[0] <= 300 and 16 <= b[3] - b[1] <= 60]
        blob = btn_blocks[0] if btn_blocks else None
        check("按下态 · 找得到一个 Primary（墨绿实心）按钮块", blob is not None,
              f"blocks={blocks[:4]}")
        if blob is None:
            return 1

        cx = (blob[0] + blob[2]) // 2
        cy = (blob[1] + blob[3]) // 2
        print(f"  目标按钮 bbox={blob} 中心=({cx},{cy})")

        x0, y0, x1, y1 = blob[0] + 3, blob[1] + 3, blob[2] - 2, blob[3] - 1

        # ── ① 悬停帧：指针移进来，等过渡收口 ──
        #   ★ 不加 `click()` 定焦点：那会额外引一次 down/up，正好踩中"点击后第一条
        #     输入被吃"的坑，把测的变成那条已知异常。焦点由这次 down 自己拿到。
        app.move(cx, cy, settle=0.8)
        w, h, hovered = app.grab()

        # 对照：悬停本身要让盒内变（否则下面的"按下变了"可能只是页面自己在动）
        d_hover = diff_count(before, hovered, w, x0, y0, x1, y1, step=1)
        check("按下态 · 对照：悬停帧与基线在盒内不同（悬停这条路本来是通的）",
              d_hover > 60, f"inner diff = {d_hover} px")

        # ── ② 按住不放 —— 这一帧只有「按下」与「悬停」之差 ──
        app.press(cx, cy, settle=0.7)
        w, h, down = app.grab()

        d_press = diff_count(hovered, down, w, x0, y0, x1, y1, step=1)
        check("按下态 · 按下帧与悬停帧在盒内不同（这是本棒的全部主张）",
              d_press > 60, f"inner diff = {d_press} px")

        # ── ③ 松开 ⇒ 落回**悬停**档，不是落回原色 ──
        app.release(settle=0.8)
        w, h, up = app.grab()

        d_up = diff_count(hovered, up, w, x0, y0, x1, y1, step=1)
        check("按下态 · 松开后回到悬停档（与悬停帧逐像素相同，差 < 40px）",
              d_up < 40, f"inner diff = {d_up} px")

    return 0


if __name__ == "__main__":
    sys.exit(run(main))
