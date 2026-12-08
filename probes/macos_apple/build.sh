#!/usr/bin/env bash
# macOS 端到端门：tpc/clang 编出 Mach-O → 真 AppKit 窗口 → 消息泵 → 自毁收工。
# 用法：PHPX_HOME=/path/to/phpx TPC=/path/to/typephp/bin/tpc.php bash probes/macos_apple/build.sh [workspace]
set -uo pipefail

probe_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
repo="$(cd "$probe_dir/../.." && pwd)"
ws="${1:-${TMPDIR:-/tmp}/drift-macos-verify}"
tpc="${TPC:-/path/to/typephp/bin/tpc.php}"

# 失败在 CI 上是注解（GitHub 会把 ::error:: 挂到 step 顶部，不用翻几十行日志），
# 本地仍是熟悉的 [FAIL] 前缀 —— 同一行文本两种消费方式。
err() {
    echo "[FAIL] $1"
    if [ "${GITHUB_ACTIONS:-}" = "true" ]; then
        echo "::error title=macOS gate::$1"
    fi
}

if [ "$(uname -s)" != "Darwin" ]; then
    err "本门只能在 macOS 上跑（当前 $(uname -s)）"; exit 2
fi
if [ -z "${PHPX_HOME:-}" ]; then
    err "PHPX_HOME 未设置"; exit 2
fi
if [ ! -f "$tpc" ]; then
    err "tpc 不存在: $tpc（用 TPC 指定 third_party/typephp/bin/tpc.php）"; exit 2
fi
if ! command -v clang++ >/dev/null 2>&1; then
    err "clang++ 缺失（xcode-select --install）"; exit 2
fi

# AppKit 要连 WindowServer。CI runner 是「登录用户 + Aqua 会话」时才有；
# 纯 SSH / 无会话的机器上 NSApplication 会直接 abort。这里只做**诊断**，
# 不据此跳过 —— 跳过等于把"没测"记成"通过"。
if ! launchctl print "gui/$(id -u)" >/dev/null 2>&1; then
    echo "[WARN] 当前进程看不到 gui/$(id -u) 域：AppKit 可能连不上 WindowServer"
fi

rm -rf "$ws"
mkdir -p "$ws/app" "$ws/native" "$ws/core"
cp -r "$repo/src" "$ws/src"
cp "$repo/cpp-src/macos/drift_macos.stub.php" "$repo/cpp-src/macos/drift_macos.mm" "$ws/native/"
# IO 池：core 是平台无关池体（单独 core/ 目录，drift_macos.mm 用 ../core/io_pool.h 引它），
# io_wake 是 macOS 自管道唤醒钩子（与 drift_macos.mm 同在 native/，同目录 include）。
# ★ 不复制这两个文件 ⇒ drift_io_* 链接到空实现（或 undefined reference），
#   ThreadTaskHost 静默不可用。
cp "$repo/cpp-src/core/io_pool.cc" "$repo/cpp-src/core/io_pool.h" "$ws/core/"
cp "$repo/cpp-src/macos/io_wake.cc" "$repo/cpp-src/macos/io_wake.h" "$ws/native/"
cp "$probe_dir/app/main.php" "$ws/app/"
cp "$probe_dir/project.yml" "$ws/project.yml"

cd "$ws" || exit 2
echo "=== 编译（tpc/clang，Objective-C++）==="
# ★ 编译阶段也要有界且可见：`--no-progress` 让它静默十几分钟，卡住时既没有
#   job 日志也没有 build.log 进度，分不清是 tpc 类型推断慢还是 clang 在编大文件。
#   同一个 perl 看门狗（macOS 没有 GNU timeout），超时后 build.log 末行即卡点。
compile_timeout="${DRIFT_MACOS_COMPILE_TIMEOUT:-600}"
perl -e 'alarm shift; exec @ARGV' "${compile_timeout}" \
    php "$tpc" project.yml -O2 -m bin > "$ws/build.log" 2>&1
rc=$?
if [ $rc -eq 142 ]; then
    err "tpc 编译 ${compile_timeout}s 未完成（看门狗强杀），build.log 末行即卡点"
    tail -40 "$ws/build.log"
    exit 1
fi
if [ $rc -ne 0 ] || [ ! -x "$ws/macos_apple_e2e" ]; then
    err "编译失败 exit=$rc"
    tail -40 "$ws/build.log"
    exit 1
fi
echo "[OK] Mach-O 产出 $(du -h "$ws/macos_apple_e2e" | cut -f1)"

echo "=== 运行（真窗口 + 真消息泵）==="
# wait 必须有界：应用若卡在 waitEvents()，无限等会把 CI 挂到 6h 超时。
# ★ GNU timeout 不在 macOS 上（TypePHP 官方 CI 也踩过：省掉看门狗后不响应的
#   进程会把 job 挂死）。perl 随 macOS 分发，alarm 在 exec 之后仍然生效，
#   超时以 SIGALRM 杀掉应用本身 —— 不是杀包装壳，run.log 不会丢。
gate_timeout="${DRIFT_MACOS_TIMEOUT:-120}"
DRIFT_MACOS_TARGET_FRAMES="${DRIFT_MACOS_TARGET_FRAMES:-120}" \
    perl -e 'alarm shift; exec @ARGV' "${gate_timeout}" ./macos_apple_e2e > "$ws/run.log" 2>&1
rc=$?
echo "--- run.log（末 40 行）---"
tail -40 "$ws/run.log"

# 142 = 128 + SIGALRM(14)。不是 GNU timeout 的 124 —— 那条支路在这条门上
# 永远不会走到，留着只会把真超时误记成"未知退出码"。
if [ $rc -eq 142 ]; then
    err "应用 ${gate_timeout}s 未退出：消息泵或关窗链卡住（perl 看门狗已强杀）"
    exit 1
fi

fail=0
grep -q '\[PLATFORM\] RESULT: PASS' "$ws/run.log" || { err "进程级查询失败：configDir / uiLanguages / now()"; fail=1; }
grep -q '\[THEME\] RESULT: PASS' "$ws/run.log" || { err "系统外观未从 NSAppearance 传到 Screen"; fail=1; }
grep -q '\[CLIP\] RESULT: PASS' "$ws/run.log" || { err "剪贴板 UTF-8 往返失败：NSPasteboard 链路断"; fail=1; }
grep -q '\[IO\] RESULT: PASS' "$ws/run.log" || { err "IO 池失败：core/io_pool 或 CFRunLoopWakeUp 唤醒未编进工程"; fail=1; }
grep -q '\[DEC\] RESULT: PASS' "$ws/run.log" || { err "图片解码失败：ImageIO 通道序或缩放路径"; fail=1; }
grep -q '\[WM\] RESULT: PASS' "$ws/run.log" || { err "窗口管理失败：客户区几何往返不自洽 / 最小尺寸 / 最大化"; fail=1; }
grep -q '\[EVENT\] close-requested received' "$ws/run.log" || { err "关闭链断：windowShouldClose 没上报 close-requested"; fail=1; }
grep -q 'loop exited, frames=' "$ws/run.log" || { err "EventLoop 未收工"; fail=1; }
grep -q '=== RESULT: PASS ===' "$ws/run.log" || { err "探针整体未通过"; fail=1; }
[ $rc -eq 0 ] || { err "退出码 $rc"; fail=1; }

if [ $fail -ne 0 ]; then
    echo "=== RESULT: FAIL ==="
    exit 1
fi
echo "=== RESULT: PASS（编译 / 窗口 / 事件链 / 消息泵 / 干净退出）==="
