<?php
declare(strict_types=1);

namespace Drift\Dev\Bench;

/**
 * 两侧阶梯表的**逐级相除** —— 归因的唯一入口。
 *
 * ★ 为什么不放进 `AotMicro`：那个类被编进 AOT 产物（`probes/aot_micro` 的
 *   sources），而解析与相除只在解释器侧跑；tpc 没有死码消除，放进去就是白扛。
 *   两侧共编的只有"怎么量"，"怎么比"住这里。
 *
 * ★ 级集合与 `n` 的**唯一权威是 `AotMicro::levels()`**，不是"两侧互相比" ——
 *   两侧编的是同一个 `levels()`，一起漏掉同一级时互相比是看不出来的。
 *
 * ★ 判据只判**两侧可比**，不判谁更快：不可比 ⇒ 这次没量成（退出码 2），
 *   不是"产品坏了"。谁快谁慢是**报告**出来的；判据去判结论，等于把结论
 *   提前写进工具里。
 */
final class AotMicroCompare
{
    /**
     * 解析一侧的输出（`AotMicro::report()` 打的那张表）。
     *
     * ★ 列宽会变（`%-16s` 长标签不截断），所以只认"标签 + 7 个数字"的**形状**，
     *   不认列位置；形状对不上就一条都解不出 ⇒ 调用方按"没量成"收场。
     *
     * @return array{base: ?int, rows: array<string, array{n: int, nsPerOp: float}>}
     */
    public static function parse(string $text): array
    {
        $base = null;
        if (\preg_match('/\bbase=(\d+)/', $text, $m) === 1) {
            $base = (int) $m[1];
        }

        $rows = [];
        foreach (\preg_split('~\R~', $text) ?: [] as $line) {
            if (\preg_match('/^(L\d{2} .+?)\s+(\d+)\s+([\d.]+)\s+([\d.]+)\s+([\d.]+)\s+([\d.]+)\s+(\d+)\s*$/', $line, $m) !== 1) {
                continue;
            }
            $rows[$m[1]] = ['n' => (int) $m[2], 'nsPerOp' => (float) $m[4]];
        }

        return ['base' => $base, 'rows' => $rows];
    }

    /**
     * 同侧多次运行 ⇒ 每级取 **min**（抖动只会加时间，min 抗噪）。
     *
     * @param list<array{base: ?int, rows: array<string, array{n: int, nsPerOp: float}>}> $sides
     * @return array{rows: array<string, array{n: int, nsPerOp: float}>, problems: list<string>}
     */
    public static function merge(array $sides): array
    {
        $rows = [];
        $problems = [];

        foreach ($sides as $side) {
            foreach ($side['rows'] as $label => $row) {
                if (!isset($rows[$label])) {
                    $rows[$label] = $row;
                    continue;
                }
                if ($rows[$label]['n'] !== $row['n']) {
                    $problems[] = $label . ' 同侧多次运行的 n 不一致（'
                        . $rows[$label]['n'] . ' vs ' . $row['n'] . '）—— 有一份是别的 base 跑的';
                    continue;
                }
                $rows[$label]['nsPerOp'] = \min($rows[$label]['nsPerOp'], $row['nsPerOp']);
            }
        }

        return ['rows' => $rows, 'problems' => $problems];
    }

    /**
     * 逐级相除 + 前提判据。
     *
     * @param array<string, array{n: int, nsPerOp: float}> $interp
     * @param array<string, array{n: int, nsPerOp: float}> $aot
     * @param array<string, int>                           $expected 级名 ⇒ n（来自 `AotMicro::levels()`）
     *
     * @return array{ok: bool, problems: list<string>, rows: list<array{
     *     label: string, interpNs: float, aotNs: float, ratio: float, verdict: string
     * }>}
     */
    public static function compare(array $interp, array $aot, array $expected): array
    {
        $problems = [];

        foreach ($expected as $label => $n) {
            foreach (['解释器侧' => $interp, 'AOT 侧' => $aot] as $side => $rows) {
                if (!isset($rows[$label])) {
                    $problems[] = $label . '（' . $side . '缺这一级）';
                    continue;
                }
                if ($rows[$label]['n'] !== $n) {
                    $problems[] = $label . '（' . $side . '的 n=' . $rows[$label]['n']
                        . '，levels() 给的是 ' . $n . '）—— 一侧用了别的 base';
                }
            }
        }
        foreach (['解释器侧' => $interp, 'AOT 侧' => $aot] as $side => $rows) {
            foreach ($rows as $label => $_) {
                if (!isset($expected[$label])) {
                    $problems[] = $label . '（' . $side . '多出一级，levels() 里没有）';
                }
            }
        }

        $out = [];
        foreach ($expected as $label => $_) {
            if (!isset($interp[$label], $aot[$label])) {
                continue;
            }
            $i = $interp[$label]['nsPerOp'];
            $a = $aot[$label]['nsPerOp'];
            // 解释器侧 0 只在"太短没测到"时出现，别拿它做分母
            $ratio = $i > 0 ? $a / $i : 0.0;
            $out[] = [
                'label'    => $label,
                'interpNs' => $i,
                'aotNs'    => $a,
                'ratio'    => $ratio,
                'verdict'  => match (true) {
                    $ratio <= 0.0 => '两侧有一侧没测到',
                    $ratio < 0.9   => 'AOT 快 ' . \round(1 / \max($ratio, 0.001), 1) . '×',
                    $ratio > 1.1   => '**AOT 慢 ' . \round($ratio, 2) . '×**',
                    default        => '持平',
                },
            ];
        }

        return ['ok' => $problems === [], 'problems' => $problems, 'rows' => $out];
    }
}
