<?php
declare(strict_types=1);

namespace Drift\Dev\Lint;

/**
 * 平台能力矩阵哨兵：`docs/guides/platform-ports.md` 的「能力 × 三平台」表必须三态齐全。
 *
 * 三态只认「支持」「退化」「不支持」开头，后面可跟一个全角括号注记（如「真机未验」）；
 * 验收状态不是第四种支持度，不另立状态字。
 */
final class PlatformMatrix
{
    /** @var list<string> 三态允许字 */
    public const array STATES = ['支持', '退化', '不支持'];

    /** 行数下限：删空表格时逐行校验会全部通过 */
    public const int MIN_ROWS = 15;

    /** @return array{rows: int, errors: list<string>} */
    public static function check(string $md): array
    {
        if (\preg_match('/<!--\s*platform-matrix:start\s*-->(.*?)<!--\s*platform-matrix:end\s*-->/s', $md, $m, \PREG_OFFSET_CAPTURE) !== 1) {
            return ['rows' => 0, 'errors' => ['缺少 platform-matrix:start / end 标记']];
        }
        $content = $m[1][0];
        $startLine = \substr_count(\substr($md, 0, $m[1][1]), "\n") + 1;
        $rows = [];
        foreach (\explode("\n", $content) as $i => $line) {
            $trim = \trim($line);
            if (\str_starts_with($trim, '|')) {
                $rows[] = ['line' => $startLine + $i, 'text' => $trim];
            }
        }
        if (\count($rows) < 2) {
            return ['rows' => 0, 'errors' => ['矩阵区块里没有表格']];
        }
        $head = self::cells($rows[0]['text']);
        $win = self::columnOf($head, 'Win32');
        $x11 = self::columnOf($head, 'X11');
        $mac = self::columnOf($head, 'macOS');
        $errors = [];
        if ($win === null) {
            $errors[] = '表头缺少 Win32 列';
        }
        if ($x11 === null) {
            $errors[] = '表头缺少 X11（Linux）列';
        }
        if ($mac === null) {
            $errors[] = '表头缺少 macOS 列';
        }
        if ($errors !== []) {
            return ['rows' => 0, 'errors' => $errors];
        }
        if (\preg_match('/^\|[\s:|-]+\|$/', $rows[1]['text']) !== 1) {
            return ['rows' => 0, 'errors' => ['表头第二行不是分隔行']];
        }

        $seen = [];
        $count = 0;
        $cols = ['Win32' => $win, 'X11' => $x11, 'macOS' => $mac];
        foreach (\array_slice($rows, 2) as $row) {
            $cells = self::cells($row['text']);
            $line = $row['line'];
            $name = $cells[0] ?? '';
            if ($name === '') {
                $errors[] = "第 {$line} 行缺少能力名";
                continue;
            }
            if (isset($seen[$name])) {
                $errors[] = "第 {$line} 行能力名重复：{$name}";
            }
            $seen[$name] = true;
            $count++;
            foreach ($cols as $label => $col) {
                $cell = $cells[$col] ?? '';
                if ($cell === '') {
                    $errors[] = "第 {$line} 行 {$name}：{$label} 列为空";
                    continue;
                }
                if (\preg_match('/^(?:支持|退化|不支持)(?:（.*）)?$/u', $cell) !== 1) {
                    $errors[] = "第 {$line} 行 {$name}：{$label} 列状态须为 支持 / 退化 / 不支持（可带括号注记），实际：{$cell}";
                }
            }
        }
        if ($count < self::MIN_ROWS) {
            $errors[] = \sprintf('矩阵只有 %d 行（下限 %d）—— 表被删空时逐行校验会全部通过', $count, self::MIN_ROWS);
        }

        return ['rows' => $count, 'errors' => $errors];
    }

    /** @throws \RuntimeException */
    public static function selftest(): void
    {
        $body = '';
        for ($i = 1; $i <= self::MIN_ROWS; $i++) {
            $body .= "| 能力{$i} | 支持 | 退化（有说明） | 不支持 |\n";
        }
        $good = "<!-- platform-matrix:start -->\n| 能力 | Win32 x64 | Linux x64（X11） | macOS arm64（AppKit） |\n|---|---|---|---|\n{$body}<!-- platform-matrix:end -->";
        $ok = self::check($good);
        if ($ok['errors'] !== [] || $ok['rows'] !== self::MIN_ROWS) {
            throw new \RuntimeException('PlatformMatrix selftest: 合法矩阵被误判 ' . \implode(' | ', $ok['errors']));
        }

        $cases = [
            '缺标记' => [\str_replace('platform-matrix:start', 'matrix-start', $good), '标记'],
            '非法状态' => [\str_replace('| 能力1 | 支持 |', '| 能力1 | 部分支持 |', $good), '状态须为'],
            '重复能力' => [\str_replace('| 能力2 |', '| 能力1 |', $good), '重复'],
            '行数不足' => ["<!-- platform-matrix:start -->\n| 能力 | Win32 | X11 | macOS |\n|---|---|---|---|\n| 窗口 | 支持 | 支持 | 支持 |\n<!-- platform-matrix:end -->", '下限'],
            '空单元格' => [\str_replace('| 能力1 | 支持 |', '| 能力1 |  |', $good), '列为空'],
        ];
        foreach ($cases as $label => [$md, $needle]) {
            $got = self::check($md);
            if ($got['errors'] === [] || !\str_contains(\implode(' | ', $got['errors']), $needle)) {
                throw new \RuntimeException('PlatformMatrix selftest: ' . $label . ' 未红，实际 ' . \implode(' | ', $got['errors']));
            }
        }
    }

    /** @return list<string> */
    private static function cells(string $row): array
    {
        $parts = \explode('|', $row);
        \array_shift($parts);
        if ($parts !== [] && \end($parts) === '') {
            \array_pop($parts);
        }

        return \array_map(static fn (string $c): string => \trim($c), $parts);
    }

    /** @param list<string> $head */
    private static function columnOf(array $head, string $needle): ?int
    {
        foreach ($head as $i => $cell) {
            if (\str_contains($cell, $needle)) {
                return $i;
            }
        }
        if ($needle === 'X11') {
            return self::columnOf($head, 'Linux');
        }

        return null;
    }
}
