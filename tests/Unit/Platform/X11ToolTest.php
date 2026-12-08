<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Platform;

use Drift\Platform\X11\Tool;
use PHPUnit\Framework\TestCase;

/**
 * `Tool::find()`：PATH 扫描的判据 —— 只看可执行、按路径顺序、override 优先。
 *
 * 路径靠参数注入，不改进程环境：判据不许依赖"设过某个全局状态"。
 * 文件名随平台变（Windows 的 `is_executable` 按扩展名判定）。
 */
final class X11ToolTest extends TestCase
{
    private string $dir;

    private string $name;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'drift-tool-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir, 0o755, true);
        $this->name = \PHP_OS_FAMILY === 'Windows' ? 'xdg-open.exe' : 'xdg-open';
    }

    protected function tearDown(): void
    {
        if (!\is_dir($this->dir)) {
            return;
        }

        foreach (\glob($this->dir . \DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            @\chmod($file, 0o644);
            @\unlink($file);
        }
        @\rmdir($this->dir);
    }

    public function testFindsExecutableInPath(): void
    {
        $file = $this->dir . \DIRECTORY_SEPARATOR . $this->name;
        \file_put_contents($file, "#!/bin/sh\n");
        \chmod($file, 0o755);

        self::assertSame($file, Tool::find($this->name, '', $this->dir));
        self::assertNull(Tool::find('no-such-tool', '', $this->dir));
    }

    public function testNonExecutableIsIgnored(): void
    {
        \file_put_contents($this->dir . \DIRECTORY_SEPARATOR . 'ignored.txt', '');

        self::assertNull(Tool::find('ignored.txt', '', $this->dir));
    }

    public function testOverrideWinsOverPath(): void
    {
        $file = $this->dir . \DIRECTORY_SEPARATOR . $this->name;
        \file_put_contents($file, "#!/bin/sh\n");
        \chmod($file, 0o755);

        \putenv('DRIFT_X11_TOOL_TEST_BIN=' . $file);

        try {
            self::assertSame($file, Tool::find('xdg-open', 'DRIFT_X11_TOOL_TEST_BIN', '/nonexistent'));
        } finally {
            \putenv('DRIFT_X11_TOOL_TEST_BIN');
        }
    }
}
