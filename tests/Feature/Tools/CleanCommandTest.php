<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Tools;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `drift clean` 的两档安全边界。
 *
 * 这条命令一次能删几个 G，所以判据不是"能删"，而是**不该删的没被删**：
 * 无 `--yes` 必须一个字节都不动；`build/base.yml`（构建输入）永远不在清单里；
 * `examples/<app>/build` 只在 `--all` 时才算目标。
 */
final class CleanCommandTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'drift-clean-' . \bin2hex(\random_bytes(4));
        \mkdir($this->root . '/_build/sub', 0700, true);
        \mkdir($this->root . '/build', 0700, true);
        \mkdir($this->root . '/examples/demo/build', 0700, true);
        \file_put_contents($this->root . '/_build/sub/x.log', 'log');
        \file_put_contents($this->root . '/build/frame.trace.out', 'frames 1');
        \file_put_contents($this->root . '/build/base.yml', 'shared: true');
        \file_put_contents($this->root . '/examples/demo/build/cache.bin', 'cache');
    }

    protected function tearDown(): void
    {
        $this->rmTree($this->root);
    }

    #[Test]
    public function testWithoutYesNothingIsTouched(): void
    {
        [$code, $out] = $this->execTool([]);

        self::assertSame(0, $code, $out);
        self::assertStringContainsString('可清理', $out);
        self::assertFileExists($this->root . '/_build/sub/x.log', '列清单不该删东西');
        self::assertFileExists($this->root . '/build/frame.trace.out');
    }

    #[Test]
    public function yes只清缓存与报告不动构建输入(): void
    {
        [$code, $out] = $this->execTool(['--yes']);

        self::assertSame(0, $code, $out);
        self::assertDirectoryDoesNotExist($this->root . '/_build');
        self::assertFileDoesNotExist($this->root . '/build/frame.trace.out');
        self::assertFileExists($this->root . '/build/base.yml', 'base.yml 是构建输入，不是产物');
        self::assertFileExists($this->root . '/examples/demo/build/cache.bin', 'apps 的建缓存要 --all 才动');
    }

    #[Test]
    public function all连增量缓存一起清(): void
    {
        [$code, $out] = $this->execTool(['--yes', '--all']);

        self::assertSame(0, $code, $out);
        self::assertDirectoryDoesNotExist($this->root . '/examples/demo/build');
        self::assertFileExists($this->root . '/build/base.yml');
    }

    /**
     * @param list<string> $args
     * @return array{0: int, 1: string}
     */
    private function execTool(array $args): array
    {
        $cmd = [\PHP_BINARY, \dirname(__DIR__, 3) . '/tools/drift-clean.php', '--root=' . $this->root, ...$args];
        $proc = \proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
        self::assertIsResource($proc, '起不了子进程');

        $out = (string) \stream_get_contents($pipes[1]);
        $err = (string) \stream_get_contents($pipes[2]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);
        $code = \proc_close($proc);

        return [$code, $out . $err];
    }

    private function rmTree(string $path): void
    {
        if ($path === '' || !\is_dir($path)) {
            return;
        }
        $walk = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($walk as $one) {
            $one->isDir() ? @\rmdir($one->getPathname()) : @\unlink($one->getPathname());
        }
        @\rmdir($path);
    }
}
