#!/usr/bin/env python3
"""从 UCD 生成 UAX #15 规范化表 → src/Text/Unicode/Data/NormalizationData.php。

用法（UCD 文件先落到 _build/ucd/，目录可作第一个参数覆盖）：

    curl -o _build/ucd/UnicodeData.txt https://www.unicode.org/Public/16.0.0/ucd/UnicodeData.txt
    curl -o _build/ucd/CompositionExclusions.txt https://www.unicode.org/Public/16.0.0/ucd/CompositionExclusions.txt
    curl -o _build/ucd/DerivedNormalizationProps.txt https://www.unicode.org/Public/16.0.0/ucd/DerivedNormalizationProps.txt
    python tools/gen-normalization-table.py

判据：`tests/Data/UCD-16.0.0/NormalizationTest.txt`（同版、随测试入库）。

★ 四张表：CCC（组合类）、DECOMP（规范分解）、COMPAT（兼容分解）、COMPOSE（合成对）。
  DECOMP / COMPAT 的 value 是 `SEQ` 字节串里的起点（varint 码位序列，以 0 结尾）；
  COMPOSE 的 value 是合成结果码位，键 `start<<21 | combining`（两者 < 0x110000）。
  编码见 `tools/ucd.py`；与 `UnicodeData::decode()` 同式。
★ Hangul 音节的分解/合成走算法（UAX #15 §3.12），不进表。
"""
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import ucd

UNICODE_VERSION = '16.0.0'
SBASE, LBASE, VBASE, TBASE = 0xAC00, 0x1100, 0x1161, 0x11A7
LCOUNT, VCOUNT, TCOUNT, NCOUNT = 19, 21, 28, 588
SCOUNT = NCOUNT * TCOUNT

here = os.path.dirname(os.path.abspath(__file__))
root = os.path.dirname(here)
ucd_dir = sys.argv[1] if len(sys.argv) > 1 else os.path.join(root, '_build', 'ucd')
files = {
    'data': os.path.join(ucd_dir, 'UnicodeData.txt'),
    'excl': os.path.join(ucd_dir, 'CompositionExclusions.txt'),
    'props': os.path.join(ucd_dir, 'DerivedNormalizationProps.txt'),
}
for key, path in files.items():
    if not os.path.exists(path):
        sys.exit('缺 %s（下载地址见本脚本头注；UCD %s）' % (path, UNICODE_VERSION))
if ucd.read_version(root) != UNICODE_VERSION:
    sys.exit('UnicodeData::VERSION 与本脚本锚的 %s 不一致' % UNICODE_VERSION)
# UnicodeData.txt 按 UCD 惯例没有版本头：由另两文件的头部锚版本，并校验首尾码位防串版
ucd.check_version(files['excl'], r'^#\s*CompositionExclusions-(\d+\.\d+\.\d+)\.txt', UNICODE_VERSION)
ucd.check_version(files['props'], r'^#\s*DerivedNormalizationProps-(\d+\.\d+\.\d+)\.txt', UNICODE_VERSION)

# 码位属性
ccc = {}
decomp = {}
compat = {}
first_cp = None
last_cp = None
with open(files['data'], encoding='utf-8') as f:
    for raw in f:
        line = raw.rstrip('\n').split(';')
        if len(line) < 6:
            continue
        cp = int(line[0], 16)
        if first_cp is None:
            first_cp = cp
        last_cp = cp
        if line[3] != '0':
            ccc[cp] = int(line[3])
        mapping = line[5].strip()
        if mapping:
            parts = mapping.split()
            if parts[0].startswith('<'):
                compat[cp] = [int(x, 16) for x in parts[1:]]
            else:
                decomp[cp] = [int(x, 16) for x in parts]

# 合成排除：显式表 + Full_Composition_Exclusion
excluded = set()
for raw in open(files['excl'], encoding='utf-8'):
    line = raw.split('#', 1)[0].strip()
    if line:
        excluded.add(int(line, 16))
for raw in open(files['props'], encoding='utf-8'):
    line = raw.split('#', 1)[0].strip()
    if not line:
        continue
    fields = [x.strip() for x in line.split(';')]
    if len(fields) >= 2 and fields[1] == 'Full_Composition_Exclusion':
        span = fields[0]
        if '..' in span:
            a, b = span.split('..')
            excluded.update(range(int(a, 16), int(b, 16) + 1))
        else:
            excluded.add(int(span, 16))

# 合成对：规范分解恰好两项、且结果不在排除表。Hangul 音节由算法接管。
compose = {}
for cp, parts in decomp.items():
    if len(parts) != 2 or cp in excluded or SBASE <= cp < SBASE + SCOUNT:
        continue
    key = (parts[0] << 21) | parts[1]
    if key in compose:
        sys.exit('合成对冲突 U+%04X' % cp)
    compose[key] = cp

# Hangul 算法区间不再进分解表（生成器与运行时同式，避免两份真相）
decomp = {cp: parts for cp, parts in decomp.items() if not (SBASE <= cp < SBASE + SCOUNT)}

# 序列串：所有分解序列连写，varint 码位 + 0 终止；value = 序列起点字节偏移
def build_seq(table):
    buf = bytearray()
    offsets = {}
    for cp in sorted(table):
        offsets[cp] = len(buf)
        for codepoint in table[cp]:
            ucd._put(buf, codepoint)
        buf.append(0)  # 终止符：码位 0 不会出现在本表（U+0000 无分解）
    offsets['__len__'] = len(buf)
    return bytes(buf), offsets

seq_c, off_c = build_seq(decomp)
seq_k, off_k = build_seq(compat)

ccc_rows = [(cp, cp, value) for cp, value in sorted(ccc.items())]
decomp_rows = [(cp, cp, off_c[cp]) for cp in sorted(decomp)]
compat_rows = [(cp, cp, off_k[cp]) for cp in sorted(compat)]
compose_rows = sorted((key >> 21, key & 0x1FFFFF, value) for key, value in compose.items())
compose_data = bytearray()
for a, b, c in compose_rows:
    for value in (a, b, c):
        ucd._put(compose_data, value)

header = [
    '<?php',
    'declare(strict_types=1);',
    '',
    'namespace Drift\\Text\\Unicode\\Data;',
    '',
    '/**',
    ' * UAX #15 规范化表（UCD %s 生成物，勿手改）。' % UNICODE_VERSION,
    ' * 来源：UnicodeData.txt / CompositionExclusions.txt / DerivedNormalizationProps.txt',
    ' * （sha256 前 16 位：%s / %s / %s）。'
    % (ucd.sha16(files['data']), ucd.sha16(files['excl']), ucd.sha16(files['props'])),
    ' * CCC 非零组合类；DECOMP / COMPAT 的 value 是 SEQ_* 字节串起点（varint 码位，0 终止）；',
    ' * COMPOSE 是 `(starter, combining, composite)` 三元组 varint 流；Hangul 音节走算法。',
    ' */',
    'final class NormalizationData',
    '{',
    '    public const string CCC = %s;' % ucd.php_bytes(ucd.encode_ranges(ccc_rows)),
    '    public const string DECOMP = %s;' % ucd.php_bytes(ucd.encode_ranges(decomp_rows)),
    '    public const string COMPAT = %s;' % ucd.php_bytes(ucd.encode_ranges(compat_rows)),
    '    public const string SEQ_C = %s;' % ucd.php_bytes(seq_c),
    '    public const string SEQ_K = %s;' % ucd.php_bytes(seq_k),
    '    public const string COMPOSE = %s;' % ucd.php_bytes(bytes(compose_data)),
    '}',
]
ucd.write(os.path.join(root, 'src', 'Text', 'Unicode', 'Data', 'NormalizationData.php'), header)

print('ccc=%d decomp=%d compat=%d compose=%d seqC=%dB seqK=%dB compose=%dB'
      % (len(ccc_rows), len(decomp_rows), len(compat_rows), len(compose_rows),
         off_c['__len__'], off_k['__len__'], len(compose_data)))
