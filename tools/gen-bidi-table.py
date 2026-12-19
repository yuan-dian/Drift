#!/usr/bin/env python3
"""从 UCD 生成 UAX #9 双向文本属性表 → src/Text/Unicode/Data/BidiData.php。

用法（UCD 文件先落到 _build/ucd/，目录可作第一个参数覆盖）：

    mkdir -p _build/ucd
    curl -o _build/ucd/DerivedBidiClass.txt https://www.unicode.org/Public/16.0.0/ucd/extracted/DerivedBidiClass.txt
    curl -o _build/ucd/BidiBrackets.txt https://www.unicode.org/Public/16.0.0/ucd/BidiBrackets.txt
    curl -o _build/ucd/BidiMirroring.txt https://www.unicode.org/Public/16.0.0/ucd/BidiMirroring.txt
    python tools/gen-bidi-table.py

判据：`tests/Data/UCD-16.0.0/BidiCharacterTest.txt` / `BidiTest.txt`（同版、随测试入库）。

★ Bidi_Class 表：默认 L（`@missing` 行给出未分配码位的 R/AL/ET 默认，按文件顺序叠加，
  显式行覆盖默认）；ASCII 直查 128 字节，非 ASCII 只列非 L 区间（varint 差分三元组）。
★ 括号表 `BRACKETS`：三元组 `[cp, cp, (paired << 1) | isOpen]`；镜像表 `MIRROR`：
  三元组 `[cp, cp, mirror]`。两表都是稀疏点表（key == start == end）。
★ 编码见 `tools/ucd.py`；与 `UnicodeData::decode()` 同式。
"""
import os
import re
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import ucd

UNICODE_VERSION = '16.0.0'

# 缩写 → BidiData 常量值（L = 0 是默认，不写表）
CLASSES = {
    'L': 0, 'R': 1, 'AL': 2, 'EN': 3, 'ES': 4, 'ET': 5, 'AN': 6, 'CS': 7,
    'NSM': 8, 'BN': 9, 'B': 10, 'S': 11, 'WS': 12, 'ON': 13, 'LRE': 14,
    'LRO': 15, 'RLE': 16, 'RLO': 17, 'PDF': 18, 'LRI': 19, 'RLI': 20,
    'FSI': 21, 'PDI': 22,
}
LONG_NAMES = {
    'Left_To_Right': 'L',
    'Right_To_Left': 'R',
    'Arabic_Letter': 'AL',
    'European_Number': 'EN',
    'European_Separator': 'ES',
    'European_Terminator': 'ET',
    'Arabic_Number': 'AN',
    'Common_Separator': 'CS',
    'Nonspacing_Mark': 'NSM',
    'Boundary_Neutral': 'BN',
    'Paragraph_Separator': 'B',
    'Segment_Separator': 'S',
    'White_Space': 'WS',
    'Other_Neutral': 'ON',
    'Left_To_Right_Embedding': 'LRE',
    'Left_To_Right_Override': 'LRO',
    'Right_To_Left_Embedding': 'RLE',
    'Right_To_Left_Override': 'RLO',
    'Pop_Directional_Format': 'PDF',
    'Left_To_Right_Isolate': 'LRI',
    'Right_To_Left_Isolate': 'RLI',
    'First_Strong_Isolate': 'FSI',
    'Pop_Directional_Isolate': 'PDI',
}

here = os.path.dirname(os.path.abspath(__file__))
root = os.path.dirname(here)
ucd_dir = sys.argv[1] if len(sys.argv) > 1 else os.path.join(root, '_build', 'ucd')
bidi_path = os.path.join(ucd_dir, 'DerivedBidiClass.txt')
brackets_path = os.path.join(ucd_dir, 'BidiBrackets.txt')
mirror_path = os.path.join(ucd_dir, 'BidiMirroring.txt')

for path in (bidi_path, brackets_path, mirror_path):
    if not os.path.exists(path):
        sys.exit('缺 %s（下载地址见本脚本头注；UCD %s）' % (path, UNICODE_VERSION))

if ucd.read_version(root) != UNICODE_VERSION:
    sys.exit('UnicodeData::VERSION 与本脚本锚的 %s 不一致' % UNICODE_VERSION)

ucd.check_version(bidi_path, r'^#\s*DerivedBidiClass-(\d+\.\d+\.\d+)\.txt', UNICODE_VERSION)
ucd.check_version(brackets_path, r'^#\s*BidiBrackets-(\d+\.\d+\.\d+)\.txt', UNICODE_VERSION)
ucd.check_version(mirror_path, r'^#\s*BidiMirroring-(\d+\.\d+\.\d+)\.txt', UNICODE_VERSION)


def cls_of(token):
    token = token.strip()
    name = LONG_NAMES.get(token, token)
    if name not in CLASSES:
        sys.exit('未登记的 Bidi_Class %s' % token)
    return CLASSES[name]


# 1.1M 字节表：@missing 按文件顺序叠加，显式行覆盖 —— 直接按码位填最简单且无区间算术风险
table = bytearray(0x110000)
with open(bidi_path, encoding='utf-8') as f:
    text = f.read()

for m in re.finditer(r'^#\s*@missing:\s*([0-9A-F]+)\.\.([0-9A-F]+)\s*;\s*(\w+)', text, re.M):
    start, end = int(m.group(1), 16), int(m.group(2), 16)
    table[start:end + 1] = bytes([cls_of(m.group(3))]) * (end - start + 1)

explicit = []
for raw in text.splitlines():
    line = raw.split('#', 1)[0].strip()
    if not line or ';' not in line:
        continue
    span, token = line.split(';', 1)
    span = span.strip()
    cls = cls_of(token)
    if '..' in span:
        a, b = span.split('..')
        start, end = int(a, 16), int(b, 16)
    else:
        start = end = int(span, 16)
    table[start:end + 1] = bytes([cls]) * (end - start + 1)
    explicit.append((start, end, cls))

# 压缩成区间（只留非 L）
ranges = []
cp = 0
while cp < 0x110000:
    cls = table[cp]
    end = cp
    while end + 1 < 0x110000 and table[end + 1] == cls:
        end += 1
    if cls != CLASSES['L']:
        ranges.append((cp, end, cls))
    cp = end + 1

ascii_table = bytes(table[:128])
non_ascii = [(max(s, 0x80), e, c) for s, e, c in ranges if e >= 0x80]

# 括号与镜像点表
brackets = []
for raw in open(brackets_path, encoding='utf-8'):
    line = raw.split('#', 1)[0].strip()
    if not line:
        continue
    parts = [p.strip() for p in line.split(';')]
    cp = int(parts[0], 16)
    paired = int(parts[1], 16)
    is_open = parts[2] == 'o'
    brackets.append((cp, cp, (paired << 1) | (1 if is_open else 0)))
brackets.sort()

mirror = []
for raw in open(mirror_path, encoding='utf-8'):
    line = raw.split('#', 1)[0].strip()
    if not line:
        continue
    parts = [p.strip() for p in line.split(';')]
    cp = int(parts[0], 16)
    to = int(parts[1], 16)
    mirror.append((cp, cp, to))
mirror.sort()
# 镜像映射两端 UTF-8 字节长度必须相同：整形端口按同长替换镜像串，偏移才不变
for cp, _, to in mirror:
    if len(chr(cp).encode('utf-8')) != len(chr(to).encode('utf-8')):
        sys.exit('镜像码位 %04X → %04X 的 UTF-8 字节长度不同' % (cp, to))

encoded_ranges = ucd.encode_ranges(non_ascii)
encoded_brackets = ucd.encode_ranges(brackets)
encoded_mirror = ucd.encode_ranges(mirror)
sha = '/'.join(ucd.sha16(p) for p in (bidi_path, brackets_path, mirror_path))

lines = []
lines.append('<?php')
lines.append('declare(strict_types=1);')
lines.append('')
lines.append('namespace Drift\\Text\\Unicode\\Data;')
lines.append('')
lines.append('/**')
lines.append(' * UAX #9 双向文本属性数据 —— **生成物，不要手改**。')
lines.append(' *')
lines.append(' * 生成：`python tools/gen-bidi-table.py`（读 UCD %s 的 DerivedBidiClass /' % UNICODE_VERSION)
lines.append(' *   BidiBrackets / BidiMirroring）。')
lines.append(' * 判据：`tests/Unit/Text/BidiTest.php` 跑官方 BidiCharacterTest / BidiTest（同版）。')
lines.append(' *')
lines.append(' * ★ 编码见 `tools/ucd.py`：varint 差分三元组，缺省 L；ASCII 直查 128 字节；')
lines.append(' *   BRACKETS 的 value = `(paired << 1) | isOpen`；MIRROR 的 value = 镜像码位。')
lines.append(' *')
lines.append(' * @internal')
lines.append(' */')
lines.append('final class BidiData')
lines.append('{')
lines.append('    /** 输入指纹（DerivedBidiClass / BidiBrackets / BidiMirroring） */')
lines.append("    public const string SOURCE_SHA256 = '%s';" % sha)
lines.append('')
for name, value in CLASSES.items():
    lines.append('    public const int %s = %d;' % (name, value))
lines.append('')
lines.append('    /** ASCII 0x00–0x7F 的 Bidi_Class（直查，不二分） */')
lines.append('    public const string ASCII = %s;' % ucd.php_bytes(ascii_table))
lines.append('')
lines.append('    /** varint 差分三元组 `[start, end, class]`（非 ASCII，缺省 L） */')
lines.append('    public const string RANGES = %s;' % ucd.php_bytes(encoded_ranges))
lines.append('')
lines.append('    /** varint 差分三元组 `[cp, cp, (paired << 1) | isOpen]`（Bidi_Paired_Bracket） */')
lines.append('    public const string BRACKETS = %s;' % ucd.php_bytes(encoded_brackets))
lines.append('')
lines.append('    /** varint 差分三元组 `[cp, cp, mirror]`（Bidi_Mirroring_Glyph） */')
lines.append('    public const string MIRROR = %s;' % ucd.php_bytes(encoded_mirror))
lines.append('}')

out = os.path.join(root, 'src', 'Text', 'Unicode', 'Data', 'BidiData.php')
ucd.write(out, lines)
print('wrote %s : %d 条类区间，%d 个括号，%d 个镜像；表 %d / %d / %d 字节，文件 %d 字节'
      % (out, len(non_ascii), len(brackets), len(mirror),
         len(encoded_ranges), len(encoded_brackets), len(encoded_mirror), os.path.getsize(out)))
