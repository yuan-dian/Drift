#!/usr/bin/env python3
"""从 CLDR 生成「日期/时刻排版顺序」表 → src/Text/DateFormatData.php。

用法（CLDR 包先落到 _build/cldr/，目录可作第一个参数覆盖）：

    mkdir -p _build/cldr && curl -sS -o _build/cldr/dates-full.tgz \\
        https://registry.npmjs.org/cldr-dates-full/-/cldr-dates-full-49.0.0.tgz
    tar xzf _build/cldr/dates-full.tgz -C _build/cldr
    python tools/gen-date-format-table.py

★ 为什么提交生成物：与 `gen-grapheme-table.py` 同一条理由 —— 运行时只读固定数据，
  换机器后边界逐字节相同，构建链不用联网。

★ 本表只回答两件事（其余刻意不做）：字段顺序与分隔符。
  月名（`MMM`）/ 12 小时制与 AM-PM / 语缀（`น.` `སྐར་མ་`）/ 非拉丁数字，
  都要额外的翻译数据与逐 locale 校验，属于**另一个决定**，别在这里悄悄加半套。

★ 输出恒补零（`2026/01/05`、`09:05`）：宽度稳定，界面上日期不随天跳动；
  CLDR 的 `d` 与 `dd` 之差因此被抹平，`yy` 也一律出四位年（`yy` 在短格式里
  是显示习惯，不是本表能承载的信息）。

★ 分隔符只取**小时与分钟之间**那一段（日期取字段之间那一段）：CLDR 短格式的
  前后缀（`a ` 前缀、` น.` 后缀）都是语缀，丢。带引号的字面量（`'h'`）是写作
  习惯的一部分（`9 h 05`），保留；**不带引号的字母**说明那段是真词（藏文
  `སྐར་མ་`），退回 `:` —— 否则会输出 `09 སྐར་མ་ 05` 这种半个翻译。
"""
import hashlib
import json
import os
import sys

# 版本锚点：与 _build/cldr 里的 cldr-dates-full 必须同版，换版本是**一次提交**
CLDR_VERSION = '49.0.0'

# 唯一的显式跳过：`haw` 的短日期用罗马数字月（`_numbers: M=romanlow`），
# 本表不承载数字系统 ⇒ 让它退回根格式。新出现的跳过必须写清理由。
SKIP = {'haw': '_numbers 罗马数字月'}

# 双向控制符：在输出里是隐形噪声，生成与注释都去掉（不承载排版语义）
BIDI = {0x200E, 0x200F, 0x061C, 0x202A, 0x202B, 0x202C, 0x202D, 0x202E, 0x2066, 0x2067, 0x2068, 0x2069}

DATE_FIELDS = 'yMd'
TIME_FIELDS = 'HhKkms'  # 大写 M 是月，minute 是小写 m，别混

here = os.path.dirname(os.path.abspath(__file__))
root = os.path.dirname(here)
src = sys.argv[1] if len(sys.argv) > 1 else os.path.join(root, '_build', 'cldr', 'dates', 'package')


def value(node):
    """CLDR 的字段可能是字符串，也可能是 `{_value, _numbers}` 这类变体。"""
    return node['_value'] if isinstance(node, dict) else node


def tokens(pattern):
    """切成 [(kind, text)]，kind 取 `field` / `lit`（原样字面量）/ `qlit`（引号字面量）。

    引号段是**写法**（`'h'` 要原样输出 `h`），未引号段的字母是**词**（`སྐར་མ་`），
    两者判据不同，所以不合并成一类。
    """
    out = []
    i = 0
    n = len(pattern)
    while i < n:
        ch = pattern[i]
        if ch == "'":
            i += 1
            buf = []
            while i < n:
                if pattern[i] == "'":
                    if i + 1 < n and pattern[i + 1] == "'":
                        buf.append("'")
                        i += 2
                        continue
                    i += 1
                    break
                buf.append(pattern[i])
                i += 1
            out.append(('qlit', ''.join(buf)))
            continue
        if ch in DATE_FIELDS or ch in TIME_FIELDS:
            out.append(('field', ch))
        else:
            out.append(('lit', ch))
        i += 1

    merged = []
    for kind, text in out:
        if kind != 'field' and merged and merged[-1][0] == kind:
            merged[-1] = (kind, merged[-1][1] + text)
        else:
            merged.append((kind, text))
    return merged


def strip_bidi(text):
    return ''.join(ch for ch in text if ord(ch) not in BIDI)


def between(items, first, second):
    """first 之后、second 之前的字面量块；中间夹别的字段 ⇒ `None`（表不该猜）。"""
    a = next((i for i, (k, t) in enumerate(items) if k == 'field' and t == first), None)
    if a is None:
        return None
    b = next((i for i, (k, t) in enumerate(items) if k == 'field' and t == second and i > a), None)
    if b is None:
        return None
    block = []
    for k, t in items[a + 1:b]:
        if k == 'field':
            # 同字段重复（`HH` / `dd`）是补零个数，不是另一个字段
            if t != first:
                return None
        else:
            block.append((k, t))
    return block


def date_order(items):
    order = []
    for kind, text in items:
        if kind == 'field' and (not order or order[-1] != text):
            order.append(text)
    return ''.join(order)


def main():
    pkg = os.path.join(src, 'package.json')
    meta = json.load(open(pkg, encoding='utf-8'))
    if meta.get('version') != CLDR_VERSION:
        raise SystemExit('CLDR 版本不符：包内是 %s，脚本锚在 %s' % (meta.get('version'), CLDR_VERSION))

    base = os.path.join(src, 'main')
    locales = sorted(d for d in os.listdir(base) if os.path.isfile(os.path.join(base, d, 'ca-gregorian.json')))
    if not locales:
        raise SystemExit('没找到任何 ca-gregorian.json：%s' % base)

    digest = hashlib.sha256()
    date_rows = {}
    time_rows = {}
    normalized = []
    for loc in locales:
        raw = open(os.path.join(base, loc, 'ca-gregorian.json'), 'rb').read()
        digest.update(raw)
        cal = json.loads(raw.decode('utf-8'))['main'][loc]['dates']['calendars']['gregorian']

        short = cal['dateFormats']['short']
        if isinstance(short, dict) and '_numbers' in short:
            if loc not in SKIP:
                raise SystemExit('%s 的短日期带 _numbers，但没有登记跳过理由' % loc)
            continue
        dpat = strip_bidi(value(short))
        items = tokens(dpat)
        order = date_order(items)
        if sorted(order) != ['M', 'd', 'y']:
            raise SystemExit('%s 的短日期字段不是 y/M/d 各一次：%r' % (loc, dpat))
        sep = between(items, order[0], order[1])
        if sep is None or sep == []:
            raise SystemExit('%s 的短日期取不出分隔符：%r' % (loc, dpat))
        if any(k == 'lit' and any(ch.isalpha() for ch in t) for k, t in sep):
            raise SystemExit('%s 的日期分隔符里有未引号的字母（语缀？）：%r' % (loc, dpat))
        dsep = ''.join(t for _, t in sep)
        if dsep == '':
            raise SystemExit('%s 的日期分隔符为空：%r' % (loc, dpat))
        # 两处分隔符不同（`kkj` 的 `dd/MM y` 是唯一一例）：本表只有一个分隔符，按第一处走。
        # 不静默：跑生成器时下面会把这类 locale 打出来。
        if between(items, order[1], order[2]) != sep:
            normalized.append('%s(%s)' % (loc, dpat))
        date_rows[loc.lower()] = (order.replace('M', 'm'), dsep, loc + ' · ' + dpat)

        tpat = strip_bidi(value(cal['timeFormats']['short']))
        titems = tokens(tpat)
        hour = next((t for k, t in titems if k == 'field' and t in TIME_FIELDS), None)
        if hour is None or not any(k == 'field' and t == 'm' for k, t in titems):
            raise SystemExit('%s 的短时刻取不出时/分：%r' % (loc, tpat))
        block = between(titems, hour, 'm')
        if block is None:
            raise SystemExit('%s 的短时刻取不出分隔符：%r' % (loc, tpat))
        # 未引号的字母 ⇒ 那段是真词（`སྐར་མ་` 这类语缀），退回 `:`
        tsep = ':' if any(k == 'lit' and any(ch.isalpha() for ch in t) for k, t in block) \
            else ''.join(t for _, t in block)
        if tsep == '':
            raise SystemExit('%s 的短时刻分隔符为空：%r' % (loc, tpat))
        time_rows[loc.lower()] = (tsep, loc + ' · ' + tpat)

    for loc in SKIP:
        if loc in date_rows:
            raise SystemExit('%s 登记了跳过却仍在表里' % loc)
    if len(date_rows) != len(locales) - len(SKIP) or len(time_rows) != len(locales) - len(SKIP):
        raise SystemExit('小写键撞了：%d 个目录只得到 %d 条日期 / %d 条时刻'
                         % (len(locales), len(date_rows), len(time_rows)))

    def php_str(text):
        return "'" + text.replace('\\', '\\\\').replace("'", "\\'") + "'"

    lines = []
    lines.append('<?php')
    lines.append('declare(strict_types=1);')
    lines.append('')
    lines.append('namespace Drift\\Text;')
    lines.append('')
    lines.append('/**')
    lines.append(' * CLDR 的「日期/时刻怎么排」表 —— **生成物，不要手改**。')
    lines.append(' *')
    lines.append(' * 生成：`python tools/gen-date-format-table.py`（读 cldr-dates-full %s 的' % CLDR_VERSION)
    lines.append(' *   `main/<locale>/ca-gregorian.json` 的 `dateFormats.short` / `timeFormats.short`）。')
    lines.append(' * 判据：`tests/Unit/Widget/DateFormatTest.php` —— 用**写死的官方 pattern** 抽查若干 locale，')
    lines.append(' *   不拿本表自己核自己。')
    lines.append(' *')
    lines.append(' * 表里只有两样东西：字段顺序与分隔符。月名 / 12 小时制 / 语缀 / 非拉丁数字')
    lines.append(' * 都不在这里（见生成器头注）—— 缺的读出来是"纯数字形态"，不是错译。')
    lines.append(' *')
    lines.append(' * 编码：')
    lines.append(' *   `DATE[tag]` = 三个字符的顺序（`y`/`m`/`d`，小写月）+ 分隔符，如 `mdy/`；')
    lines.append(' *   `TIME[tag]` = 时与分之间的分隔符，如 `:` / `.` / ` h `。')
    lines.append(' * 查表沿 {@see Locale::parents()} 走，缺项退根格式')
    lines.append(' * （`yMd-` / `:`）—— 所以没收录的标签不会静默变成别的语言。')
    lines.append(' *')
    lines.append(' * ★ 只收「与父级不同」的项是**不做**的：CLDR 自己会跨层继承（`en-150` → `en-001`），')
    lines.append(' *   而运行时回退只砍子标签，两者对不上时少一条就是错一条语言。')
    lines.append(' *')
    lines.append(' * @internal')
    lines.append(' */')
    lines.append('final class DateFormatData')
    lines.append('{')
    lines.append("    /** CLDR 版本；换版本时本文件与判据必须同一次换 */")
    lines.append("    public const string VERSION = '%s';" % CLDR_VERSION)
    lines.append('')
    lines.append('    /** 输入指纹（全部 ca-gregorian.json 的顺序 sha256）：表从哪来 */')
    lines.append("    public const string SOURCE_SHA256 = '%s';" % digest.hexdigest())
    lines.append('')
    lines.append('    /** 根格式（CLDR root）：没有收录的标签一律落到这里 */')
    lines.append("    public const string ROOT_DATE = 'ymd-';")
    lines.append("    public const string ROOT_TIME = ':';")
    lines.append('')
    lines.append('    /** 标签 ⇒ 顺序 + 分隔符（行尾注释是 CLDR 原文，供对照） */')
    lines.append('    public const array DATE = [')
    for loc in sorted(date_rows):
        order, sep, pat = date_rows[loc]
        lines.append('        %s => %s, // %s' % (php_str(loc), php_str(order + sep), pat))
    lines.append('    ];')
    lines.append('')
    lines.append('    /** 标签 ⇒ 时/分分隔符（行尾注释是 CLDR 原文） */')
    lines.append('    public const array TIME = [')
    for loc in sorted(time_rows):
        sep, pat = time_rows[loc]
        lines.append('        %s => %s, // %s' % (php_str(loc), php_str(sep), pat))
    lines.append('    ];')
    lines.append('}')
    lines.append('')

    out = os.path.join(root, 'src', 'Text', 'DateFormatData.php')
    with open(out, 'w', encoding='utf-8', newline='\n') as fh:
        fh.write('\n'.join(lines))

    if normalized:
        print('[cldr] 分隔符归一（两处不同，按第一处）：' + '、'.join(normalized))
    print('[cldr] %s · %d 个标签（跳过 %d：%s）' % (
        CLDR_VERSION, len(date_rows), len(SKIP), '、'.join(SKIP) or '无'))
    print('[cldr] 写入 %s（%d 字节）' % (os.path.relpath(out, root).replace('\\', '/'), os.path.getsize(out)))
    print('[cldr] SOURCE_SHA256 = %s' % digest.hexdigest())


if __name__ == '__main__':
    main()
