#!/usr/bin/env python3
"""UCD 解析与紧凑属性表编码 —— `tools/gen-*.py` 的公共库。

## 编码（`encode_ranges`）

区间表是升序不重叠的 `(start, end, value)` 三元组，逐条写成三个 LEB128 varint：
`delta = start - prev_end - 1`、`size = end - start`、`value`；首条 `prev_end = -1`。
解码在 `src/Text/Unicode/UnicodeData.php::decode()` —— 两边必须同式。
ASCII（0x00–0x7F）另存 128 字节原串，运行时 `ord()` 直查，不解码。

## 为什么编码而不是 PHP 数组常量

`const array` 在 AOT 下每个元素占一个 zval，字素与断行两张表近万项会把可执行文件
的只读数据段撑大；字符串常量是原始字节，体积 = 编码长度。解码只做一次（首次查询），
之后走缓存数组，查询与数组常量同速。

## 版本锚

`src/Text/Unicode/UnicodeData.php::VERSION` 是唯一版本锚；各生成器锚同一常量并在
输出头写 UCD 版本，判据目录 `tests/Data/UCD-<版本>/` 与它同版。
"""
import hashlib
import os
import re
import sys


def check_version(path, pattern, expected):
    """读 UCD 文件头版本行并与生成器锚比对（UTS #51 只写次版本，归一到 patch）。"""
    with open(path, encoding='utf-8') as f:
        head = f.read(600)
    m = re.search(pattern, head, re.M)
    if not m:
        sys.exit('%s 头部没有版本行，不猜' % path)
    got = m.group(1)
    if got == '16.0':
        got = '16.0.0'
    if got != expected:
        sys.exit('%s 是 %s，本脚本锚 %s —— 换版本要连判据文件一起换'
                 % (path, got, expected))


def read_version(root):
    """读 `UnicodeData::VERSION`（唯一版本锚）。"""
    path = os.path.join(root, 'src', 'Text', 'Unicode', 'UnicodeData.php')
    with open(path, encoding='utf-8') as f:
        text = f.read(4000)
    m = re.search(r"VERSION\s*=\s*'([^']+)'", text)
    if not m:
        sys.exit('%s 里没有 VERSION' % path)
    return m.group(1)


def parse_rows(path, wanted=None):
    """`XXXX[..YYYY] ; value # ...` → 按 start 排序的 `(start, end, value)`（不合并）。"""
    rows = []
    with open(path, encoding='utf-8') as f:
        for raw in f:
            line = raw.split('#', 1)[0].strip()
            if not line or ';' not in line:
                continue
            span, value = line.split(';', 1)
            value = value.strip()
            if wanted is not None and value != wanted:
                continue
            span = span.strip()
            if '..' in span:
                a, b = span.split('..')
                rows.append((int(a, 16), int(b, 16), value))
            else:
                cp = int(span, 16)
                rows.append((cp, cp, value))
    rows.sort()
    return rows


def merge(rows):
    """排序后相邻且同值 ⇒ 合成一段（UCD 的块边界会切出首尾相接的同值段）。"""
    out = []
    for start, end, value in sorted(rows):
        if out and out[-1][2] == value and out[-1][1] + 1 == start:
            out[-1] = (out[-1][0], end, value)
        else:
            out.append((start, end, value))
    return out


def intersect(a, b):
    """两个有序不重叠区间列表求交 → `[(start, end)]`。"""
    out = []
    i = j = 0
    while i < len(a) and j < len(b):
        lo = max(a[i][0], b[j][0])
        hi = min(a[i][1], b[j][1])
        if lo <= hi:
            out.append((lo, hi))
        if a[i][1] < b[j][1]:
            i += 1
        else:
            j += 1
    return out


def _put(out, n):
    if n < 0:
        sys.exit('varint 不接受负数')
    while True:
        b = n & 0x7F
        n >>= 7
        if n:
            out.append(b | 0x80)
        else:
            out.append(b)
            return


def encode_ranges(rows):
    """`[(start, end, value)]` 升序不重叠 → varint 差分三元组字节串。"""
    out = bytearray()
    prev = -1
    for start, end, value in rows:
        if start <= prev:
            sys.exit('区间重叠/未排序 @ U+%04X（前段到 U+%04X）' % (start, prev))
        _put(out, start - prev - 1)
        _put(out, end - start)
        _put(out, value)
        prev = end
    return bytes(out)


def php_bytes(data):
    """bytes → PHP 双引号转义串（全字节 `\\xHH`，不会出现字面 `$`，无插值风险）。"""
    return '"' + ''.join('\\x%02x' % b for b in data) + '"'


def sha16(path):
    return hashlib.sha256(open(path, 'rb').read()).hexdigest()[:16]


def write(path, lines):
    os.makedirs(os.path.dirname(path), exist_ok=True)
    with open(path, 'w', encoding='utf-8', newline='\n') as f:
        f.write('\n'.join(lines) + '\n')
