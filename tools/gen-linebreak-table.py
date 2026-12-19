#!/usr/bin/env python3
"""从 UCD 生成 UAX #14 断行属性表 → src/Text/Unicode/Data/LineBreakData.php。

用法（UCD 文件先落到 _build/ucd/，目录可作第一个参数覆盖）：

    mkdir -p _build/ucd
    curl -o _build/ucd/LineBreak.txt https://www.unicode.org/Public/16.0.0/ucd/LineBreak.txt
    curl -o _build/ucd/DerivedGeneralCategory.txt https://www.unicode.org/Public/16.0.0/ucd/extracted/DerivedGeneralCategory.txt
    curl -o _build/ucd/EastAsianWidth.txt https://www.unicode.org/Public/16.0.0/ucd/EastAsianWidth.txt
    curl -o _build/ucd/emoji-data.txt https://www.unicode.org/Public/16.0.0/ucd/emoji/emoji-data.txt
    python tools/gen-linebreak-table.py

判据：`tests/Data/UCD-16.0.0/LineBreakTest.txt`（同版、随测试入库；表与判据两个来源）。

★ LB1 的类解析在生成期完成：AI/SG/XX→AL、CJ→NS、SA 按 General_Category
  拆成 CM（Mn/Mc）或 AL；表里只留解析后的类，默认 AL（查不到即 AL）。
★ 正交属性（引号初始/终止、东亚宽、未分配 emoji）进 FLAGS 位掩码表，
  主类表不为它们分叉 —— 只有对应规则才查。
★ 表编码（varint 差分 + ASCII 直查）在 `tools/ucd.py`；与 `UnicodeData::decode()`
  同式，改编码两边一起改。
"""
import bisect
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import ucd

# 版本锚点：与 UnicodeData::VERSION、tests/Data/UCD-<版本>/ 必须同版，换版本是**一次提交**
UNICODE_VERSION = '16.0.0'

# 解析后的类（不含 LB1 映射掉的 AI/SG/XX/SA/CJ）；值即 LineBreakData 常量
CLASSES = [
    'AL', 'AK', 'AP', 'AS', 'B2', 'BA', 'BB', 'BK', 'CB', 'CL', 'CM', 'CP',
    'CR', 'EB', 'EM', 'EX', 'GL', 'H2', 'H3', 'HL', 'HY', 'ID', 'IN', 'IS',
    'JL', 'JT', 'JV', 'LF', 'NL', 'NS', 'NU', 'OP', 'PO', 'PR', 'QU', 'RI',
    'SP', 'SY', 'VF', 'VI', 'WJ', 'ZW', 'ZWJ',
]
CLASS_ID = {name: i + 1 for i, name in enumerate(CLASSES)}

FLAGS = [
    ('QU_INITIAL', 1),   # QU 且 General_Category=Pi（LB15a / LB19）
    ('QU_FINAL', 2),     # QU 且 General_Category=Pf（LB15b / LB19）
    ('EA_WIDE', 4),      # East_Asian_Width ∈ F/W/H（LB19a / LB21a / LB30 的 $EastAsian）
    ('EXTPICT_CN', 8),   # Extended_Pictographic 且 GC=Cn（LB30b 第二式）
]
FLAG_ID = dict(FLAGS)

# 硬换行字符被 LineBreaker::isHardBreak() 写死（热路径数值比较）；UCD 变了必须同步
HARD_BREAK = {0x0A, 0x0B, 0x0C, 0x0D, 0x85, 0x2028, 0x2029}

here = os.path.dirname(os.path.abspath(__file__))
root = os.path.dirname(here)
ucd_dir = sys.argv[1] if len(sys.argv) > 1 else os.path.join(root, '_build', 'ucd')
paths = {
    'lb': os.path.join(ucd_dir, 'LineBreak.txt'),
    'gc': os.path.join(ucd_dir, 'DerivedGeneralCategory.txt'),
    'eaw': os.path.join(ucd_dir, 'EastAsianWidth.txt'),
    'emoji': os.path.join(ucd_dir, 'emoji-data.txt'),
}
for key, path in paths.items():
    if not os.path.exists(path):
        sys.exit('缺 %s（见本脚本头注；UCD %s）' % (path, UNICODE_VERSION))

if ucd.read_version(root) != UNICODE_VERSION:
    sys.exit('UnicodeData::VERSION 与本脚本锚的 %s 不一致' % UNICODE_VERSION)

ucd.check_version(paths['lb'], r'^#\s*LineBreak-(\d+\.\d+\.\d+)\.txt', UNICODE_VERSION)
ucd.check_version(paths['gc'], r'^#\s*DerivedGeneralCategory-(\d+\.\d+\.\d+)\.txt', UNICODE_VERSION)
ucd.check_version(paths['eaw'], r'^#\s*EastAsianWidth-(\d+\.\d+\.\d+)\.txt', UNICODE_VERSION)
ucd.check_version(paths['emoji'], r'^# Used with Emoji Version (\d+\.\d+)', UNICODE_VERSION)

# ── 主类表 ────────────────────────────────────────────────────────────────
lb_rows = ucd.parse_rows(paths['lb'])
hard = set()
for s, e, raw in lb_rows:
    if raw in ('BK', 'CR', 'LF', 'NL'):
        hard.update(range(s, e + 1))
if hard != HARD_BREAK:
    sys.exit('硬换行集合变了（多 %s / 少 %s）—— 同步 LineBreaker::isHardBreak()'
             % (sorted(hex(x) for x in hard - HARD_BREAK),
                sorted(hex(x) for x in HARD_BREAK - hard)))

gc_rows = ucd.parse_rows(paths['gc'])
gc_starts = [r[0] for r in gc_rows]


def gc_of(cp):
    i = bisect.bisect_right(gc_starts, cp) - 1
    if i >= 0 and gc_rows[i][0] <= cp <= gc_rows[i][1]:
        return gc_rows[i][2]
    return 'Cn'


def map_class(raw, cp):
    if raw in ('AI', 'SG', 'XX'):
        return 'AL'
    if raw == 'CJ':
        return 'NS'
    if raw == 'SA':
        return 'CM' if gc_of(cp) in ('Mn', 'Mc') else 'AL'
    if raw not in CLASS_ID:
        sys.exit('未登记的 Line_Break 类 %s（U+%04X）' % (raw, cp))
    return raw


resolved = []
for start, end, raw in lb_rows:
    if raw == 'SA':
        # 按 GC 拆：SA 区间内 Mn/Mc 归 CM，其余归 AL
        cut = start
        for gstart, gend, gc in gc_rows:
            if gend < start or gstart > end:
                continue
            lo, hi = max(start, gstart), min(end, gend)
            if lo > cut:
                resolved.append((cut, lo - 1, 'AL'))
            resolved.append((lo, hi, 'CM' if gc in ('Mn', 'Mc') else 'AL'))
            cut = hi + 1
        if cut <= end:
            resolved.append((cut, end, 'AL'))
    else:
        resolved.append((start, end, map_class(raw, start)))

# 默认 AL：只留非 AL
ranges = ucd.merge([(s, e, CLASS_ID[c]) for s, e, c in resolved if c != 'AL'])

prev_end = -1
for start, end, cls in ranges:
    if start <= prev_end:
        sys.exit('类区间重叠 @ U+%04X（前段到 U+%04X）' % (start, prev_end))
    prev_end = end


def class_at(cp):
    lo, hi = 0, len(ranges) - 1
    while lo <= hi:
        mid = (lo + hi) // 2
        s, e, c = ranges[mid]
        if cp < s:
            hi = mid - 1
        elif cp > e:
            lo = mid + 1
        else:
            return c
    return CLASS_ID['AL']


ascii_table = bytes(class_at(cp) for cp in range(128))
non_ascii = [(max(s, 0x80), e, c) for s, e, c in ranges if e >= 0x80]

# ── 正交属性（FLAGS）─────────────────────────────────────────────────────
def class_rows(name):
    return [(s, e) for s, e, c in ranges if c == CLASS_ID[name]]


def ranges_of(path, value):
    return [(s, e) for s, e, _ in ucd.parse_rows(path, value)]


gc_sets = {name: ranges_of(paths['gc'], name) for name in ('Pi', 'Pf', 'Cn')}

eaw_wide = []
for eaw_name in ('F', 'W', 'H'):
    eaw_wide += ranges_of(paths['eaw'], eaw_name)
eaw_wide.sort()
eaw_wide = [(s, e) for s, e, _ in ucd.merge([(s, e, 1) for s, e in eaw_wide])]

pict = ranges_of(paths['emoji'], 'Extended_Pictographic')

flag_rows = []
for (s, e) in ucd.intersect(class_rows('QU'), gc_sets['Pi']):
    flag_rows.append((s, e, FLAG_ID['QU_INITIAL']))
for (s, e) in ucd.intersect(class_rows('QU'), gc_sets['Pf']):
    flag_rows.append((s, e, FLAG_ID['QU_FINAL']))
for (s, e) in eaw_wide:
    flag_rows.append((s, e, FLAG_ID['EA_WIDE']))
for (s, e) in ucd.intersect(pict, gc_sets['Cn']):
    flag_rows.append((s, e, FLAG_ID['EXTPICT_CN']))

flag_rows.sort()
by_span = {}
for s, e, f in flag_rows:
    by_span[(s, e)] = by_span.get((s, e), 0) | f
flag_rows = ucd.merge([(s, e, f) for (s, e), f in sorted(by_span.items())])

prev_end = -1
for start, end, f in flag_rows:
    if start <= prev_end:
        sys.exit('flags 区间重叠 @ U+%04X' % start)
    if start < 0x80:
        sys.exit('flags 表混入 ASCII @ U+%04X —— UnicodeData::lineBreakFlags() 对 ASCII 短路为 0' % start)
    prev_end = end

encoded_ranges = ucd.encode_ranges(non_ascii)
encoded_flags = ucd.encode_ranges(flag_rows)
sha = '/'.join(ucd.sha16(paths[k]) for k in ('lb', 'gc', 'eaw', 'emoji'))

lines = []
lines.append('<?php')
lines.append('declare(strict_types=1);')
lines.append('')
lines.append('namespace Drift\\Text\\Unicode\\Data;')
lines.append('')
lines.append('/**')
lines.append(' * UAX #14 断行属性数据 —— **生成物，不要手改**。')
lines.append(' *')
lines.append(' * 生成：`python tools/gen-linebreak-table.py`（读 UCD %s 的 LineBreak /' % UNICODE_VERSION)
lines.append(' *   DerivedGeneralCategory / EastAsianWidth / emoji-data）。')
lines.append(' * 判据：`tests/Unit/Text/LineBreakTest.php` 跑官方')
lines.append(' *   `tests/Data/UCD-%s/LineBreakTest.txt`（同版）。' % UNICODE_VERSION)
lines.append(' *')
lines.append(' * ★ 编码见 `tools/ucd.py`：varint 差分三元组 `[start, end, value]`，缺省 AL；')
lines.append(' *   ASCII 直查 128 字节原串；FLAGS 为位掩码表。')
lines.append(' * ★ LB1 的解析在生成期完成（AI/SG/XX→AL、CJ→NS、SA 按 GC 拆 CM/AL），')
lines.append(' *   运行时拿到的类可直接套规则。')
lines.append(' *')
lines.append(' * @internal')
lines.append(' */')
lines.append('final class LineBreakData')
lines.append('{')
lines.append('    /** 输入指纹（LineBreak / GC / EAW / emoji-data） */')
lines.append("    public const string SOURCE_SHA256 = '%s';" % sha)
lines.append('')
for i, name in enumerate(CLASSES):
    lines.append('    public const int %s = %d;' % (name, i + 1))
lines.append('')
for name, bit in FLAGS:
    lines.append('    public const int %s = %d;' % (name, bit))
lines.append('')
lines.append('    /** ASCII 0x00–0x7F 的解析后类（直查，不二分） */')
lines.append('    public const string ASCII = %s;' % ucd.php_bytes(ascii_table))
lines.append('')
lines.append('    /** varint 差分三元组 `[start, end, class]`（非 ASCII，缺省 AL） */')
lines.append('    public const string RANGES = %s;' % ucd.php_bytes(encoded_ranges))
lines.append('')
lines.append('    /** varint 差分三元组 `[start, end, flags]`（缺省 0） */')
lines.append('    public const string FLAGS = %s;' % ucd.php_bytes(encoded_flags))
lines.append('}')

out = os.path.join(root, 'src', 'Text', 'Unicode', 'Data', 'LineBreakData.php')
ucd.write(out, lines)
print('wrote %s : %d 条类区间，%d 条 flags 区间；表 %d / %d 字节，文件 %d 字节，指纹 %s'
      % (out, len(non_ascii), len(flag_rows), len(encoded_ranges), len(encoded_flags),
         os.path.getsize(out), sha))
