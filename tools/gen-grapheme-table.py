#!/usr/bin/env python3
"""从 UCD 生成 UAX #29 字素簇边界属性表 → src/Text/Unicode/Data/GraphemeBreakData.php。

用法（UCD 文件先落到 _build/ucd/，目录可作第一个参数覆盖）：

    mkdir -p _build/ucd
    curl -o _build/ucd/GraphemeBreakProperty.txt \
        https://www.unicode.org/Public/16.0.0/ucd/auxiliary/GraphemeBreakProperty.txt
    curl -o _build/ucd/emoji-data.txt \
        https://www.unicode.org/Public/16.0.0/ucd/emoji/emoji-data.txt
    curl -o _build/ucd/DerivedCoreProperties.txt \
        https://www.unicode.org/Public/16.0.0/ucd/DerivedCoreProperties.txt
    python tools/gen-grapheme-table.py

判据不在本脚本，在 `tests/Unit/Text/GraphemeTest.php`：它跑官方
`tests/Data/UCD-16.0.0/GraphemeBreakTest.txt`（同版、随测试入库）。**表与判据是
两个来源** —— 用本脚本自己核对自己是零信息量的（同一条纪律见 `tools/i18n.php` 头注）。

★ 为什么是"提交生成物"而不是构建期生成：与 `font-gen-glyphs.py` 同一条理由 ——
  运行时只读固定数据 ⇒ 换机器后边界逐字节相同，构建链也不用联网。
★ 表编码（varint 差分 + ASCII 直查）在 `tools/ucd.py`；与 `UnicodeData::decode()`
  同式，改编码两边一起改。
★ 为什么把谚文音节块（U+AC00–U+D7A3）从表里剔掉：那一段在 UCD 里是 798 条
  LV/LVT 逐音节交替（每个音节按有无终声各占一条），占整表一半以上。它同时是一条
  **规范可算**的规则 `(cp-0xAC00)%28==0 ⇒ LV`（Unicode 谚文音节分解），
  所以本脚本**断言**该段每条都是 LV/LVT 后剔除，运行时由 `UnicodeData::graphemeClass()` 现算。
  断言不是装饰：哪天 UCD 往这段塞进别的属性，这里会响亮失败而不是静默丢边界。
"""
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import ucd

# 版本锚点：与 UnicodeData::VERSION、tests/Data/UCD-<版本>/ 必须同版，换版本是**一次提交**
UNICODE_VERSION = '16.0.0'

# 属性名 → GraphemeBreakData 里的常量值。顺序即 const 声明顺序，别随意改号
CLASSES = {
    'CR': 1,
    'LF': 2,
    'Control': 3,
    'Extend': 4,
    'ZWJ': 5,
    'Regional_Indicator': 6,
    'Prepend': 7,
    'SpacingMark': 8,
    'L': 9,
    'V': 10,
    'T': 11,
    'LV': 12,
    'LVT': 13,
}
OTHER = 0

HANGUL_FIRST, HANGUL_LAST = 0xAC00, 0xD7A3

here = os.path.dirname(os.path.abspath(__file__))
root = os.path.dirname(here)
ucd_dir = sys.argv[1] if len(sys.argv) > 1 else os.path.join(root, '_build', 'ucd')
gbp_path = os.path.join(ucd_dir, 'GraphemeBreakProperty.txt')
emoji_path = os.path.join(ucd_dir, 'emoji-data.txt')
dcp_path = os.path.join(ucd_dir, 'DerivedCoreProperties.txt')

for path in (gbp_path, emoji_path, dcp_path):
    if not os.path.exists(path):
        sys.exit('缺 %s\n（下载地址见本脚本头注；UCD %s）' % (path, UNICODE_VERSION))

if ucd.read_version(root) != UNICODE_VERSION:
    sys.exit('UnicodeData::VERSION 与本脚本锚的 %s 不一致' % UNICODE_VERSION)

ucd.check_version(gbp_path, r'^#\s*GraphemeBreakProperty-(\d+\.\d+\.\d+)\.txt', UNICODE_VERSION)
ucd.check_version(emoji_path, r'^# Used with Emoji Version (\d+\.\d+)', UNICODE_VERSION)
ucd.check_version(dcp_path, r'^#\s*DerivedCoreProperties-(\d+\.\d+\.\d+)\.txt', UNICODE_VERSION)


def triples(rows):
    """合并后剔除谚文音节块 → (保留的 [(start, end, name)], 剔除段数)"""
    kept = []
    dropped = 0
    for start, end, name in ucd.merge(rows):
        if start >= HANGUL_FIRST and end <= HANGUL_LAST:
            if name not in ('LV', 'LVT'):
                sys.exit('谚文音节块里出现 %s（%X..%X）—— 该段必须是 LV/LVT 才能剔除'
                         % (name, start, end))
            dropped += 1
            continue
        if start <= HANGUL_LAST and end >= HANGUL_FIRST:
            sys.exit('区间 %X..%X 跨越谚文音节块边界，本脚本的剔除假设不成立' % (start, end))
        kept.append((start, end, name))
    return kept, dropped


gcb = []
for start, end, name in ucd.parse_rows(gbp_path):
    if name not in CLASSES:
        sys.exit('未登记的属性 %s —— 加到 CLASSES 并同步 GraphemeBreakData 的 const' % name)
    gcb.append((start, end, name))

ranges, dropped = triples(gcb)
pict_kept, _ = triples([(s, e, 'PICT') for s, e, _ in ucd.parse_rows(emoji_path, 'Extended_Pictographic')])
pict = [(s, e, 1) for s, e, _ in pict_kept]

# Indic_Conjunct_Break（GB9c 专用）：`094D ; InCB; Linker` 三段式，与 GCB 的写法不同
INCB = {'Linker': 1, 'Consonant': 2, 'Extend': 3}
incb_rows = []
with open(dcp_path, encoding='utf-8') as f:
    for raw in f:
        line = raw.split('#', 1)[0].strip()
        if not line or ';' not in line:
            continue
        parts = [p.strip() for p in line.split(';')]
        if len(parts) != 3 or parts[1] != 'InCB':
            continue
        if parts[2] not in INCB:
            sys.exit('未登记的 InCB 取值 %s' % parts[2])
        span = parts[0]
        if '..' in span:
            a, b = span.split('..')
            incb_rows.append((int(a, 16), int(b, 16), parts[2]))
        else:
            cp = int(span, 16)
            incb_rows.append((cp, cp, parts[2]))
incb = ucd.merge(incb_rows)

# 自检：排序、不重叠。重叠意味着 UCD 换了写法，宁可停
prev_end = -1
for start, end, _ in ranges:
    if start <= prev_end:
        sys.exit('区间重叠 @ %X（前段到 %X）' % (start, prev_end))
    prev_end = end
prev_end = -1
for start, end, _ in incb:
    if start <= prev_end:
        sys.exit('InCB 区间重叠 @ %X —— 三个取值本应互斥' % start)
    prev_end = end


def class_at(cp):
    lo, hi = 0, len(ranges) - 1
    while lo <= hi:
        mid = (lo + hi) // 2
        start, end, name = ranges[mid]
        if cp < start:
            hi = mid - 1
        elif cp > end:
            lo = mid + 1
        else:
            return CLASSES[name]
    return OTHER


total = sum(end - start + 1 for start, end, _ in ranges) + (HANGUL_LAST - HANGUL_FIRST + 1)
ascii_table = bytes(class_at(cp) for cp in range(128))
encoded_ranges = ucd.encode_ranges([(s, e, CLASSES[n]) for s, e, n in ranges])
encoded_pict = ucd.encode_ranges(pict)
encoded_incb = ucd.encode_ranges([(s, e, INCB[n]) for s, e, n in incb])

lines = []
lines.append('<?php')
lines.append('declare(strict_types=1);')
lines.append('')
lines.append('namespace Drift\\Text\\Unicode\\Data;')
lines.append('')
lines.append('/**')
lines.append(' * UAX #29 字素簇边界数据 —— **生成物，不要手改**。')
lines.append(' *')
lines.append(' * 生成：`python tools/gen-grapheme-table.py`（读 UCD %s 的' % UNICODE_VERSION)
lines.append(' *   GraphemeBreakProperty / emoji-data / DerivedCoreProperties）。')
lines.append(' * 判据：`tests/Unit/Text/GraphemeTest.php` 跑官方')
lines.append(' *   `tests/Data/UCD-%s/GraphemeBreakTest.txt`（同版）。' % UNICODE_VERSION)
lines.append(' *')
lines.append(' * ★ 编码见 `tools/ucd.py`：varint 差分三元组 `[start, end, value]`，缺省 OTHER；')
lines.append(' *   ASCII 直查 128 字节原串；PICT 的 value 恒为 1；INCB 三值互斥。')
lines.append(' * ★ 谚文音节块（U+AC00–U+D7A3）不在表里：`(cp-0xAC00)%28==0 ⇒ LV` 由')
lines.append(' *   `UnicodeData::graphemeClass()` 现算（生成时断言过那段只有 LV/LVT）。')
lines.append(' *')
lines.append(' * @internal')
lines.append(' */')
lines.append('final class GraphemeBreakData')
lines.append('{')
lines.append('    /** 输入指纹（GraphemeBreakProperty / emoji-data / DerivedCoreProperties） */')
lines.append("    public const string SOURCE_SHA256 = '%s/%s/%s';"
             % (ucd.sha16(gbp_path), ucd.sha16(emoji_path), ucd.sha16(dcp_path)))
lines.append('')
lines.append('    public const int OTHER = 0;')
lines.append('    public const int CR = 1;')
lines.append('    public const int LF = 2;')
lines.append('    public const int CONTROL = 3;')
lines.append('    public const int EXTEND = 4;')
lines.append('    public const int ZWJ = 5;')
lines.append('    public const int REGIONAL = 6;')
lines.append('    public const int PREPEND = 7;')
lines.append('    public const int SPACING = 8;')
lines.append('    public const int L = 9;')
lines.append('    public const int V = 10;')
lines.append('    public const int T = 11;')
lines.append('    public const int LV = 12;')
lines.append('    public const int LVT = 13;')
lines.append('')
lines.append('    // Indic_Conjunct_Break（GB9c 专用；三值互斥，0 = 不参与）')
lines.append('    public const int INCB_LINKER = 1;')
lines.append('    public const int INCB_CONSONANT = 2;')
lines.append('    public const int INCB_EXTEND = 3;')
lines.append('')
lines.append('    /** ASCII 0x00–0x7F 的 GCB（直查，不二分） */')
lines.append('    public const string ASCII = %s;' % ucd.php_bytes(ascii_table))
lines.append('')
lines.append('    /** varint 差分三元组 `[start, end, gcb]`（缺省 OTHER） */')
lines.append('    public const string RANGES = %s;' % ucd.php_bytes(encoded_ranges))
lines.append('')
lines.append('    /** varint 差分三元组 `[start, end, 1]`：Extended_Pictographic */')
lines.append('    public const string PICT = %s;' % ucd.php_bytes(encoded_pict))
lines.append('')
lines.append('    /** varint 差分三元组 `[start, end, incb]`（缺省 0） */')
lines.append('    public const string INCB = %s;' % ucd.php_bytes(encoded_incb))
lines.append('}')

out = os.path.join(root, 'src', 'Text', 'Unicode', 'Data', 'GraphemeBreakData.php')
ucd.write(out, lines)
print('wrote %s : %d 段 GCB（剔掉谚文音节 %d 段，覆盖 %d 码位）+ %d 段 ExtPict + %d 段 INCB；'
      '表 %d / %d / %d 字节，文件 %d 字节'
      % (out, len(ranges), dropped, total, len(pict), len(incb),
         len(encoded_ranges), len(encoded_pict), len(encoded_incb), os.path.getsize(out)))
