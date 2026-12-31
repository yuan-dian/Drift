<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Platform;

use Drift\Platform\FileInstanceLock;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * X11 / macOS 共用的文件锁单实例。
 *
 * ★ 真机跨进程行为由平台门验；这里钉住「锁文件不删、主实例写 pid、
 *   第二实例有界重试唤起、释放后可重新拿锁」这几条形状。
 */
final class FileInstanceLockTest extends TestCase
{
    /** @var list<string> 清理用绝对路径 */
    private array $cleanup = [];

    protected function tearDown(): void
    {
        foreach (array_reverse($this->cleanup) as $path) {
            if (is_file($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                @rmdir($path);
            }
        }
        $this->cleanup = [];
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/drift-instance-lock-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700, true);
        $this->cleanup[] = $dir;

        return $dir;
    }

    #[Test]
    public function testPrimaryWritesPidAndReleasesForNextAcquire(): void
    {
        $dir = $this->tempDir();
        $primary = FileInstanceLock::acquire('Demo/App', $dir, static fn (): bool => true);
        self::assertNotNull($primary);
        self::assertTrue($primary->isPrimary());
        self::assertFalse($primary->activateExisting(), '主实例不唤起自己');

        $lockPath = $dir . '/Demo_App/instance.lock';
        $this->cleanup[] = $dir . '/Demo_App';
        $this->cleanup[] = $lockPath;
        self::assertFileExists($lockPath);
        if (PHP_OS_FAMILY !== 'Windows') {
            // Windows 的 flock 是强制锁：持有句柄时其他句柄读不到 pid 文件（本类只在 POSIX 用）
            self::assertSame((string) getmypid(), trim((string) file_get_contents($lockPath)));
        }

        // 同进程重复 acquire 给同一把锁（同一进程本来就是主实例）
        self::assertSame($primary, FileInstanceLock::acquire('Demo/App', $dir, static fn (): bool => true));

        $primary->release();
        $third = FileInstanceLock::acquire('Demo/App', $dir, static fn (): bool => true);
        self::assertNotNull($third);
        self::assertNotSame($primary, $third);
        self::assertTrue($third->isPrimary(), '释放后锁可重新获取');
        $third->release();
    }

    #[Test]
    public function testContendedAcquireIsNonPrimary(): void
    {
        $dir = $this->tempDir();
        mkdir($dir . '/held', 0700);
        $this->cleanup[] = $dir . '/held';
        $path = $dir . '/held/instance.lock';
        $this->cleanup[] = $path;
        $hold = fopen($path, 'c+');
        self::assertIsResource($hold);
        self::assertTrue(flock($hold, LOCK_EX | LOCK_NB));
        try {
            $lock = FileInstanceLock::acquire('held', $dir, static fn (): bool => true);
            self::assertNotNull($lock);
            self::assertFalse($lock->isPrimary());
            $lock->release();
        } finally {
            flock($hold, LOCK_UN);
            fclose($hold);
        }
    }

    #[Test]
    public function testActivateExistingRetriesThenSucceeds(): void
    {
        $dir = $this->tempDir();
        $path = $dir . '/pid';
        $this->cleanup[] = $path;
        file_put_contents($path, "4321\n");

        $seen = [];
        $lock = new FileInstanceLock($path, false, null, static function (int $pid) use (&$seen): bool {
            $seen[] = $pid;

            return count($seen) >= 3;
        });
        self::assertTrue($lock->activateExisting());
        self::assertSame([4321, 4321, 4321], $seen);
    }

    #[Test]
    public function testEmptyPidStillUsesTheRetryWindow(): void
    {
        $dir = $this->tempDir();
        $path = $dir . '/pid';
        $this->cleanup[] = $path;
        // 主实例已 flock 但还没写完 pid：空文件不能当"读不到就立刻放弃"。
        file_put_contents($path, '');

        $calls = 0;
        $lock = new FileInstanceLock($path, false, null, static function () use (&$calls): bool {
            $calls++;

            return false;
        });
        $started = \microtime(true);
        self::assertFalse($lock->activateExisting());
        $elapsedMs = (\microtime(true) - $started) * 1000.0;

        self::assertSame(0, $calls, '空 pid 不该拿 0 去唤起');
        self::assertGreaterThanOrEqual(400.0, $elapsedMs, '空 pid 也要走满 10×50ms 重试窗口');
    }

    #[Test]
    public function testActivationFailureIsBounded(): void
    {
        $dir = $this->tempDir();
        $path = $dir . '/pid';
        $this->cleanup[] = $path;
        file_put_contents($path, (string) getmypid());
        $calls = 0;
        $lock = new FileInstanceLock($path, false, null, static function () use (&$calls): bool {
            $calls++;

            return false;
        });
        self::assertFalse($lock->activateExisting());
        self::assertSame(10, $calls);
    }

    #[Test]
    public function testEmptyConfigDirOrIdRefusesToLock(): void
    {
        self::assertNull(FileInstanceLock::acquire('app', '', static fn (): bool => true));
        self::assertNull(FileInstanceLock::acquire('', sys_get_temp_dir(), static fn (): bool => true));
    }

    #[Test]
    public function testSafeIdNeutralizesPathSeparators(): void
    {
        self::assertSame('a_b_c', FileInstanceLock::safeId('a/b\\c'));
        self::assertSame('_', FileInstanceLock::safeId('..'));
        self::assertSame('_', FileInstanceLock::safeId(''));
        self::assertSame('demo.app-1', FileInstanceLock::safeId('demo.app-1'));
    }

    /**
     * 锁句柄必须 close-on-exec：`ProcessTaskHost` 用 proc_open 起 worker，
     * 子进程若继承 fd，会把 flock 一起带走 —— 主进程退出后新实例永远进不来。
     */
    #[Test]
    public function testLockHandleIsCloseOnExecAcrossChildProcesses(): void
    {
        $dir = $this->tempDir();
        $primary = FileInstanceLock::acquire('cloexec', $dir, static fn (): bool => true);
        self::assertNotNull($primary);
        self::assertTrue($primary->isPrimary());

        $proc = proc_open(
            [PHP_BINARY, '-r', 'usleep(800000);'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        self::assertIsResource($proc, '子进程起不来');
        fclose($pipes[0]);
        try {
            $primary->release();
            $again = FileInstanceLock::acquire('cloexec', $dir, static fn (): bool => true);
            self::assertNotNull($again);
            self::assertTrue($again->isPrimary(), '子进程不得继承锁句柄（否则 flock 随子进程继续占用）');
            $again->release();
        } finally {
            @proc_terminate($proc);
            foreach ([1, 2] as $i) {
                if (isset($pipes[$i]) && is_resource($pipes[$i])) {
                    fclose($pipes[$i]);
                }
            }
            @proc_close($proc);
        }
    }
}
