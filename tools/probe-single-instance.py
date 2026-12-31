"""真机探针：单实例锁（互斥 + 唤起 + 崩溃释放）。

    python tools/probe-single-instance.py hello

三条判据，缺一不可：
  ① **第二份自己退出**（退出码 0，且快）：拿不到锁就该走，不是"起了再关"。
  ② **唤起真的作用到窗口**：先把第一份最小化，第二份起来后它必须被还原
     （`IsIconic` 变 false）。只查"进程还在"证明不了唤起 —— 那可能只是没退出。
  ③ **锁随进程释放**：强杀第一份后，第三份必须能起窗。
     这条是"不用 pid 文件"的唯一可测形状：pid 文件残留会让第三份永远起不来。

★ 与 `probe-window.py` 同一套 `probe_win` / `probe_check`：起窗、关窗、三态退出码
  都不在这里另写一份。`2` = 没测到（比如 exe 不存在），不是失败。

★ 探针默认把 `DRIFT_PROFILE_DIR` 指到本进程专属的临时 profile；同一探针内多次
  启动共享它 ⇒ 三次启动仍在同一把锁上，验的是真实单实例语义，同时不碰用户的
  真实配置与正在运行的应用实例。
"""

import sys

from probe_check import check, need, run
from probe_win import App, launch

TITLE = {"hello": "Hello Drift", "users": "用户管理", "showcase": "Drift 示例台"}

SW_MINIMIZE = 6


def open_app(name: str) -> App:
    app = App(f"{name}.exe", TITLE.get(name, name), interactive=False, settle=1.2)
    app.__enter__()
    return app


def close_app(app: App) -> None:
    """尽力关：探针失败时也要把窗口收掉，不留给下一轮。"""
    try:
        if app.proc.poll() is None:
            app.close()
    except Exception:
        try:
            app.proc.kill()
        except Exception:
            pass


def main() -> int:
    name = sys.argv[1] if len(sys.argv) > 1 else "hello"
    first = None
    third = None

    try:
        first = open_app(name)
        hwnd = first.hwnd

        # ① 第二份：拿不到锁 ⇒ 自己退出
        second = need(launch(f"{name}.exe"), f"第二份没起来（{name}.exe 不存在？）")
        try:
            code = second.wait(timeout=15)
        except Exception:
            second.kill()
            code = None
        check("第二份自己退出（退出码 0，不是起了再关）", code == 0, f"exit={code}")
        check("第一份没被第二份顶掉", first.proc.poll() is None)

        # ② 唤起：最小化的第一份必须被还原
        from probe_win import user32

        user32.ShowWindow(hwnd, SW_MINIMIZE)
        check("前置条件：第一份已最小化", bool(user32.IsIconic(hwnd)))

        again = need(launch(f"{name}.exe"), "第三份没起来")
        try:
            again.wait(timeout=15)
        except Exception:
            again.kill()
        check("唤起生效：最小化的第一份被还原", not bool(user32.IsIconic(hwnd)))

        # ③ 崩溃释放：强杀第一份后必须还能起
        first.proc.kill()
        first.proc.wait(timeout=10)
        first = None

        third = open_app(name)
        check("锁随进程释放：强杀后新实例能起窗", third.proc.poll() is None)

        return 0
    except Exception as exc:   # noqa: BLE001 —— 探针顶层：任何异常都该带上原文
        print(f"探针异常：{type(exc).__name__}: {exc}")
        return 2
    finally:
        if third is not None:
            close_app(third)
        if first is not None:
            close_app(first)


if __name__ == "__main__":
    sys.exit(run(main))
