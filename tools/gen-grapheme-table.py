#!/usr/bin/env python3
"""从 UCD 生成 UAX #29 字素簇边界属性表 → src/Text/GraphemeBreakData.php。

用法（UCD 两份文件先落到 _build/ucd/，目录可作第一个参数覆盖）：

    mkdir -p _build/ucd
    curl -o _build/ucd/GraphemeBreakProperty.txt \
        https://www.unicode.org/Public/16.0.0/ucd/auxiliary/GraphemeBreakProperty.txt
    curl -o _build/ucd/emoji-data.txt \
        https://www.unicode.org/Public/16.0.0/ucd/emoji/emoji-data.txt
    curl -o _build/ucd/DerivedCoreProperties.txt \
        https://www.unicode.org/Public/16.0.0/ucd/DerivedCoreProperties.txt
    python tools/gen-grapheme-table.py

判据不在本脚本，在 `tests/Unit/Text/GraphemeTest.php`：它跑官方
`GraphemeBreakTest.txt`（同版、随测试入库）。**表与判据是两个来源** —— 用本脚本
自己核对自己是零信息量的（同一条纪律见 `tools/i18n.php` 头注）。

★ 为什么是"提交生成物"而不是构建期生成：与 `font-gen-glyphs.py` 同一条理由 ——
  运行时只读固定数据 ⇒ 换机器后边界逐字节相同，构建链也不用联网。

★ 为什么把谚文音节块（U+AC00–U+D7A3）从表里剔掉：那一段在 UCD 里是 798 条
  LV/LVT 逐音节交替（每个音节按有无终声各占一条），占整表一半以上。它同时是一条
  **规范可算**的规则 `(cp-0xAC00)%28==0 ⇒ LV`（Unicode 谚文音节分解），
  所以本脚本**断言**该段每条都是 LV/LVT 后剔除，运行时由 `Grapheme::classOf()` 现算。
  断言不是装饰：哪天 UCD 往这段塞进别的属性，这里会响亮失败而不是静默丢边界。

★ 为什么合并相邻同属性区间：UCD 按码位块分段写，同一属性常有首尾相接的两段；
  不合并只是多几条，但表越大越难在升级 diff 里看清"到底哪一段变了"。
"""
import hashlib
import os
import re
import sys

# 版本锚点：与 tests/Data/GraphemeBreakTest-*.txt 必须同版，换版本是**一次提交**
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

HANGUL_FIRST, HANGUL_LAST = 0xAC00, 0xD7A3

here = os.path.dirname(os.path.abspath(__file__))
root = os.path.dirname(here)
ucd = sys.argv[1] if len(sys.argv) > 1 else os.path.join(root, '_build', 'ucd')
gbp_path = os.path.join(ucd, 'GraphemeBreakProperty.txt')
emoji_path = os.path.join(ucd, 'emoji-data.txt')
dcp_path = os.path.join(ucd, 'DerivedCoreProperties.txt')

for path in (gbp_path, emoji_path, dcp_path):
    if not os.path.exists(path):
        sys.exit('缺 %s\n（下载地址见本脚本头注；UCD %s）' % (path, UNICODE_VERSION))


def parse(path, wanted):
    """`0600..0605 ; Prepend # ...` / `00A9 ; Extended_Pictographic# ...` → [(start, end, name)]"""
    out = []
    with open(path, encoding='utf-8') as f:
        for raw in f:
            line = raw.split('#', 1)[0].strip()
            if not line or ';' not in line:
                continue
            span, name = line.split(';', 1)
            name = name.strip()
            if name != wanted:
                continue
            span = span.strip()
            if '..' in span:
                a, b = span.split('..')
                out.append((int(a, 16), int(b, 16), name))
            else:
                cp = int(span, 16)
                out.append((cp, cp, name))
    return out


def check_version(path, pattern):
    """两份文件的版本行格式不同（`-16.0.0.txt` vs `Emoji Version 16.0`），各给一条正则"""
    with open(path, encoding='utf-8') as f:
        head = f.read(600)
    m = re.search(pattern, head, re.M)
    if not m:
        sys.exit('%s 头部没有版本行，不猜' % path)
    got = m.group(1)
    if got == '16.0':
        got = '16.0.0'  # UTS #51 只写到次版本
    if got != UNICODE_VERSION:
        sys.exit('%s 是 %s，本脚本锚 %s —— 换版本要连判据文件一起换'
                 % (path, got, UNICODE_VERSION))


def merge(rows):
    """相邻且同属性 ⇒ 合成一段（UCD 的块边界会切出首尾相接的同属性段）"""
    rows = sorted(rows)
    out = []
    for start, end, name in rows:
        if out and out[-1][2] == name and out[-1][1] + 1 == start:
            out[-1] = (out[-1][0], end, name)
        else:
            out.append((start, end, name))
    return out


def triples(rows):
    """→ (去重后的区间, 被剔除的谚文音节条数)"""
    kept = []
    dropped = 0
    for start, end, name in merge(rows):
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


check_version(gbp_path, r'^#\s*GraphemeBreakProperty-(\d+\.\d+\.\d+)\.txt')
check_version(emoji_path, r'^# Used with Emoji Version (\d+\.\d+)')
check_version(dcp_path, r'^#\s*DerivedCoreProperties-(\d+\.\d+\.\d+)\.txt')

gcb = []
with open(gbp_path, encoding='utf-8') as f:
    for raw in f:
        line = raw.split('#', 1)[0].strip()
        if not line or ';' not in line:
            continue
        span, name = line.split(';', 1)
        name = name.strip()
        if name not in CLASSES:
            sys.exit('未登记的属性 %s —— 加到 CLASSES 并同步 GraphemeBreakData 的 const' % name)
        span = span.strip()
        if '..' in span:
            a, b = span.split('..')
            gcb.append((int(a, 16), int(b, 16), name))
        else:
            cp = int(span, 16)
            gcb.append((cp, cp, name))

ranges, dropped = triples(gcb)
pict, _ = triples(parse(emoji_path, 'Extended_Pictographic'))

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
            incb_rows.append((int(a, 16), int(b, 16), 'InCB_' + parts[2]))
        else:
            cp = int(span, 16)
            incb_rows.append((cp, cp, 'InCB_' + parts[2]))

incb = merge(incb_rows)

# 自检：排序、不重叠。重叠意味着 UCD 换了写法，宁可停
prev_end = -1
for start, end, _ in ranges:
    if start <= prev_end:
        sys.exit('区间重叠 @ %X（前段到 %X）' % (start, prev_end))
    prev_end = end

prev_end = -1
for start, end, name in incb:
    if start <= prev_end:
        sys.exit('InCB 区间重叠 @ %X —— 三个取值本应互斥' % start)
    prev_end = end

total = sum(end - start + 1 for start, end, _ in ranges) + (HANGUL_LAST - HANGUL_FIRST + 1)

lines = []
lines.append('<?php')
lines.append('declare(strict_types=1);')
lines.append('')
lines.append('namespace Drift\\Text;')
lines.append('')
lines.append('/**')
lines.append(' * UAX #29 字素簇边界数据 —— **生成物，不要手改**。')
lines.append(' *')
lines.append(' * 生成：`python tools/gen-grapheme-table.py`（读 UCD %s 的' % UNICODE_VERSION)
lines.append(' *   `auxiliary/GraphemeBreakProperty.txt` 与 `emoji/emoji-data.txt`）。')
lines.append(' * 判据：`tests/Unit/Text/GraphemeTest.php` 跑官方 `GraphemeBreakTest.txt`（同版）。')
lines.append(' *')
lines.append(' * ★ 编码是**扁平三元组** `[start, end, class, ...]`，升序、不重叠：二分只在一维上走，')
lines.append(' *   比嵌套数组少一层指针。查不到 ⇒ `OTHER`。')
lines.append(' * ★ **谚文音节块（U+AC00–U+D7A3）不在表里**：UCD 给了 798 条 LV/LVT 逐音节交替，')
lines.append(' *   而 `(cp-0xAC00)%28==0 ⇒ LV` 是规范可算的，由 {@see Grapheme::classOf()} 现算。')
lines.append(' *   生成时断言过那段只有 LV/LVT，且没有区间跨越它的边界。')
lines.append(' * ★ `PICT` 是**正交**属性（Extended_Pictographic），与上面的类各查各的表：')
lines.append(' *   它只被 GB11（`ExtPict Extend* ZWJ × ExtPict`）用到，混进类里会让每条规则都要多问一次。')
lines.append(' * ★ `INCB` 是另一条独立属性（Indic_Conjunct_Break），取值互斥，只被 GB9c 用：')
lines.append(' *   `Consonant [Extend Linker]* Linker [Extend Linker]* × Consonant`。')
lines.append(' *   它与 GCB 的 Extend **不是同一集合**（那条规则问的是 InCB），别互相顶替。')
lines.append(' *')
lines.append(' * @internal')
lines.append(' */')
lines.append('final class GraphemeBreakData')
lines.append('{')
lines.append("    /** UCD 版本；换版本时本文件与判据文件必须同一次换 */")
lines.append("    public const string VERSION = '%s';" % UNICODE_VERSION)
lines.append('')
lines.append('    /** 输入指纹，便于核对"这张表到底从哪来"（生成器不联网，指纹只作证据） */')
lines.append("    public const string SOURCE_SHA256 = '%s/%s/%s';"
             % (hashlib.sha256(open(gbp_path, 'rb').read()).hexdigest()[:16],
                hashlib.sha256(open(emoji_path, 'rb').read()).hexdigest()[:16],
                hashlib.sha256(open(dcp_path, 'rb').read()).hexdigest()[:16]))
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
lines.append('    /**')
lines.append('     * 扁平三元组 `[start, end, class]`，升序不重叠。')
lines.append('     *')
lines.append('     * @var list<int>')
lines.append('     */')
lines.append('    public const array RANGES = [')
for start, end, name in ranges:
    lines.append('        0x%04X, 0x%04X, %d,   // %s'
                 % (start, end, CLASSES[name], name))
lines.append('    ];')
lines.append('')
lines.append('    /**')
lines.append('     * 扁平二元组 `[start, end]`：Extended_Pictographic。')
lines.append('     *')
lines.append('     * @var list<int>')
lines.append('     */')
lines.append('    public const array PICT = [')
for start, end, _ in pict:
    lines.append('        0x%04X, 0x%04X,' % (start, end))
lines.append('    ];')
lines.append('')
lines.append('    // Indic_Conjunct_Break（GB9c 专用；三值互斥，0 = 不参与）')
lines.append('    public const int INCB_LINKER = 1;')
lines.append('    public const int INCB_CONSONANT = 2;')
lines.append('    public const int INCB_EXTEND = 3;')
lines.append('')
lines.append('    /**')
lines.append('     * 扁平三元组 `[start, end, incb]`，升序不重叠。')
lines.append('     *')
lines.append('     * @var list<int>')
lines.append('     */')
lines.append('    public const array INCB = [')
for start, end, name in incb:
    lines.append('        0x%04X, 0x%04X, %d,   // %s'
                 % (start, end, INCB[name[5:]], name[5:]))
lines.append('    ];')
lines.append('}')
lines.append('')

out = os.path.join(root, 'src', 'Text', 'GraphemeBreakData.php')
with open(out, 'w', encoding='utf-8', newline='\n') as f:
    f.write('\n'.join(lines))
print('wrote %s : %d 段 GCB（剔掉谚文音节 %d 段，覆盖 %d 码位）+ %d 段 ExtPict, %d bytes'
      % (out, len(ranges), dropped, total, len(pict), os.path.getsize(out)))
