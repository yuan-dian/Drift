<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Rendering;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Rendering\Path;

/**
 * `Path::fromSvg()`：SVG path `d` 子集 → 扁平命令表。
 *
 * 判据直接读 `commands()` 七槽（与 `PathScaleTest` 同一口径）：解析错一个槽在
 * 真机上是"形状歪了/少一段"，靠像素反推分不清是解析还是渲染。
 */
final class PathSvgTest extends SmokeTestCase
{
    public function testAbsoluteCommandsProduceExpectedTable(): void
    {
        $cmds = Path::fromSvg(
            'M 1 2 L 3 4 H 5 V 6 Q 7 8 9 10 T 11 12 C 13 14 15 16 17 18 S 19 20 21 22 Z'
        )->commands();

        check(
            'SVG path · M/L/H/V/Q/T/C/S/Z 逐槽落表（T/S 反射上一控制点）',
            \count($cmds) === 9
                && $cmds[0] === [Path::CMD_MOVE, 1.0, 2.0, 0.0, 0.0, 0.0, 0.0]
                && $cmds[1] === [Path::CMD_LINE, 3.0, 4.0, 0.0, 0.0, 0.0, 0.0]
                && $cmds[2] === [Path::CMD_LINE, 5.0, 4.0, 0.0, 0.0, 0.0, 0.0]
                && $cmds[3] === [Path::CMD_LINE, 5.0, 6.0, 0.0, 0.0, 0.0, 0.0]
                && $cmds[4] === [Path::CMD_QUAD, 7.0, 8.0, 9.0, 10.0, 0.0, 0.0]
                && $cmds[5] === [Path::CMD_QUAD, 11.0, 12.0, 11.0, 12.0, 0.0, 0.0]
                && $cmds[6] === [Path::CMD_CUBIC, 13.0, 14.0, 15.0, 16.0, 17.0, 18.0]
                && $cmds[7] === [Path::CMD_CUBIC, 19.0, 20.0, 19.0, 20.0, 21.0, 22.0]
                && $cmds[8][0] === Path::CMD_CLOSE,
            '实际 ' . \json_encode($cmds),
        );

        $this->flushChecks();
    }

    public function testReflectionFallsBackToCurrentPointAfterOtherCommands(): void
    {
        $cmds = Path::fromSvg('M 0 0 C 1 1 2 2 3 3 L 4 4 S 5 5 6 6 Q 7 7 8 8 L 9 9 T 10 10')->commands();

        check(
            'SVG path · S/T 的反射只在同族命令后生效（否则控制点取当前点）',
            $cmds[3] === [Path::CMD_CUBIC, 4.0, 4.0, 5.0, 5.0, 6.0, 6.0]
                && $cmds[6] === [Path::CMD_QUAD, 9.0, 9.0, 10.0, 10.0, 0.0, 0.0],
            '实际 ' . \json_encode($cmds),
        );

        $this->flushChecks();
    }

    public function testRelativeCommandsImplicitRepeatsAndClose(): void
    {
        $cmds = Path::fromSvg('m 1 2 3 4 l 1 1 2 2 h 3 v 4 z')->commands();

        check(
            'SVG path · 小写相对命令与隐式重复（M 后续成对坐标按 L 处理）',
            \count($cmds) === 7
                && $cmds[0] === [Path::CMD_MOVE, 1.0, 2.0, 0.0, 0.0, 0.0, 0.0]
                && $cmds[1] === [Path::CMD_LINE, 4.0, 6.0, 0.0, 0.0, 0.0, 0.0]
                && $cmds[2] === [Path::CMD_LINE, 5.0, 7.0, 0.0, 0.0, 0.0, 0.0]
                && $cmds[3] === [Path::CMD_LINE, 7.0, 9.0, 0.0, 0.0, 0.0, 0.0]
                && $cmds[4] === [Path::CMD_LINE, 10.0, 9.0, 0.0, 0.0, 0.0, 0.0]
                && $cmds[5] === [Path::CMD_LINE, 10.0, 13.0, 0.0, 0.0, 0.0, 0.0]
                && $cmds[6] === [Path::CMD_CLOSE, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0],
            '实际 ' . \json_encode($cmds),
        );

        $this->flushChecks();
    }

    public function testDrawingAfterCloseRestartsAtSubpathStart(): void
    {
        $cmds = Path::fromSvg('M 1 2 L 3 4 Z L 5 6')->commands();

        check(
            'SVG path · Z 之后的绘制命令从子路径起点隐式续起',
            \count($cmds) === 5
                && $cmds[3] === [Path::CMD_MOVE, 1.0, 2.0, 0.0, 0.0, 0.0, 0.0]
                && $cmds[4] === [Path::CMD_LINE, 5.0, 6.0, 0.0, 0.0, 0.0, 0.0],
            '实际 ' . \json_encode($cmds),
        );

        $this->flushChecks();
    }

    public function testNumberSyntaxToleratesCompactForms(): void
    {
        $cmds = Path::fromSvg("M .5-.5\nL+1. 2e0\tl1e-1 2E+0")->commands();

        check(
            'SVG path · 数字语法：省略前导 0、正负号紧贴、尾点、指数、逗号/换行分隔',
            \count($cmds) === 3
                && $cmds[0] === [Path::CMD_MOVE, 0.5, -0.5, 0.0, 0.0, 0.0, 0.0]
                && $cmds[1] === [Path::CMD_LINE, 1.0, 2.0, 0.0, 0.0, 0.0, 0.0]
                && $cmds[2] === [Path::CMD_LINE, 1.1, 4.0, 0.0, 0.0, 0.0, 0.0],
            '实际 ' . \json_encode($cmds),
        );

        $this->flushChecks();
    }

    public function testArcConvertsToCubicsWithExactEndpoint(): void
    {
        // 半圆：|delta| = π ⇒ 2 段（每段 ≤ 90°），终点精确钉在 (2, 0)
        $cmds = Path::fromSvg('M 0 0 A 1 1 0 0 1 2 0')->commands();
        $minY = 0.0;
        foreach ($cmds as $c) {
            if ($c[0] === Path::CMD_CUBIC) {
                $minY = \min($minY, $c[2], $c[4], $c[6]);
            }
        }

        check(
            'SVG path · 半圆弧 = 2 段三次贝塞尔，终点精确、弧顶到 -1',
            \count($cmds) === 3
                && $cmds[1][0] === Path::CMD_CUBIC
                && $cmds[2][0] === Path::CMD_CUBIC
                && $cmds[2][5] === 2.0 && $cmds[2][6] === 0.0
                && \abs($minY + 1.0) < 0.001,
            '实际 ' . \json_encode($cmds),
        );

        // 半径不够连接两端点 ⇒ 等比放大（r=1、跨度 4 ⇒ 半径变 2），仍到精确终点
        $scaled = Path::fromSvg('M 0 0 A 1 1 0 0 1 4 0')->commands();
        $last = $scaled[\count($scaled) - 1];

        check(
            'SVG path · 弧半径不足时等比放大（不丢弧、终点不变）',
            \count($scaled) === 3 && $last[0] === Path::CMD_CUBIC
                && $last[5] === 4.0 && $last[6] === 0.0,
            '实际 ' . \json_encode($scaled),
        );

        $this->flushChecks();
    }

    public function testArcFlagsMayOmitSeparatorsAndDegenerateArcs(): void
    {
        $cmds = Path::fromSvg('M 0 0a1 1 0 011 1')->commands();
        check(
            'SVG path · 弧标志位可紧贴（0/1 单字符）且四分之一弧只出一段',
            \count($cmds) === 2 && $cmds[1][0] === Path::CMD_CUBIC
                && $cmds[1][5] === 1.0 && $cmds[1][6] === 1.0,
            '实际 ' . \json_encode($cmds),
        );

        $zeroRadius = Path::fromSvg('M 0 0 A 0 1 0 0 1 2 2')->commands();
        check(
            'SVG path · 弧半径为 0 退化成直线',
            \count($zeroRadius) === 2 && $zeroRadius[1][0] === Path::CMD_LINE
                && $zeroRadius[1][1] === 2.0 && $zeroRadius[1][2] === 2.0,
            '实际 ' . \json_encode($zeroRadius),
        );

        $samePoint = Path::fromSvg('M 1 1 A 1 1 0 0 1 1 1')->commands();
        check(
            'SVG path · 弧端点与当前点重合时整段略去',
            \count($samePoint) === 1,
            '实际 ' . \json_encode($samePoint),
        );

        $this->flushChecks();
    }

    public function testEmptyDataIsAnEmptyPath(): void
    {
        check(
            'SVG path · 空串 / 纯分隔符是合法空路径',
            Path::fromSvg('')->isEmpty() && Path::fromSvg("  ,\n\t ")->isEmpty(),
        );
        check(
            'SVG path · 换页符 \\f 也是分隔符',
            Path::fromSvg("\fM 0 0\fL 1 1")->commandCount() === 2,
        );

        $this->flushChecks();
    }

    public function testMalformedDataThrowsWithPosition(): void
    {
        $bad = [
            '1 2' => '需要命令字母',
            'L 1 2' => '路径必须以 M/m 开头',
            'Z' => '路径必须以 M/m 开头',
            'Z M 0 0' => '路径必须以 M/m 开头',
            'M' => '需要数字',
            'M 1' => '需要数字',
            'M 1 2 X 3' => '不支持的命令',
            'M 0 0 L 1e 2' => '指数缺少数字',
            'M 0 0 A 1 1 0 2 0 1 1' => '弧标志位',
            'M 0 0 Z 1 2' => '需要命令字母',
        ];
        $failures = [];
        foreach ($bad as $d => $needle) {
            try {
                Path::fromSvg($d);
                $failures[] = $d . ' → 未抛异常';
            } catch (\InvalidArgumentException $e) {
                if (!\str_contains($e->getMessage(), $needle) || !\str_contains($e->getMessage(), '字节')) {
                    $failures[] = $d . ' → ' . $e->getMessage();
                }
            }
        }
        check(
            'SVG path · 语法错抛 InvalidArgumentException（带字节位置与原因）',
            $failures === [],
            implode('；', $failures),
        );

        $this->flushChecks();
    }
}
