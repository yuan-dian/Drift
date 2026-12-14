#!/usr/bin/env python3
"""从 CLDR 生成「数字怎么分组」表 → src/Text/NumberFormatData.php。

用法（CLDR 包先落到 _build/cldr/numbers/，目录可作第一个参数覆盖）：

    mkdir -p _build/cldr/numbers && curl -sS -o /tmp/n.tgz \\
        https://registry.npmjs.org/cldr-numbers-full/-/cldr-numbers-full-49.0.0.tgz
    tar xzf /tmp/n.tgz -C _build/cldr/numbers
    python tools/gen-number-format-table.py

★ 与日期表同一条纪律：生成物入库、输入 sha256 记在文件头、构建链不联网。

★ 只取 latin 数字系统的 `decimalFormats` 的 `standard`：货币 / 百分比 / 科学计数法 /
  紧凑形态（`long` / `short`）都不在这里 —— 它们的消费者还不存在。
  非拉丁数字（`arab` / `deva`）同样不做：那要一张数字映射表，而界面上的数字不是
  "翻译文本"，混进去会让可复制性变差（见 A227 的边界）。

★ 负号固定 ASCII `-`：CLDR 里有 `−`（U+2212）和带 RTL 标记的变体，差异只在字形，
  不影响语义；收进来反而要在每个数字串上多一次替换。
"""
import hashlib
import json
import os
import re
import sys

CLDR_VERSION = '49.0.0'

here = os.path.dirname(os.path.abspath(__file__))
root = os.path.dirname(here)
src = sys.argv[1] if len(sys.argv) > 1 else os.path.join(root, '_build', 'cldr', 'numbers', 'package')


def value(node):
    return node['_value'] if isinstance(node, dict) else node


def main():
    pkg = os.path.join(src, 'package.json')
    meta = json.load(open(pkg, encoding='utf-8'))
    if meta.get('version') != CLDR_VERSION:
        raise SystemExit('CLDR 版本不符：包内是 %s，脚本锚在 %s' % (meta.get('version'), CLDR_VERSION))
    if meta.get('name') != 'cldr-numbers-full':
        raise SystemExit('这个目录里不是 cldr-numbers-full：%s' % meta.get('name'))

    base = os.path.join(src, 'main')
    locales = sorted(d for d in os.listdir(base) if os.path.isfile(os.path.join(base, d, 'numbers.json')))
    if not locales:
        raise SystemExit('没找到任何 numbers.json：%s' % base)

    digest = hashlib.sha256()
    rows = {}
    for loc in locales:
        raw = open(os.path.join(base, loc, 'numbers.json'), 'rb').read()
        digest.update(raw)
        numbers = json.loads(raw.decode('utf-8'))['main'][loc]['numbers']

        pattern = value(numbers['decimalFormats-numberSystem-latn']['standard'])
        symbols = numbers['symbols-numberSystem-latn']
        decimal = value(symbols['decimal'])
        group = value(symbols['group'])

        # `#,##0.###` ⇒ 主组 3 / 次组 3；`#,##,##0.###` ⇒ 3 / 2；`#,#0.###` ⇒ 1 / 1
        integer_part = pattern.split('.')[0]
        groups = [len(part) for part in integer_part.split(',')]
        if len(groups) == 1:
            primary = secondary = 0
        elif len(groups) == 2:
            primary = secondary = groups[-1]
        elif len(groups) == 3:
            primary, secondary = groups[-1], groups[-2]
        else:
            raise SystemExit('%s 的分组段数不是 1..3：%r' % (loc, pattern))
        if ',' in integer_part and (primary == 0 or secondary == 0):
            raise SystemExit('%s 的分组有分隔却没长度：%r' % (loc, pattern))

        fraction = pattern.split('.')[1] if '.' in pattern else ''
        max_frac = fraction.count('#') + fraction.count('0')
        min_frac = fraction.count('0')
        rows[loc.lower()] = (decimal, group, primary, secondary, max_frac, min_frac, pattern, loc)

    if len(rows) != len(locales):
        raise SystemExit('小写键撞了：%d 个目录只得到 %d 条' % (len(locales), len(rows)))

    # 本表只承载"分组"；小数位在这里是常量，出现不同就得进表结构（响亮失败而不是悄悄取整）
    frac = {(r[4], r[5]) for r in rows.values()}
    if len(frac) != 1:
        raise SystemExit('各 locale 的小数位不一致：%r —— 要扩表结构，别取默认' % sorted(frac))
    frac = frac.pop()
    if frac != (3, 0):
        raise SystemExit('小数位与 NumberFormat 的实现（最多 3 位、最少 0 位）不符：%r' % (frac,))

    def php_str(text):
        return "'" + text.replace('\\', '\\\\').replace("'", "\\'") + "'"

    lines = []
    lines.append('<?php')
    lines.append('declare(strict_types=1);')
    lines.append('')
    lines.append('namespace Drift\\Text;')
    lines.append('')
    lines.append('/**')
    lines.append(' * CLDR 的「数字怎么分组」表 —— **生成物，不要手改**。')
    lines.append(' *')
    lines.append(' * 生成：`python tools/gen-number-format-table.py`（读 cldr-numbers-full %s 的' % CLDR_VERSION)
    lines.append(' *   `main/<locale>/numbers.json` 的 `decimalFormats-numberSystem-latn.standard` 与符号）。')
    lines.append(' * 判据：`tests/Unit/Text/NumberFormatTest.php` —— 用**写死的官方 pattern / 符号**抽查，')
    lines.append(' *   不拿本表自己核自己。')
    lines.append(' *')
    lines.append(' * 编码：`BY_LOCALE[tag]` = `小数符 | 分组符 | 主组位数次组位数`，如 `.|,|33`。')
    lines.append(' *   ★ 必须用分隔符而不是按字节切片：分组符可能是窄空格（`fr` 的 U+202F）、')
    lines.append(' *   不换行空格（`tok`）、`\u2e41`、`\u060c` —— 按 `substr` 一字取会切碎多字节字符。')
    lines.append(' *   `hi` 是 `.|,|32`（`#,##,##0`：先三位、其后两位），`tok` 是 `,|\\u00a0|22`。')
    lines.append(' *')
    lines.append(' * ★ 小数位不进表：全部 locale 的 `standard` 都是 `#,##0.###`（最多 3 位、最少 0 位），')
    lines.append(' *   生成时断言过。真要按语言收窄（如某些语言惯用两位）得先有消费者，那时扩表。')
    lines.append(' *')
    lines.append(' * @internal')
    lines.append(' */')
    lines.append('final class NumberFormatData')
    lines.append('{')
    lines.append("    /** CLDR 版本；换版本时本文件与判据必须同一次换 */")
    lines.append("    public const string VERSION = '%s';" % CLDR_VERSION)
    lines.append('')
    lines.append('    /** 输入指纹（全部 numbers.json 的顺序 sha256）：表从哪来 */')
    lines.append("    public const string SOURCE_SHA256 = '%s';" % digest.hexdigest())
    lines.append('')
    lines.append('    /** 根格式（CLDR root）：小数符 `.`、分组符 `,`、每三位一组 */')
    lines.append("    public const string ROOT = '.|,|33';")
    lines.append('')
    lines.append('    /** 标签 ⇒ 小数符 + 分组符 + 分组位数（行尾是 CLDR 原文与符号码位） */')
    lines.append('    public const array BY_LOCALE = [')
    for loc in sorted(rows):
        decimal, group, primary, secondary, _, _, pattern, raw_tag = rows[loc]
        lines.append('        %s => %s, // %s · %s · decimal=U+%04X group=U+%04X' % (
            php_str(loc), php_str('%s|%s|%d%d' % (decimal, group, primary, secondary)),
            raw_tag, pattern, ord(decimal), ord(group)))
    lines.append('    ];')
    lines.append('}')
    lines.append('')

    out = os.path.join(root, 'src', 'Text', 'NumberFormatData.php')
    with open(out, 'w', encoding='utf-8', newline='\n') as fh:
        fh.write('\n'.join(lines))

    print('[cldr] %s · %d 个标签' % (CLDR_VERSION, len(rows)))
    print('[cldr] 写入 %s（%d 字节）' % (os.path.relpath(out, root).replace('\\', '/'), os.path.getsize(out)))
    print('[cldr] SOURCE_SHA256 = %s' % digest.hexdigest())


if __name__ == '__main__':
    main()
