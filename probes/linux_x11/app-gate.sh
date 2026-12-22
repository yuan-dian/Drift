#!/usr/bin/env bash
# Linux 应用真机门：tpc/GCC 编真实示例应用 examples/<app> → 真窗口 → 像素判据 → 关窗退出。
# 与 Windows 门的编译对象、判据来源一致；桥能力判据仍由 build.sh 单独负责。
# 用法：DRIFT_SKIA_HOME=/path bash probes/linux_x11/app-gate.sh [workspace]
#       DRIFT_APP=showcase ... 选应用（默认 hello；各应用 title/size 见下方表）
set -uo pipefail

probe_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
repo="$(cd "$probe_dir/../.." && pwd)"
app="${DRIFT_APP:-hello}"
ws="${1:-/tmp/drift-${app}-x11-gate}"
tpc="${TPC:-$repo/third_party/typephp/bin/tpc.php}"
elf="$ws/$app"

err() {
    echo "[FAIL] $1"
    if [ "${GITHUB_ACTIONS:-}" = "true" ]; then
        echo "::error title=Linux app gate::$1"
    fi
}

case "$app" in
    hello)     title='Hello Drift';    size='640x400' ;;
    showcase)  title='Drift 示例台';    size='960x640' ;;
    tutorial)  title='Drift 教程';      size='720x560' ;;
    users)     title='用户管理';        size='900x640' ;;
    watermark) title='AI 图片处理工具';  size='960x780' ;;
    *) err "未知应用：${app}（可选 hello / showcase / tutorial / users / watermark）"; exit 2 ;;
esac

pid=""
cleanup() { [ -n "$pid" ] && kill "$pid" 2>/dev/null; wait 2>/dev/null; }
trap cleanup EXIT

[ -n "${PHPX_HOME:-}" ] || { err "PHPX_HOME 未设置"; exit 2; }
[ -f "$tpc" ] || { err "tpc 不存在: $tpc"; exit 2; }
[ -f "$repo/examples/$app/project.linux.yml" ] || { err "缺 examples/$app/project.linux.yml"; exit 2; }
for tool in xwininfo xprop python3; do
    command -v "$tool" >/dev/null 2>&1 || { err "$tool 缺失"; exit 2; }
done

skia_home="${DRIFT_SKIA_HOME:-$repo/cpp/skia-linux}"
if [ ! -f "$skia_home/out/Release-x64/libskia.a" ] || [ ! -f "$skia_home/include/core/SkCanvas.h" ]; then
    err "Linux Skia 产物缺失：$skia_home"; exit 2
fi
skia_home="$(cd "$skia_home" && pwd)"

rm -rf "$ws"
mkdir -p "$ws/app" "$ws/native" "$ws/core" "$ws/lib" "$ws/cpp"
cp "$repo/examples/$app/main.php" "$ws/app/"
cp -r "$repo/examples/$app/src" "$ws/app/src"
cp -r "$repo/examples/$app/bin" "$ws/app/bin"
cp "$repo/examples/$app/project.linux.yml" "$ws/project.yml"
cp -r "$repo/src" "$ws/src"

# 桥与 Skia 的编译单元：与探针门同一套，差哪件都会 undefined reference。
cp "$repo/cpp-src/x11/drift_x11.stub.php" "$repo/cpp-src/x11/drift_x11.cc" "$ws/native/"
cp "$repo/cpp-src/core/io_pool.cc" "$repo/cpp-src/core/io_pool.h" "$ws/core/"
cp "$repo/cpp-src/x11/io_wake.cc" "$repo/cpp-src/x11/io_wake.h" "$ws/native/"
cp "$repo/cpp-src/x11/image_decode.cc" "$repo/cpp-src/x11/image_decode.h" "$ws/native/"
cp "$repo/cpp-src/x11/clipboard.cc" "$repo/cpp-src/x11/clipboard.h" "$ws/native/"
cp "$repo/cpp-src/x11/system_appearance.cc" "$repo/cpp-src/x11/system_appearance.h" "$ws/native/"
cp "$repo/cpp-src/x11/a11y.cc" "$repo/cpp-src/x11/a11y.h" "$ws/native/"
cp "$repo/cpp-src/skia/drift_skia.stub.php" "$repo/cpp-src/skia/drift_skia.cc" "$ws/native/"
cp -r "$repo/cpp/fonts" "$ws/cpp/fonts"
ln -sfn "$skia_home" "$ws/cpp/skia-linux"

libx11="$(ldconfig -p | awk '/libX11\.so\.6/{print $NF; exit}')"
libfontconfig="$(ldconfig -p | awk '/libfontconfig\.so\.1/{print $NF; exit}')"
[ -n "$libx11" ] || { err "libX11.so.6 不在 ldconfig 缓存"; exit 2; }
[ -n "$libfontconfig" ] || { err "libfontconfig.so.1 不在 ldconfig 缓存"; exit 2; }
ln -sf "$libx11" "$ws/lib/libX11.so"
ln -sf "$libfontconfig" "$ws/lib/libfontconfig.so"

cd "$ws" || exit 2
echo "=== 编译示例应用 examples/${app}（tpc/GCC, project.linux.yml）==="
php "$tpc" project.yml -O2 -m bin --no-progress > "$ws/build.log" 2>&1
rc=$?
if [ "$rc" -ne 0 ] || [ ! -x "$elf" ]; then
    err "编译失败 exit=$rc"; tail -30 "$ws/build.log"; exit 1
fi
echo "[OK] ELF 产出 $(du -h "$elf" | cut -f1)"

echo "=== 应用真机判据（共享 probe_app_contract）==="
DRIFT_PROBE_LOG="$ws/run.log" \
DRIFT_PROBE_TIMEOUT="${DRIFT_PROBE_TIMEOUT:-20}" \
python3 "$repo/tools/probe-x11.py" "$elf" --title="$title" --size="$size"
rc=$?
if [ "$rc" -ne 0 ]; then
    echo "──── 应用启动日志 ────"
    tail -40 "$ws/run.log" 2>/dev/null || true
    err "应用门失败 exit=$rc"; exit "$rc"
fi
echo "=== RESULT: PASS（应用真机门）==="
