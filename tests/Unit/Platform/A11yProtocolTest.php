<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Platform;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Errors;
use Drift\Input\SemanticsExpandEvent;
use Drift\Input\SemanticsInvokeEvent;
use Drift\Input\SemanticsScrollEvent;
use Drift\Input\SemanticsSetValueEvent;
use Drift\Platform\Macos\MacosPlatform;
use Drift\Platform\Macos\MacosWindowHost;
use Drift\Platform\Win32\Win32Platform;
use Drift\Platform\Win32\Win32WindowHost;
use Drift\Platform\X11\X11Platform;
use Drift\Platform\X11\X11WindowHost;

/**
 * 无障碍语义桥：三端 wire（`a11y-*`）→ 语义事件，pushSemantics 接线与桥锚点。
 * 真机读屏由各端人工门验；这里守住字段名与接线不静默漂移。
 */
final class A11yProtocolTest extends SmokeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Errors::reset();
        macosFakeReset();
        x11FakeReset();
    }

    protected function tearDown(): void
    {
        macosFakeReset();
        x11FakeReset();
        parent::tearDown();
    }

    public function testWin32TranslatesA11yWireEvents(): void
    {
        $platform = new Win32Platform();
        $handle = $platform->window()->createWindow('a11y', 320, 240);
        $input = $platform->input($handle);
        winPumpScript([
            ['type' => 'a11y-invoke', 'hwnd' => $handle, 'id' => 11],
            ['type' => 'a11y-expand', 'hwnd' => $handle, 'id' => 12, 'expand' => true],
            ['type' => 'a11y-set-value', 'hwnd' => $handle, 'id' => 13, 'value' => '你好'],
            ['type' => 'a11y-scroll', 'hwnd' => $handle, 'id' => 14, 'scroll' => '10,90'],
        ]);

        $platform->waitEvents(-1.0);
        $platform->pumpEvents();
        $invoke = $input->poll();
        check('wire · Win32 a11y-invoke ⇒ SemanticsInvokeEvent', $invoke instanceof SemanticsInvokeEvent && $invoke->id === 11);

        $platform->waitEvents(-1.0);
        $platform->pumpEvents();
        $expand = $input->poll();
        check('wire · Win32 a11y-expand ⇒ SemanticsExpandEvent', $expand instanceof SemanticsExpandEvent && $expand->id === 12 && $expand->expand === true);

        $platform->waitEvents(-1.0);
        $platform->pumpEvents();
        $setValue = $input->poll();
        check('wire · Win32 a11y-set-value ⇒ SemanticsSetValueEvent', $setValue instanceof SemanticsSetValueEvent && $setValue->id === 13 && $setValue->value === '你好');

        $platform->waitEvents(-1.0);
        $platform->pumpEvents();
        $scroll = $input->poll();
        check(
            'wire · Win32 a11y-scroll ⇒ SemanticsScrollEvent',
            $scroll instanceof SemanticsScrollEvent && $scroll->id === 14
                && $scroll->horizontalPercent === 10.0 && $scroll->verticalPercent === 90.0,
        );

        $this->flushChecks();
    }

    public function testMacosTranslatesA11yWireEvents(): void
    {
        $platform = new MacosPlatform();
        $handle = $platform->window()->createWindow('a11y', 320, 240);
        $input = $platform->input($handle);
        macosFakeEvents([
            ['type' => 'a11y-invoke', 'hwnd' => $handle, 'id' => 21],
            ['type' => 'a11y-set-value', 'hwnd' => $handle, 'id' => 22, 'value' => 'abc'],
        ]);

        $platform->waitEvents(-1.0);
        $platform->pumpEvents();
        $invoke = $input->poll();
        check('wire · macOS a11y-invoke ⇒ SemanticsInvokeEvent', $invoke instanceof SemanticsInvokeEvent && $invoke->id === 21);

        $platform->waitEvents(-1.0);
        $platform->pumpEvents();
        $setValue = $input->poll();
        check('wire · macOS a11y-set-value ⇒ SemanticsSetValueEvent', $setValue instanceof SemanticsSetValueEvent && $setValue->id === 22 && $setValue->value === 'abc');

        $this->flushChecks();
    }

    public function testX11TranslatesA11yWireEvents(): void
    {
        $platform = new X11Platform();
        $handle = $platform->window()->createWindow('a11y', 320, 240);
        $input = $platform->input($handle);
        x11FakeEvents([
            ['type' => 'a11y-expand', 'hwnd' => $handle, 'id' => 31, 'expand' => false],
            ['type' => 'a11y-scroll', 'hwnd' => $handle, 'id' => 32, 'scroll' => '-1,50'],
        ]);

        $platform->waitEvents(-1.0);
        $platform->pumpEvents();
        $expand = $input->poll();
        check('wire · X11 a11y-expand ⇒ SemanticsExpandEvent', $expand instanceof SemanticsExpandEvent && $expand->id === 31 && $expand->expand === false);

        $platform->waitEvents(-1.0);
        $platform->pumpEvents();
        $scroll = $input->poll();
        check(
            'wire · X11 a11y-scroll 负轴保持不动 ⇒ SemanticsScrollEvent',
            $scroll instanceof SemanticsScrollEvent && $scroll->id === 32
                && $scroll->horizontalPercent === -1.0 && $scroll->verticalPercent === 50.0,
        );

        $this->flushChecks();
    }

    public function testPushSemanticsReachesMacosAndX11Bridges(): void
    {
        $nodes = [['id' => 7, 'role' => 'button', 'name' => '保存', 'parent' => -1]];
        unset($GLOBALS['DRIFT_FAKE_MACOS_A11Y'], $GLOBALS['DRIFT_FAKE_X11_A11Y']);

        (new MacosWindowHost())->pushSemantics(3, $nodes);
        (new X11WindowHost())->pushSemantics(5, $nodes);

        check('接线 · macOS pushSemantics 调 drift_macos_a11y_push', ($GLOBALS['DRIFT_FAKE_MACOS_A11Y'] ?? []) === [[3, $nodes]]);
        check('接线 · X11 pushSemantics 调 drift_x11_a11y_push', ($GLOBALS['DRIFT_FAKE_X11_A11Y'] ?? []) === [[5, $nodes]]);
        $this->flushChecks();
    }

    public function testAnnounceReachesBridges(): void
    {
        unset(
            $GLOBALS['DRIFT_FAKE_MACOS_A11Y_ANNOUNCE'],
            $GLOBALS['DRIFT_FAKE_X11_A11Y_ANNOUNCE'],
            $GLOBALS['DRIFT_SMOKE_UIA_ANNOUNCE'],
        );

        (new Win32WindowHost())->announce(9, '已保存', true);
        (new MacosWindowHost())->announce(3, '已保存', false);
        (new X11WindowHost())->announce(5, '保存失败', true);

        check(
            '接线 · Win32 announce 调 drift_win_uia_announce',
            ($GLOBALS['DRIFT_SMOKE_UIA_ANNOUNCE'] ?? []) === [[9, '已保存', true]],
        );
        check(
            '接线 · macOS announce 调 drift_macos_a11y_announce',
            ($GLOBALS['DRIFT_FAKE_MACOS_A11Y_ANNOUNCE'] ?? []) === [[3, '已保存', false]],
        );
        check(
            '接线 · X11 announce 调 drift_x11_a11y_announce',
            ($GLOBALS['DRIFT_FAKE_X11_A11Y_ANNOUNCE'] ?? []) === [[5, '保存失败', true]],
        );
        $this->flushChecks();
    }

    public function testBridgeAnchors(): void
    {
        $root = \dirname(__DIR__, 3);
        $macos = (string) \file_get_contents($root . '/cpp-src/macos/drift_macos.mm');
        $x11 = (string) \file_get_contents($root . '/cpp-src/x11/drift_x11.cc');
        $atspi = (string) \file_get_contents($root . '/cpp-src/x11/a11y.cc');
        $win32 = (string) \file_get_contents($root . '/cpp-src/win32/drift_win32.cc');
        $uia = (string) \file_get_contents($root . '/cpp-src/win32/uia.cc');

        check(
            '桥 · macOS 用 NSAccessibilityElement 子类并响应 press / value / frame',
            \str_contains($macos, 'DriftA11yElement : NSAccessibilityElement')
                && \str_contains($macos, 'accessibilityPerformPress')
                && \str_contains($macos, 'setAccessibilityValue:')
                && \str_contains($macos, 'accessibilityFrame')
                && \str_contains($macos, 'NSAccessibilityPostNotification')
                && \str_contains($macos, 'php_drift_macos_a11y_push'),
        );
        check(
            '桥 · X11 走 libdbus + org.a11y.Bus / Socket.Embed / Accessible 接口',
            \str_contains($atspi, 'libdbus-1.so.3')
                && \str_contains($atspi, 'org.a11y.Bus')
                && \str_contains($atspi, 'org.a11y.atspi.Socket')
                && \str_contains($atspi, 'org.a11y.atspi.Accessible')
                && \str_contains($atspi, 'org.a11y.atspi.Component')
                && \str_contains($atspi, 'org.a11y.atspi.Event.Object')
                && \str_contains($x11, 'php_drift_x11_a11y_push')
                && \str_contains($x11, 'driftX11A11yDispatch()'),
        );
        check(
            '桥 · X11 D-Bus 私有连接必须先 close 再 unref（libdbus 否则退出时 abort）',
            \str_contains($atspi, 'DRIFT_DBUS_SYM(p_conn_close, dbus_connection_close)')
                && \str_contains($atspi, 'p_conn_close(session);')
                && \str_contains($atspi, 'p_conn_close(conn);')
                && \str_contains($atspi, 'p_conn_close(g_conn);'),
        );
        check(
            'wire · 三端统一用 a11y-*，Win32 不再发 uia-*',
            \str_contains($win32, '"a11y-invoke"') && !\str_contains($win32, '"uia-invoke"')
                && \str_contains($win32, '"a11y-scroll"') && !\str_contains($win32, '"uia-scroll"'),
        );
        check(
            '桥 · 读屏播报（announce）三端走 UIA Notification / NSAccessibility AnnouncementRequested / AT-SPI Announcement',
            \str_contains($win32, 'php_drift_win_uia_announce')
                && \str_contains($uia, 'UiaRaiseNotificationEvent')
                && \str_contains($uia, 'driftUiaAnnounce')
                && \str_contains($macos, 'php_drift_macos_a11y_announce')
                && \str_contains($macos, 'NSAccessibilityAnnouncementRequestedNotification')
                && \str_contains($atspi, 'driftX11A11yAnnounce')
                && \str_contains($atspi, '"Announcement"')
                && \str_contains($x11, 'php_drift_x11_a11y_announce'),
        );
        $this->flushChecks();
    }
}
