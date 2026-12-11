<?php
declare(strict_types=1);

namespace Drift\Dev\Bench;

use Drift\App\AppScope;
use Drift\Geometry\Scale;
use Drift\Text\TextStyle;

/**
 * 文本排版吞吐尺：一段 N 字符的文本排一次多少钱。
 *
 * ★ 为什么单独有一把：帧税量具（`FrameTaxMeasure`）量的是**稳态帧**，而排版结果
 *   有缓存 —— 稳态帧根本不重排。真正付钱的是"首次布局 / 每次按键 / 每次换数据"，
 *   这一把量的就是它（每次用不同文本，强制 cache miss）。
 *
 * ★ 只比**同一台机器上的相对量**：绝对值随 CPU 漂，所以 `--check` 用的是一个
 *   留了 5 倍余量的上限（见 `CEILING_US_PER_CHAR`），用途是"别退回数量级"，
 *   不是"跑分"。真正的判据是 `perCharUs` 的读数本身，写进 CHANGELOG 时带上日期。
 *
 * @internal 量具专用，不进公共 API
 */
final class TextThroughput
{
    /** 三档长度：短的看固定开销，长的看每字符边际成本 */
    public const array LENGTHS = [100, 1000, 3000];

    /**
     * 每字符上限（µs）。实测约 1.5µs（2026-12-11，Windows x64 解释器口径），
     * 留 5 倍余量给慢机器 —— 它守的是"退回按字节查 cmap 的 9µs 时代"这类数量级退化。
     */
    public const float CEILING_US_PER_CHAR = 8.0;

    /**
     * @return list<array{length: int, ms: float, perCharUs: float}>
     */
    public static function measure(int $reps = 5): array
    {
        $scope = new AppScope();
        $metrics = $scope->metrics();
        $style = TextStyle::of(14.0);
        $scale = Scale::of(1.0);
        $seed = str_repeat('The quick brown fox jumps. 中文排版。', 120);

        $rows = [];
        foreach (self::LENGTHS as $length) {
            $best = \PHP_FLOAT_MAX;
            for ($rep = 0; $rep < $reps; $rep++) {
                // 尾巴带上 rep：每发都是新文本 ⇒ 必然 cache miss，量的是真排版
                $text = substr($seed, 0, $length) . '#' . $rep;
                $start = \hrtime(true);
                $metrics->layout($text, $style, 800.0, $scale);
                $ms = (\hrtime(true) - $start) / 1e6;
                if ($ms < $best) {
                    $best = $ms;
                }
            }

            $rows[] = [
                'length' => $length,
                'ms' => round($best, 3),
                'perCharUs' => round($best * 1000.0 / $length, 3),
            ];
        }

        return $rows;
    }

    /**
     * @param list<array{length: int, ms: float, perCharUs: float}> $rows
     *
     * @return list<string> 失败描述（空 = 过）
     */
    public static function check(array $rows): array
    {
        $failures = [];

        foreach ($rows as $row) {
            if ($row['perCharUs'] > self::CEILING_US_PER_CHAR) {
                $failures[] = sprintf(
                    '排版吞吐：%d 字符档每字符 %.2fus，超过上限 %.1fus',
                    $row['length'],
                    $row['perCharUs'],
                    self::CEILING_US_PER_CHAR,
                );
            }
        }

        // 线性：3000 / 1000 的字数比是 3，成本比不该超过 4（超了就是 O(n²) 回来了）
        $byLength = [];
        foreach ($rows as $row) {
            $byLength[$row['length']] = $row['ms'];
        }
        if (isset($byLength[1000], $byLength[3000]) && $byLength[1000] > 0.0) {
            $ratio = $byLength[3000] / $byLength[1000];
            if ($ratio > 4.0) {
                $failures[] = sprintf('排版吞吐：3000/1000 成本比 %.2f（线性应约 3），疑似超线性', $ratio);
            }
        }

        return $failures;
    }
}
