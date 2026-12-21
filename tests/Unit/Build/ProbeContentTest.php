<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Build;

use Drift\Dev\Tests\Support\SmokeTestCase;

/**
 * 「非白占比」只区分画了与全白，不是内容多少。
 * hello 白底一行字实测 0.2%，曾被 probe-window 的 1% 硬阈值误判成空白窗。
 */
final class ProbeContentTest extends SmokeTestCase
{
    public function testWindowProbeUsesSharedContentRule(): void
    {
        $root = dirname(__DIR__, 3);
        $src = (string) file_get_contents($root . '/tools/probe-window.py');
        check(
            'probe-window 从 probe_pixels 取内容判据，不再自带比例阈值',
            str_contains($src, 'from probe_pixels import content_stats')
                && str_contains($src, 'stats["ok"]')
                && !str_contains($src, 'total * 0.01')
        );
        $two = (string) file_get_contents($root . '/tools/probe-two-windows.py');
        check(
            '双窗探针也走同一判据（不各自留一份比例阈值）',
            str_contains($two, 'content_stats') && !str_contains($two, 'ratio > 0.0005')
        );
        $this->flushChecks();
    }

    public function testSharedRuleKnowsBlankSolidAndMinimalApp(): void
    {
        $root = dirname(__DIR__, 3);
        $py = getenv('PYTHON_BIN') ?: 'python';

        // ★ T0 不依赖 Python：`docs/contributing/setup.md` 只说"Python 只给真机探针用"。
        //   缺解释器时这条是**没测到**，不是产品坏了 —— 三态里 SKIP 才是它的位置，
        //   否则 `verify --fast` 在只有 PHP 的机器上恒红，红的原因还与本仓无关。
        $version = [];
        $probeCode = 0;
        exec(escapeshellarg($py) . ' -V 2>&1', $version, $probeCode);
        if ($probeCode !== 0) {
            self::markTestSkipped("本机没有 Python（{$py}）：像素判据契约的自检留给装了 Python 的机器 / CI");
        }

        $cmd = escapeshellarg($py) . ' ' . escapeshellarg($root . '/tools/probe_pixels.py') . ' --selftest 2>&1';
        // ★ 显式 cp1252：CI runner 就是这么开 stdout 的，本地默认 UTF-8 会漏掉这层。
        //   用 putenv（不是 `VAR=value cmd` 前缀）—— Windows 上 exec 走 cmd.exe，前缀语法无效。
        $old = getenv('PYTHONIOENCODING');
        putenv('PYTHONIOENCODING=cp1252');
        try {
            exec($cmd, $out, $rc);
        } finally {
            $old === false ? putenv('PYTHONIOENCODING') : putenv('PYTHONIOENCODING=' . $old);
        }
        check(
            'probe_pixels 自检认得白纸 / 纯色块 / hello 的 0.2% 文字，且 cp1252 下不炸',
            $rc === 0,
            implode("\n", array_slice($out, -5))
        );
        $this->flushChecks();
    }

    public function testCaptureFallbackUsesContentVerdictNotNonwhiteCount(): void
    {
        $root = dirname(__DIR__, 3);
        $py = getenv('PYTHON_BIN') ?: 'python';

        $version = [];
        $probeCode = 0;
        exec(escapeshellarg($py) . ' -V 2>&1', $version, $probeCode);
        if ($probeCode !== 0) {
            self::markTestSkipped("本机没有 Python（{$py}）：抓图兜底自检留给装了 Python 的机器 / CI");
        }

        $cmd = escapeshellarg($py) . ' ' . escapeshellarg($root . '/tools/probe-window.py')
            . ' --selftest-capture 2>&1';
        $old = getenv('PYTHONIOENCODING');
        putenv('PYTHONIOENCODING=cp1252');
        try {
            exec($cmd, $out, $rc);
        } finally {
            $old === false ? putenv('PYTHONIOENCODING') : putenv('PYTHONIOENCODING=' . $old);
        }
        check(
            '三级抓图兜底按"有没有内容"接管：PrintWindow(2)/flag=0/屏幕 DC，纯色兜底不假绿',
            $rc === 0,
            implode("\n", array_slice($out, -8))
        );
        $this->flushChecks();
    }
}
