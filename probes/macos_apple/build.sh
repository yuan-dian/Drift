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

# 硬看门狗：SIGALRM 可捕获，AppKit 应用/AOT 运行时一旦装了 handler，
# `alarm shift; exec @ARGV` 就杀不掉卡住的应用（run 48086506933 挂了 18 分钟）。
# fork 出的子进程由父进程持有 alarm，超时用 SIGKILL —— 不可捕获，必然结束。
# 137 = 128 + SIGKILL(9) 是超时码；其余退出码原样透传。
run_bounded() {
    local limit="$1" log="$2"
    shift 2
    perl -e '
        my ($limit, @cmd) = @ARGV;
        my $pid = fork();
        die "fork: $!" unless defined $pid;
        if ($pid == 0) { exec @cmd; exit 127; }
        $SIG{ALRM} = sub { kill 9, $pid };
        alarm $limit;
        waitpid $pid, 0;
        if ($? & 127) { exit 128 + ($? & 127) }
        exit ($? >> 8);
    ' "$limit" "$@" > "$log" 2>&1
}

if [ "$(uname -s)" != "Darwin" ]; then
    err "本门只能在 macOS 上跑（当前 $(uname -s)）"; exit 2
fi
if [ -z "${PHPX_HOME:-}" ]; then
    err "PHPX_HOME 未设置"; exit 2
fi
if [ ! -f "$tpc" ]; then
    err "tpc 不存在: ${tpc}（用 TPC 指定 third_party/typephp/bin/tpc.php）"; exit 2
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

skia_home="${DRIFT_SKIA_HOME:-$repo/cpp/skia-macos}"
if [ ! -f "$skia_home/out/Release-x64/libskia.a" ] \
    || [ ! -f "$skia_home/include/core/SkCanvas.h" ]; then
    err "macOS Skia 产物缺失：${skia_home}（设置 DRIFT_SKIA_HOME 指向解包目录）"
    exit 2
fi
skia_home="$(cd "$skia_home" && pwd)"

rm -rf "$ws"
mkdir -p "$ws/app" "$ws/native" "$ws/core" "$ws/cpp"
cp -r "$repo/src" "$ws/src"
cp "$repo/cpp-src/macos/drift_macos.stub.php" "$repo/cpp-src/macos/drift_macos.mm" "$ws/native/"
# IO 池：core 是平台无关池体（单独 core/ 目录，drift_macos.mm 用 ../core/io_pool.h 引它），
# io_wake 是 macOS 自管道唤醒钩子（与 drift_macos.mm 同在 native/，同目录 include）。
# ★ 不复制这两个文件 ⇒ drift_io_* 链接到空实现（或 undefined reference），
#   ThreadTaskHost 静默不可用。
cp "$repo/cpp-src/core/io_pool.cc" "$repo/cpp-src/core/io_pool.h" "$ws/core/"
cp "$repo/cpp-src/macos/io_wake.cc" "$repo/cpp-src/macos/io_wake.h" "$ws/native/"
# Skia 桥是平台无关的一份；不复制 ⇒ 链接期 `drift_skia_*` 全 undefined。
cp "$repo/cpp-src/skia/drift_skia.stub.php" "$repo/cpp-src/skia/drift_skia.cc" "$ws/native/"
ln -sfn "$skia_home" "$ws/cpp/skia-macos"
[ -d "$repo/cpp/fonts" ] && ln -sfn "$repo/cpp/fonts" "$ws/cpp/fonts"
cp "$probe_dir/app/main.php" "$ws/app/"
cp "$probe_dir/project.yml" "$ws/project.yml"

cd "$ws" || exit 2
echo "=== 编译（tpc/clang，Objective-C++）==="
# ★ 编译阶段也要有界且可见：`--no-progress` 让它静默十几分钟，卡住时既没有
#   job 日志也没有 build.log 进度，分不清是 tpc 类型推断慢还是 clang 在编大文件。
#   同一个 perl 看门狗（macOS 没有 GNU timeout），超时后 build.log 末行即卡点。
compile_timeout="${DRIFT_MACOS_COMPILE_TIMEOUT:-600}"
run_bounded "${compile_timeout}" "$ws/build.log" \
    php "$tpc" project.yml -O2 -m bin
rc=$?
if [ $rc -eq 137 ]; then
    err "tpc 编译 ${compile_timeout}s 未完成（SIGKILL 强杀），build.log 末行即卡点"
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
# ★ 用 run_bounded（SIGKILL）而不是 alarm + exec：应用吞掉 SIGALRM 时后者
#   根本杀不掉进程，只能等 job 级 timeout —— 那既慢又没有卡点信息。
gate_timeout="${DRIFT_MACOS_TIMEOUT:-120}"
DRIFT_MACOS_TARGET_FRAMES="${DRIFT_MACOS_TARGET_FRAMES:-120}" \
    run_bounded "${gate_timeout}" "$ws/run.log" ./macos_apple_e2e
rc=$?
echo "--- run.log（末 40 行）---"
tail -40 "$ws/run.log"

# 137 = 128 + SIGKILL(9)。SIGALRM 的 142 与 GNU timeout 的 124 都不会出现。
if [ $rc -eq 137 ]; then
    err "应用 ${gate_timeout}s 未退出：消息泵或关窗链卡住（SIGKILL 强杀）"
    exit 1
fi

fail=0
grep -q '\[PLATFORM\] RESULT: PASS' "$ws/run.log" || { err "进程级查询失败：configDir / uiLanguages / now()"; fail=1; }
grep -q '\[THEME\] RESULT: PASS' "$ws/run.log" || { err "系统外观未从 NSAppearance 传到 Screen"; fail=1; }
grep -q '\[CLIP\] RESULT: PASS' "$ws/run.log" || { err "剪贴板 UTF-8 往返失败：NSPasteboard 链路断"; fail=1; }
grep -q '\[IO\] RESULT: PASS' "$ws/run.log" || { err "IO 池失败：core/io_pool 或 CFRunLoopWakeUp 唤醒未编进工程"; fail=1; }
grep -q '\[DEC\] RESULT: PASS' "$ws/run.log" || { err "图片解码失败：ImageIO 通道序或缩放路径"; fail=1; }
grep -q '\[WM\] RESULT: PASS' "$ws/run.log" || { err "窗口管理失败：客户区几何往返不自洽 / 最小尺寸 / 最大化"; fail=1; }
grep -Eq '\[MON\] count=[1-9]' "$ws/run.log" || { err "显示器枚举失败：monitors() 空或尺寸/scale/工作区非法"; fail=1; }
grep -q '\[ACT\] activate=1' "$ws/run.log" || { err "单实例唤起失败：instance_activate 认不到自身 pid（NSRunningApplication）"; fail=1; }
grep -q '\[CAP\] RESULT: PASS' "$ws/run.log" || { err "能力判据失败：全屏 / 壳服务 / 单实例锁"; fail=1; }
grep -q '\[BACKEND\] skia' "$ws/run.log" || { err "Skia 后端未启用：桥没链上或 provider 回退到了软光栅"; fail=1; }
grep -q '\[EVENT\] close-requested received' "$ws/run.log" || { err "关闭链断：windowShouldClose 没上报 close-requested"; fail=1; }
grep -q 'loop exited, frames=' "$ws/run.log" || { err "EventLoop 未收工"; fail=1; }
grep -q '=== RESULT: PASS ===' "$ws/run.log" || { err "探针整体未通过"; fail=1; }
[ $rc -eq 0 ] || { err "退出码 $rc"; fail=1; }

if [ $fail -ne 0 ]; then
    echo "=== RESULT: FAIL ==="
    exit 1
fi
echo "=== RESULT: PASS（编译 / 窗口 / 事件链 / 消息泵 / 干净退出）==="
