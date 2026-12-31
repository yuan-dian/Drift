<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Platform;

use Drift\Platform\ProfileDir;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** `DRIFT_PROFILE_DIR`：配置目录覆盖与 Win32 单实例锁的 profile 作用域化。 */
final class ProfileDirTest extends TestCase
{
    protected function tearDown(): void
    {
        \putenv('DRIFT_PROFILE_DIR');
    }

    #[Test]
    public function testWithoutOverrideKeepsNativeDirAndLockId(): void
    {
        \putenv('DRIFT_PROFILE_DIR');
        self::assertNull(ProfileDir::override());
        self::assertSame('/native/config', ProfileDir::resolve('/native/config'));
        self::assertSame('hello', ProfileDir::lockId('hello', '/native/config'));

        \putenv('DRIFT_PROFILE_DIR=');
        self::assertNull(ProfileDir::override(), '空串等同未设置');
    }

    #[Test]
    public function testOverrideReplacesBaseDirAndScopesLockIds(): void
    {
        \putenv('DRIFT_PROFILE_DIR=/tmp/profile-a');
        try {
            self::assertSame('/tmp/profile-a', ProfileDir::override());
            self::assertSame('/tmp/profile-a', ProfileDir::resolve('/native/config'));

            $a = ProfileDir::lockId('hello', '/tmp/profile-a');
            self::assertNotSame('hello', $a);
            self::assertSame($a, ProfileDir::lockId('hello', '/tmp/profile-a'), '同 profile 同应用验证稳定');
            self::assertNotSame($a, ProfileDir::lockId('hello', '/tmp/profile-b'), '不同 profile 不得互抢锁');
            self::assertNotSame($a, ProfileDir::lockId('other', '/tmp/profile-a'), '不同应用不得互抢锁');
            self::assertNotSame($a, ProfileDir::lockId('hello', '/native/config'), '与真实目录的锁也不同');
        } finally {
            \putenv('DRIFT_PROFILE_DIR');
        }

        // 变量清掉后立刻恢复原语义
        self::assertSame('hello', ProfileDir::lockId('hello', '/native/config'));
    }
}
