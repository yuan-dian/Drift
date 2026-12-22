<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Platform;

use Drift\Geometry\Rect;
use Drift\Platform\Win32\Win32Screen;
use Drift\Platform\Win32\Win32WindowHost;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * 全屏 / 置顶 / 显示器枚举：**翻译层**的判据（桥 ABI ⇄ 框架类型）。
 *
 * ★ 真机效果（真的压过任务栏、真的覆盖整屏）由 `probe-window.py` 那一层守；
 *   这里只钉"物理像素原样上抛、`scale` 不被除、幂等开关不被二次改写"。
 * ★ 用 `tools/fakes/win32.php` 的假桥：`drift_win_monitors()` 默认一块
 *   1920×1080 主屏，可用区扣 40px 任务栏。
 */
final class Win32WindowCapabilitiesTest extends TestCase
{
    protected function setUp(): void
    {
        winLoopReset();
    }

    #[Test]
    public function testFullscreenRoundTripsThroughTheBridge(): void
    {
        $host = new Win32WindowHost();

        self::assertFalse($host->isFullscreen(7));
        $host->setFullscreen(7, true);
        self::assertTrue($host->isFullscreen(7));
        $host->setFullscreen(7, false);
        self::assertFalse($host->isFullscreen(7));
    }

    #[Test]
    public function testHideAndFocusReachTheBridge(): void
    {
        unset($GLOBALS['DRIFT_SMOKE_HIDE'], $GLOBALS['DRIFT_SMOKE_FOCUS']);
        $host = new Win32WindowHost();

        $host->hide(11);
        $host->focus(11);

        self::assertSame([11], $GLOBALS['DRIFT_SMOKE_HIDE'] ?? []);
        self::assertSame([11], $GLOBALS['DRIFT_SMOKE_FOCUS'] ?? []);
    }

    #[Test]
    public function testAlwaysOnTopIsIndependentOfFullscreen(): void
    {
        $host = new Win32WindowHost();

        $host->setFullscreen(9, true);
        $host->setAlwaysOnTop(9, true);

        self::assertTrue($host->isFullscreen(9));
        self::assertTrue($GLOBALS['DRIFT_SMOKE_TOPMOST'][9] ?? false);

        // 退出全屏不该顺手把置顶也关掉（两件事正交）
        $host->setFullscreen(9, false);
        self::assertTrue($GLOBALS['DRIFT_SMOKE_TOPMOST'][9] ?? false);
    }

    #[Test]
    public function testMonitorsKeepPhysicalPixelsAndPerScreenScale(): void
    {
        $GLOBALS['DRIFT_SMOKE_MONITORS'] = [
            ['x' => 0, 'y' => 0, 'w' => 2560, 'h' => 1440,
             'wx' => 0, 'wy' => 0, 'ww' => 2560, 'wh' => 1400,
             'scale' => 1.5, 'primary' => true],
            ['x' => 2560, 'y' => 0, 'w' => 1920, 'h' => 1080,
             'wx' => 2560, 'wy' => 0, 'ww' => 1920, 'wh' => 1080,
             'scale' => 1.0, 'primary' => false],
        ];

        $screen = new Win32Screen(new Win32WindowHost(), 1);
        $monitors = $screen->monitors();

        self::assertCount(2, $monitors);
        // ★ 物理像素原样：除过 scale 的值会让"全屏覆盖整屏"少 1.5 倍
        self::assertSame(2560.0, $monitors[0]->bounds->width);
        self::assertSame(1400.0, $monitors[0]->workArea->height);
        self::assertSame(1.5, $monitors[0]->scale);
        self::assertTrue($monitors[0]->primary);
        self::assertSame(2560.0, $monitors[1]->bounds->left);
        self::assertFalse($monitors[1]->primary);
    }

    #[Test]
    public function testEmptyMonitorListIsNotAnError(): void
    {
        $GLOBALS['DRIFT_SMOKE_MONITORS'] = [];

        $screen = new Win32Screen(new Win32WindowHost(), 1);

        self::assertSame([], $screen->monitors());
    }

    #[Test]
    public function testMonitorBoundsArePlainRects(): void
    {
        $GLOBALS['DRIFT_SMOKE_MONITORS'] = [[
            'x' => -1920, 'y' => -200, 'w' => 1920, 'h' => 1080,
            'wx' => -1920, 'wy' => -200, 'ww' => 1920, 'wh' => 1040,
            'scale' => 1.0, 'primary' => false,
        ]];

        $monitors = (new Win32Screen(new Win32WindowHost(), 1))->monitors();

        // 副屏在主屏左边时 left 是负数 —— 夹取/换算都不能先 `max(0, …)`
        self::assertInstanceOf(Rect::class, $monitors[0]->bounds);
        self::assertSame(-1920.0, $monitors[0]->bounds->left);
        self::assertSame(-200.0, $monitors[0]->bounds->top);
    }
}
