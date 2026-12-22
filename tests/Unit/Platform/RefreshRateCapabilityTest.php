<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Platform;

use Drift\Platform\Macos\MacosScreen;
use Drift\Platform\Macos\MacosWindowHost;
use Drift\Platform\Win32\Win32Screen;
use Drift\Platform\Win32\Win32WindowHost;
use Drift\Platform\X11\X11Screen;
use Drift\Platform\X11\X11WindowHost;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * 刷新率端口：桥返回非法值统一归一成 `null`，查询失败不抛。
 */
final class RefreshRateCapabilityTest extends TestCase
{
    protected function setUp(): void
    {
        winLoopReset();
        unset(
            $GLOBALS['DRIFT_FAKE_X11_REFRESH_RATE'],
            $GLOBALS['DRIFT_FAKE_MACOS_REFRESH_RATE'],
        );
    }

    protected function tearDown(): void
    {
        unset(
            $GLOBALS['DRIFT_FAKE_X11_REFRESH_RATE'],
            $GLOBALS['DRIFT_FAKE_MACOS_REFRESH_RATE'],
        );
    }

    #[Test]
    public function testWin32RefreshRate(): void
    {
        $screen = new Win32Screen(new Win32WindowHost(), 1);

        $GLOBALS['DRIFT_SMOKE_REFRESH_RATE'] = 120.0;
        self::assertSame(120.0, $screen->refreshRate());

        $GLOBALS['DRIFT_SMOKE_REFRESH_RATE'] = 0.0;
        self::assertNull($screen->refreshRate());
        self::assertNull((new Win32Screen(new Win32WindowHost(), 0))->refreshRate());
    }

    #[Test]
    public function testX11RefreshRate(): void
    {
        $screen = new X11Screen(new X11WindowHost(), 1);

        $GLOBALS['DRIFT_FAKE_X11_REFRESH_RATE'] = 144.0;
        self::assertSame(144.0, $screen->refreshRate());

        $GLOBALS['DRIFT_FAKE_X11_REFRESH_RATE'] = 0.0;
        self::assertNull($screen->refreshRate());
        self::assertNull((new X11Screen(new X11WindowHost(), 0))->refreshRate());
    }

    #[Test]
    public function testMacosRefreshRate(): void
    {
        $screen = new MacosScreen(new MacosWindowHost(), 1);

        $GLOBALS['DRIFT_FAKE_MACOS_REFRESH_RATE'] = 60.0;
        self::assertSame(60.0, $screen->refreshRate());

        $GLOBALS['DRIFT_FAKE_MACOS_REFRESH_RATE'] = 0.0;
        self::assertNull($screen->refreshRate());
        self::assertNull((new MacosScreen(new MacosWindowHost(), 0))->refreshRate());
    }

    #[Test]
    public function testThreeBridgesExposeRefreshProbe(): void
    {
        $root = \dirname(__DIR__, 3);
        $win = (string) \file_get_contents($root . '/cpp-src/win32/drift_win32.cc');
        $x11 = (string) \file_get_contents($root . '/cpp-src/x11/drift_x11.cc');
        $mac = (string) \file_get_contents($root . '/cpp-src/macos/drift_macos.mm');

        self::assertStringContainsString('php_drift_win_refresh_rate', $win);
        self::assertStringContainsString('EnumDisplaySettingsW', $win);
        self::assertStringContainsString('MonitorFromWindow', $win);
        self::assertStringContainsString('php_drift_x11_refresh_rate', $x11);
        self::assertStringContainsString('XRRGetScreenResourcesCurrent', $x11);
        self::assertStringContainsString('libXrandr.so.2', $x11);
        self::assertStringContainsString('php_drift_macos_refresh_rate', $mac);
        self::assertStringContainsString('CGDisplayModeGetRefreshRate', $mac);
        self::assertStringContainsString('maximumFramesPerSecond', $mac);
    }
}
