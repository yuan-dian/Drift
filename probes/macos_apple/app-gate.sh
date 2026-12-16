#!/usr/bin/env bash
# macOS 应用门（**编译可达性门**）：tpc/clang 编真实示例应用 examples/<app>。
# 用法：PHPX_HOME=/path TPC=/path/to/tpc.php bash probes/macos_apple/app-gate.sh [workspace]
#       DRIFT_APP=showcase ... 选应用（默认 hello）
#
# ★ 这一门只编译、不运行 —— 与 Linux 的 `app-gate.sh`（编 + 真窗口 + 像素判据）
#   不同，原因是**能力边界**而不是省事：关掉一个 macOS 窗口要么用户点红点，
#   要么发 AppleEvent / System Events，两者在 CI 上都需要辅助功能授权（弹窗，
#   runner 里批不了）。**运行期能力由 `build.sh` 的探针门负责** —— 那边是应用
#   自己按帧数发关闭请求，不需要任何外部注入。
#
# ★ 那这一门测什么：整份 `src/` + 应用的**全量 AOT 可达性**。
#   `src/Platform/Macos/*` 调 `drift_macos_*`，少一个 stub 声明就是翻译期
#   `Call to undefined function`；`bin/Bootstrap.php` 漏在 sources 外就是
#   `Duplicate class` 或缺 `App\Hello\Bootstrap`。这两类错误探针门都抓不到
#   （探针不 import 应用的组合根）。
set -uo pipefail

probe_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
repo="$(cd "$probe_dir/../.." && pwd)"
app="${DRIFT_APP:-hello}"
ws="${1:-${TMPDIR:-/tmp}/drift-${app}-macos-gate}"
tpc="${TPC:-$repo/third_party/typephp/bin/tpc.php}"

err() {
    echo "[FAIL] $1"
    if [ "${GITHUB_ACTIONS:-}" = "true" ]; then
        echo "::error title=macOS app gate::$1"
    fi
}

[ "$(uname -s)" = "Darwin" ] || { err "本门只能在 macOS 上跑（当前 $(uname -s)）"; exit 2; }
[ -n "${PHPX_HOME:-}" ] || { err "PHPX_HOME 未设置"; exit 2; }
[ -f "$tpc" ] || { err "tpc 不存在: $tpc"; exit 2; }
[ -f "$repo/examples/$app/project.macos.yml" ] || { err "缺 examples/$app/project.macos.yml"; exit 2; }
command -v clang++ >/dev/null 2>&1 || { err "clang++ 缺失"; exit 2; }

skia_home="${DRIFT_SKIA_HOME:-$repo/cpp/skia-macos}"
if [ ! -f "$skia_home/out/Release-x64/libskia.a" ] \
    || [ ! -f "$skia_home/include/core/SkCanvas.h" ]; then
    err "macOS Skia 产物缺失：${skia_home}（设置 DRIFT_SKIA_HOME 指向解包目录）"
    exit 2
fi
skia_home="$(cd "$skia_home" && pwd)"

rm -rf "$ws"
mkdir -p "$ws/app" "$ws/native" "$ws/core" "$ws/cpp"
cp "$repo/examples/$app/main.php" "$ws/app/"
cp -r "$repo/examples/$app/src" "$ws/app/src"
cp -r "$repo/examples/$app/bin" "$ws/app/bin"
cp "$repo/examples/$app/project.macos.yml" "$ws/project.yml"
cp -r "$repo/src" "$ws/src"

cp "$repo/cpp-src/macos/drift_macos.stub.php" "$repo/cpp-src/macos/drift_macos.mm" "$ws/native/"
cp "$repo/cpp-src/core/io_pool.cc" "$repo/cpp-src/core/io_pool.h" "$ws/core/"
cp "$repo/cpp-src/macos/io_wake.cc" "$repo/cpp-src/macos/io_wake.h" "$ws/native/"
# Skia 桥是平台无关的一份；不复制 ⇒ 链接期 `drift_skia_*` 全 undefined。
cp "$repo/cpp-src/skia/drift_skia.stub.php" "$repo/cpp-src/skia/drift_skia.cc" "$ws/native/"
ln -sfn "$skia_home" "$ws/cpp/skia-macos"
[ -d "$repo/cpp/fonts" ] && ln -sfn "$repo/cpp/fonts" "$ws/cpp/fonts"

cd "$ws" || exit 2
echo "=== 编译 examples/${app}（tpc/clang，Objective-C++）==="
php "$tpc" project.yml -O2 -m bin --no-progress > "$ws/build.log" 2>&1
rc=$?
if [ $rc -ne 0 ] || [ ! -x "$ws/$app" ]; then
    err "编译失败 exit=$rc"
    tail -40 "$ws/build.log"
    exit 1
fi
echo "[OK] $app Mach-O 产出 $(du -h "$ws/$app" | cut -f1)"
echo "=== RESULT: PASS（examples/$app 在 macOS 上编译可达）==="
