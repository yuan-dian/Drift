#!/usr/bin/env python3
"""从 UCD 生成 UAX #24 Script 属性表 → src/Text/Unicode/Data/ScriptData.php。

用法（UCD 文件先落到 _build/ucd/，目录可作第一个参数覆盖）：

    mkdir -p _build/ucd
    curl -o _build/ucd/Scripts.txt https://www.unicode.org/Public/16.0.0/ucd/Scripts.txt
    curl -o _build/ucd/PropertyValueAliases.txt https://www.unicode.org/Public/16.0.0/ucd/PropertyValueAliases.txt
    python tools/gen-script-table.py

判据：`tests/Data/UCD-16.0.0/Scripts.txt`（同版、随测试入库）。

★ 表值 = ISO 15924 四字母标签（`Latn` / `Hani` / `Zyyy` …），长名到短码的映射来自
  PropertyValueAliases.txt；默认 Unknown（`Zzzz`，下标 0）。
★ 编码见 `tools/ucd.py`；与 `UnicodeData::decode()` 同式。
"""
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import ucd

UNICODE_VERSION = '16.0.0'

here = os.path.dirname(os.path.abspath(__file__))
root = os.path.dirname(here)
ucd_dir = sys.argv[1] if len(sys.argv) > 1 else os.path.join(root, '_build', 'ucd')
scripts_path = os.path.join(ucd_dir, 'Scripts.txt')
aliases_path = os.path.join(ucd_dir, 'PropertyValueAliases.txt')

for path in (scripts_path, aliases_path):
    if not os.path.exists(path):
        sys.exit('缺 %s（下载地址见本脚本头注；UCD %s）' % (path, UNICODE_VERSION))

if ucd.read_version(root) != UNICODE_VERSION:
    sys.exit('UnicodeData::VERSION 与本脚本锚的 %s 不一致' % UNICODE_VERSION)

ucd.check_version(scripts_path, r'^#\s*Scripts-(\d+\.\d+\.\d+)\.txt', UNICODE_VERSION)
ucd.check_version(aliases_path, r'^#\s*PropertyValueAliases-(\d+\.\d+\.\d+)\.txt', UNICODE_VERSION)

# 长名 / 短码 → 四字母码
name_to_code = {}
with open(aliases_path, encoding='utf-8') as f:
    for raw in f:
        line = raw.split('#', 1)[0].strip()
        if not line:
            continue
        parts = [p.strip() for p in line.split(';')]
        if len(parts) >= 3 and parts[0] == 'sc':
            name_to_code[parts[1]] = parts[1]
            name_to_code[parts[2]] = parts[1]

rows = []
for start, end, value in ucd.parse_rows(scripts_path):
    code = name_to_code.get(value)
    if code is None or len(code) != 4:
        sys.exit('未登记的脚本名 %s' % value)
    rows.append((start, end, code))
rows = ucd.merge(rows)

codes = ['Zzzz'] + sorted({code for _, _, code in rows if code != 'Zzzz'})
index = {code: i for i, code in enumerate(codes)}
if len(codes) > 255:
    sys.exit('脚本数超过 255，ASCII 字节索引放不下')

ascii_idx = bytearray(128)
for start, end, code in rows:
    for cp in range(max(start, 0), min(end, 127) + 1):
        ascii_idx[cp] = index[code]

encoded = []
for start, end, code in rows:
    if code == 'Zzzz' or end < 0x80:
        continue
    encoded.append((max(start, 0x80), end, index[code]))
data = ucd.encode_ranges(encoded)

lines = [
    '<?php',
    'declare(strict_types=1);',
    '',
    'namespace Drift\\Text\\Unicode\\Data;',
    '',
    '/**',
    ' * UAX #24 Script 属性表（UCD %s 生成物，勿手改）。' % UNICODE_VERSION,
    ' * 来源：Scripts.txt + PropertyValueAliases.txt（sha256 前 16 位：%s / %s）。'
    % (ucd.sha16(scripts_path), ucd.sha16(aliases_path)),
    ' * CODES 每 4 字节一个 ISO 15924 标签（下标 0 = Zzzz）；ASCII 直查 128 字节索引；',
    ' * 其余码位走 varint 差分三元组（value = CODES 下标），默认 0。',
    ' */',
    'final class ScriptData',
    '{',
    "    public const string CODES = '%s';" % ''.join(codes),
    '    public const string ASCII = %s;' % ucd.php_bytes(bytes(ascii_idx)),
    '    public const string RANGES = %s;' % ucd.php_bytes(data),
    '}',
]
ucd.write(os.path.join(root, 'src', 'Text', 'Unicode', 'Data', 'ScriptData.php'), lines)
print('ScriptData: %d 脚本 / %d 区间 / 表 %d 字节' % (len(codes), len(encoded), len(data)))
