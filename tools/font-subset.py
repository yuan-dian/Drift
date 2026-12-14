#!/usr/bin/env python3
"""把 `cpp/fonts` 里的 Noto Sans SC 子集化到"实际会用到"的字符集。

═══════════════════════════════════════════════════════════════════════════
为什么做
═══════════════════════════════════════════════════════════════════════════
全字库 30,890 码位 / 10.07 MB × 2（Regular + Bold）= **20.1 MB**，
而运行时分发里 exe 才 15.2 MB —— 字体占了分发体积的 58%。
子集到 GB2312 + 标点后约 2.4 MB × 2，省 **15 MB**。

═══════════════════════════════════════════════════════════════════════════
为什么安全（★ 与成熟框架的关键区别）
═══════════════════════════════════════════════════════════════════════════
Drift 的**排版度量不查 TTF**：`DeterministicMetricsProvider` 走
`FontCollection::faceFor()` → `BitmapFontFace`（内嵌点阵，数据在 `CjkGlyphData`）。
子集化只删字形、**不改保留字形的 advance / metrics** ⇒ 排版结果逐像素不变。

Flutter / Qt 做不到这点：它们的 layout 必须查字体 metrics，一旦回退到系统字体
就要重排整段。所以 Flutter 只对**图标字体**做子集化（集合可静态确定），
CJK 文本一律靠系统字体。

═══════════════════════════════════════════════════════════════════════════
缺字怎么办
═══════════════════════════════════════════════════════════════════════════
`drift_skia.cc` 的 `drawGlyphs` 逐字判 `cachedGlyphId(latin) == 0`，缺字就切
`g_faceCjk`（系统 CJK 面，由 `ensureSystemCjkFallback()` 填）。
⇒ 子集之外的字（生僻字、用户输入、服务端数据）由系统字体兜底，不会变豆腐块。

★ 手工验证 fallback（改这个脚本或 `ensureFont()` 之后必做）：
  1. `python tools/font-subset.py`（或手工换一个只含 ASCII 的字体）
  2. `DRIFT_DISABLE_SYSTEM_FONTS=1 ./showcase.exe` ⇒ 中文应全变方框
  3. `./showcase.exe` ⇒ 中文正常（走系统面）
  第 2 步不出现方框，说明 fallback 没生效（`g_faceCjk` 是空的）。

═══════════════════════════════════════════════════════════════════════════
用法
═══════════════════════════════════════════════════════════════════════════
  python tools/font-subset.py             # 重新生成（覆盖 cpp/fonts）
  python tools/font-subset.py --dry-run   # 只报体积，不写文件
  python tools/font-subset.py --check     # 校验现有字体覆盖了所需字符集

依赖：`pip install fonttools`（生成链已有 Python + Pillow 先例，见 font-gen-glyphs.py）

★ 什么时候要重跑：**新增中文字面量之后**。子集是按"全仓字面量 + GB2312"算的，
  新字若不在 GB2312 里（生僻字、新符号）就只剩系统兜底 —— 能显示，但字形不一致。
  `--check` 就是查这个。
"""

from __future__ import annotations

import argparse
import json
import os
import shutil
import subprocess
import sys
import tempfile

try:
    from fontTools import subset
except ImportError:  # pragma: no cover
    sys.exit('缺 fontTools：pip install fonttools')

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
FONTS = os.path.join(ROOT, 'cpp', 'fonts')
FACES = ['Regular', 'Bold']

# 保留这些字符的**全部** layout 特性（kern / liga / locl / ccmp / mark / mkmk）。
# 丢了它们，拉丁文的字距与合字会变 —— 那是"看起来差不多但量出来不一样"的坑。
LAYOUT_FEATURES = ['*']


def _ranges(*pairs):
    out = set()
    for lo, hi in pairs:
        out.update(range(lo, hi + 1))
    return out


def gb2312_chars() -> set[int]:
    """GB2312 全部可解码字符（符号区 + 一级 + 二级汉字，约 7445 个）。

    ★ 用**解码**枚举而不是抄码表：GB2312 的双字节区里有些位置不可映射，
      抄表容易多抄（那些码位 decode 会抛 UnicodeDecodeError）。
    """
    out = set()
    for hi in range(0xA1, 0xF8):
        for lo in range(0xA1, 0xFF):
            try:
                out.add(ord(bytes([hi, lo]).decode('gb2312')))
            except UnicodeDecodeError:
                continue
    return out


def repo_literals() -> set[int]:
    """全仓 PHP 字符串字面量里出现过的非 ASCII 字符（`font-scan-chars.php` 的产物）。

    ★ 这一层保证**示例与内置文案 100% 命中** —— 即使某个字不在 GB2312 里
      （如 `⇧` `⌘` `①`），只要它出现在源码字面量里就一定在子集里。
    """
    script = os.path.join(ROOT, 'tools', 'font-scan-chars.php')
    if not os.path.isfile(script):
        return set()
    try:
        out = subprocess.run(
            ['php', script, '--json'],
            cwd=ROOT, capture_output=True, check=True,
        ).stdout.decode('utf-8', 'replace')
        return {ord(ch) for ch in json.loads(out)}
    except (subprocess.CalledProcessError, json.JSONDecodeError, OSError) as exc:
        print(f'  ⚠ font-scan-chars 失败（{exc}），只用 GB2312 + 通用范围', file=sys.stderr)
        return set()


def wanted_unicodes() -> set[int]:
    """子集要保留的全部码位。四层来源，取并集。"""
    return (
        _ranges(
            (0x0020, 0x007E),   # ASCII 可见字符
            (0x00A0, 0x00FF),   # Latin-1 补充（° ± × ÷ é）
            (0x0370, 0x03FF),   # 希腊字母（Δ Ω）
            (0x2000, 0x206F),   # 通用标点（— … “ ” ‘ ’ • ‰ ‹ ›）
            (0x2070, 0x209F),   # 上标下标（ⁿ ₁）
            (0x20A0, 0x20CF),   # 货币符号（€ ₽）
            (0x2190, 0x21FF),   # 箭头（← ↑ → ↓ ⇒ ⇔ ↩ ↳）
            (0x2200, 0x22FF),   # 数学运算符（∅ − √ ∪ ≈ ≠ ≡ ≤ ≥ ⊆）
            (0x2300, 0x23FF),   # 杂项技术符号（⌃ ⌘ ⌥ ⌦ ⌫ ⏎）
            (0x2460, 0x24FF),   # 带圈数字（① ② ⓪）
            (0x2500, 0x257F),   # 制表符（─ │ ┐ ├ ┴）
            (0x25A0, 0x25FF),   # 几何图形（● ○ ■ □ ▲ ▼）
            (0x2600, 0x26FF),   # 杂项符号（★ ☆ ♥）
            (0x2700, 0x27BF),   # 装饰符号（✓ ✔ ✗）
            (0x3000, 0x303F),   # CJK 符号与标点（　、。「」【】〜）
            (0xFF00, 0xFFEF),   # 全角 ASCII（！？：；（）０-９）
        )
        | gb2312_chars()
        | repo_literals()
    )


def make_options() -> 'subset.Options':
    o = subset.Options()
    o.layout_features = LAYOUT_FEATURES
    o.name_IDs = ['*']          # 丢 name 表会让 Skia 认不出家族名（静默回落）
    o.notdef_outline = True     # 缺字形时画 .notdef 而不是空白
    o.recalc_bounds = True
    o.recalc_timestamp = False  # 幂等：重复跑产出逐字节相同
    o.drop_tables = []          # 默认会丢 BASE / vhea / vmtx，别自作主张
    return o


def subset_face(name: str, unicodes: set[int], dry_run: bool) -> tuple[int, int, int]:
    """返回 (原字节, 新字节, 保留字形数)。"""
    src = os.path.join(FONTS, f'NotoSansSC-{name}.ttf')
    if not os.path.isfile(src):
        sys.exit(f'缺字体：{src}')

    options = make_options()
    font = subset.load_font(src, options)
    subsetter = subset.Subsetter(options=options)
    subsetter.populate(unicodes=unicodes)
    subsetter.subset(font)
    kept = len(font.getGlyphOrder())

    before = os.path.getsize(src)
    if dry_run:
        # 写临时文件只为量体积，不碰原文件
        fd, tmp = tempfile.mkstemp(suffix='.ttf')
        os.close(fd)
        subset.save_font(font, tmp, options)
        after = os.path.getsize(tmp)
        os.unlink(tmp)
        return before, after, kept

    # ★ 先写临时文件再复制回去：中途失败不会把 10 MB 的原字体写坏。
    # ★ 不用 `os.replace`：Windows 上它对本目录内已存在的目标会抛
    #   `PermissionError [WinError 5]`（实测，即使没有进程持有该文件）。
    #   `copyfile` 是"打开目标写入"，同一权限下能过。
    fd, tmp = tempfile.mkstemp(suffix='.ttf')
    os.close(fd)
    try:
        subset.save_font(font, tmp, options)
        shutil.copyfile(tmp, src)
    finally:
        if os.path.exists(tmp):
            os.unlink(tmp)

    return before, os.path.getsize(src), kept


def check() -> int:
    """校验子集字体，分两级报。

    ★ **必须**（✗，返回 1）：GB2312 全集。这些字一定在字体里，缺了就是子集生成漏了。
    ★ **尽力**（⚠，不返回 1）：全仓字面量里**字体本身就没有**的字 ——
      Noto Sans SC 不含韩文、emoji、阿拉伯逗号等，请求了也拿不到字形。
      它们运行时走系统面兜底（`ensureSystemCjkFallback` 的 `g_faceCjk`），能显示，
      只是字形与周围不一致。**不能算红** —— 一个永远红的判据等于没有判据。
    """
    gb = gb2312_chars()
    lit = repo_literals()
    bad = 0

    for name in FACES:
        path = os.path.join(FONTS, f'NotoSansSC-{name}.ttf')
        if not os.path.isfile(path):
            print(f'✗ 缺字体：{path}')
            bad += 1
            continue

        from fontTools.ttLib import TTFont
        cmap = TTFont(path, lazy=True).getBestCmap()

        miss_gb = sorted(cp for cp in gb if cp not in cmap)
        if miss_gb:
            print(f'✗ {name}: GB2312 缺 {len(miss_gb)} 个，前几个：'
                  f'{"".join(chr(cp) for cp in miss_gb[:24])}')
            print('  ⇒ 重跑 `python tools/font-subset.py`')
            bad += 1
        else:
            print(f'✓ {name}: GB2312 全集 {len(gb)} 字全覆盖')

        # 只报"字面量里有、但不在 GB2312 里"的 —— 在 GB2312 里的已经被上一段抓过
        miss_lit = sorted(cp for cp in lit if cp not in cmap and cp not in gb)
        if miss_lit:
            print(f'⚠ {name}: {len(miss_lit)} 个字面量字符字体不支持（走系统兜底）：'
                  f'{"".join(chr(cp) for cp in miss_lit[:24])}')

    return 1 if bad else 0


def main() -> int:
    ap = argparse.ArgumentParser(description='Noto Sans SC 子集化')
    ap.add_argument('--dry-run', action='store_true', help='只报体积，不写文件')
    ap.add_argument('--check', action='store_true', help='校验现有字体覆盖了必需字符集')
    args = ap.parse_args()

    if args.check:
        return check()

    unicodes = wanted_unicodes()
    print(f'目标字符集：{len(unicodes)} 个码位')

    total_before = total_after = 0
    for name in FACES:
        before, after, kept = subset_face(name, unicodes, args.dry_run)
        total_before += before
        total_after += after
        verb = '将' if args.dry_run else '已'
        print(f'  {name:8s} {before / 1048576:6.2f} MB {verb} → {after / 1048576:6.2f} MB'
              f'  保留字形 {kept}')

    saved = (total_before - total_after) / 1048576
    pct = 100.0 * (1 - total_after / total_before) if total_before else 0.0
    print(f'合计 {total_before / 1048576:.2f} MB → {total_after / 1048576:.2f} MB'
          f'  (−{saved:.2f} MB, −{pct:.1f}%)')
    return 0


if __name__ == '__main__':
    try:
        sys.stdout.reconfigure(encoding='utf-8', errors='replace')
    except (AttributeError, ValueError):
        pass
    sys.exit(main())
