<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\App;

use Drift\App\AtomicFile;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** 状态文件原子替换：成功无残留、失败清临时文件且不破坏原现场。 */
final class AtomicFileTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/drift-atomic-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        if ($this->dir === '') {
            return;
        }
        foreach (glob($this->dir . '/*') ?: [] as $path) {
            is_dir($path) ? @rmdir($path) : @unlink($path);
        }
        @rmdir($this->dir);
    }

    #[Test]
    public function testWritesAndReplacesExistingFileWithoutTempResidue(): void
    {
        $path = $this->dir . '/state.txt';
        self::assertSame('', AtomicFile::write($path, 'old'));
        self::assertSame('old', (string) file_get_contents($path));

        self::assertSame('', AtomicFile::write($path, 'new-data'));
        self::assertSame('new-data', (string) file_get_contents($path));
        self::assertSame([], glob($this->dir . '/*.tmp.*') ?: []);
    }

    #[Test]
    public function testRenameFailureCleansTempAndKeepsExistingContent(): void
    {
        // 目标被目录占住 ⇒ rename 替换失败；原目标不动、临时文件清干净
        $blocked = $this->dir . '/blocked';
        mkdir($blocked, 0700);
        $error = AtomicFile::write($blocked, 'data');
        self::assertNotSame('', $error);
        self::assertDirectoryExists($blocked);
        self::assertSame([], glob($this->dir . '/*.tmp.*') ?: []);

        // 已存在的正常文件可被覆盖且内容为最后一次写入
        $path = $this->dir . '/keep.txt';
        file_put_contents($path, 'keep');
        self::assertSame('', AtomicFile::write($path, 'replacement'));
        self::assertSame('replacement', (string) file_get_contents($path));
        self::assertSame([], glob($this->dir . '/*.tmp.*') ?: []);
    }

    #[Test]
    public function testMissingDirectoryFailsWithoutThrowing(): void
    {
        $error = AtomicFile::write($this->dir . '/missing/state.txt', 'data');
        self::assertNotSame('', $error);
        self::assertSame([], glob($this->dir . '/*.tmp.*') ?: []);
    }
}
