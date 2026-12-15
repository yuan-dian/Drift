<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Platform;

use Drift\Platform\Win32\Win32Notifier;
use Drift\Platform\Win32\Win32Tray;
use Drift\Platform\X11\X11Notifier;
use Drift\Platform\X11\X11Tray;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** 托盘 / 系统通知的纯逻辑判据：bridge 转发与 X11 参数拼装。 */
final class TrayNotifierTest extends TestCase
{
    protected function tearDown(): void
    {
        unset(
            $GLOBALS['DRIFT_SMOKE_TRAY_INSTALLS'],
            $GLOBALS['DRIFT_SMOKE_TRAY_REMOVALS'],
            $GLOBALS['DRIFT_SMOKE_TRAY_RESULT'],
            $GLOBALS['DRIFT_SMOKE_TRAY_MENUS'],
            $GLOBALS['DRIFT_SMOKE_TRAY_MENU_RESULT'],
            $GLOBALS['DRIFT_SMOKE_NOTIFICATIONS'],
            $GLOBALS['DRIFT_SMOKE_NOTIFY_RESULT'],
        );
    }

    #[Test]
    public function testWin32TrayForwardsTooltipIconAndResult(): void
    {
        $GLOBALS['DRIFT_SMOKE_TRAY_INSTALLS'] = [];
        $GLOBALS['DRIFT_SMOKE_TRAY_REMOVALS'] = 0;
        $tray = new Win32Tray();

        self::assertTrue($tray->install('Drift 示例台', 'info'));
        self::assertSame([['Drift 示例台', 'info']], $GLOBALS['DRIFT_SMOKE_TRAY_INSTALLS']);

        $GLOBALS['DRIFT_SMOKE_TRAY_RESULT'] = false;
        self::assertFalse($tray->install('Drift 示例台'));
        self::assertSame(['Drift 示例台', 'app'], $GLOBALS['DRIFT_SMOKE_TRAY_INSTALLS'][1]);

        $tray->remove();
        self::assertSame(1, $GLOBALS['DRIFT_SMOKE_TRAY_REMOVALS']);
    }

    #[Test]
    public function testWin32TraySetMenuForwardsMenuItemData(): void
    {
        $GLOBALS['DRIFT_SMOKE_TRAY_MENUS'] = [];
        $tray = new Win32Tray();

        $items = [
            ['id' => 1, 'label' => '显示', 'enabled' => true, 'checked' => false, 'separator' => false],
            ['id' => 2, 'label' => '', 'enabled' => true, 'checked' => false, 'separator' => true],
            ['id' => 3, 'label' => '静音', 'enabled' => false, 'checked' => true, 'separator' => false],
        ];
        self::assertTrue($tray->setMenu($items));
        self::assertSame([$items], $GLOBALS['DRIFT_SMOKE_TRAY_MENUS']);

        $GLOBALS['DRIFT_SMOKE_TRAY_MENU_RESULT'] = false;
        self::assertFalse($tray->setMenu([]));
        self::assertSame([], $GLOBALS['DRIFT_SMOKE_TRAY_MENUS'][1], '空数组原样下发（= 清除菜单）');
    }

    #[Test]
    public function testX11TrayQueuesMenuBeforeInstall(): void
    {
        self::assertTrue((new X11Tray())->setMenu([]), '未安装时先记下菜单，install() 后随 yad 一起下发');
    }

    #[Test]
    public function testWin32NotifierForwardsTitleBodyIcon(): void
    {
        $GLOBALS['DRIFT_SMOKE_NOTIFICATIONS'] = [];
        $notifier = new Win32Notifier();

        self::assertTrue($notifier->notify('标题', '正文', 'warn'));
        self::assertSame([['标题', '正文', 'warn']], $GLOBALS['DRIFT_SMOKE_NOTIFICATIONS']);

        $GLOBALS['DRIFT_SMOKE_NOTIFY_RESULT'] = false;
        self::assertFalse($notifier->notify('标题', '正文'));
        self::assertSame(['标题', '正文', 'info'], $GLOBALS['DRIFT_SMOKE_NOTIFICATIONS'][1]);
    }

    #[Test]
    public function testX11NotifierArgsMapIconsToFreedesktopNames(): void
    {
        self::assertSame(
            ['--icon=dialog-warning', '--expire-time=5000', '--', '标题', '正文'],
            X11Notifier::args('标题', '正文', 'warn'),
        );
        self::assertSame(
            ['--icon=dialog-error', '--expire-time=5000', '--', 'a', 'b'],
            X11Notifier::args('a', 'b', 'error'),
        );
        // 与托盘共用同一份图标映射：未知名字回落 app
        self::assertSame(
            ['--icon=application-x-executable', '--expire-time=5000', '--', 'a', 'b'],
            X11Notifier::args('a', 'b', 'unknown'),
        );
        // 标题 / 正文以 `-` 开头时不能被 notify-send 当成选项（`--` 终止选项解析）
        self::assertSame(
            ['--icon=dialog-information', '--expire-time=5000', '--', '-5% 完成', '-x'],
            X11Notifier::args('-5% 完成', '-x', 'info'),
        );
    }
}
