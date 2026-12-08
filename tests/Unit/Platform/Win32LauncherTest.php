<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Platform;

use Drift\Errors;
use Drift\Platform\Win32\Win32Launcher;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** `Launcher` → Win32 桥：只验意图有没有原样送到，不测系统协议注册。 */
final class Win32LauncherTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($GLOBALS['DRIFT_SMOKE_OPEN_URLS'], $GLOBALS['DRIFT_SMOKE_OPEN_URL_RESULT']);
        Errors::reset();
    }

    #[Test]
    public function testForwardsUrlVerbatim(): void
    {
        $GLOBALS['DRIFT_SMOKE_OPEN_URLS'] = [];

        self::assertTrue((new Win32Launcher())->openUrl('https://example.test/a?b=c&d=e'));
        self::assertSame(['https://example.test/a?b=c&d=e'], $GLOBALS['DRIFT_SMOKE_OPEN_URLS']);
    }

    #[Test]
    public function testSystemRefusalIsNotSwallowed(): void
    {
        // 默认 debug=true：RECOVERABLE 会 exit(3)，这里必须在默认状态下验"返回 false"
        Errors::reset();
        $GLOBALS['DRIFT_SMOKE_OPEN_URL_RESULT'] = false;

        self::assertFalse((new Win32Launcher())->openUrl('https://example.test/no'));
        self::assertNotSame([], array_filter(
            Errors::recentDiagnostics(),
            static fn(string $line): bool => str_contains($line, '系统拒绝打开地址'),
        ), '失败要留诊断，不能静默');
    }
}
