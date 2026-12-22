<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Platform;

use Drift\Geometry\Axis;
use Drift\Input\FilesDroppedEvent;
use Drift\Input\PointerEvent;
use Drift\Input\ScrollEvent;
use Drift\Platform\WakeReason;
use Drift\Platform\X11\X11Platform;
use Drift\Platform\X11\X11Screen;
use Drift\Platform\X11\X11WindowHost;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * X11 补齐的能力：坐标统一除 DPR、拖放、显示器、单实例、全屏置顶状态。
 *
 * ★ 桥的 C++ 实现由 Linux 门编译 / 真机探针守；这里验 PHP 翻译层并用静态
 *   锚点挡住"桥入口被删掉"这类静默退化。
 */
final class X11CapabilitiesTest extends TestCase
{
    protected function setUp(): void
    {
        if (!function_exists('x11FakeReset')) {
            require_once dirname(__DIR__, 3) . '/tools/fakes/x11.php';
        }
        x11FakeReset();
    }

    protected function tearDown(): void
    {
        x11FakeReset();
    }

    #[Test]
    public function testPointerWheelAndDropCoordinatesDivideDpr(): void
    {
        $platform = new X11Platform();
        $handle = $platform->window()->createWindow('坐标', 320, 240);
        $GLOBALS['DRIFT_FAKE_X11_DPI'] = 120.0;   // 1.25×
        x11FakeEvents([
            ['type' => 'pointer', 'hwnd' => $handle, 'x' => 300, 'y' => 150,
             'button' => 0, 'phase' => 0, 'ctrl' => true, 'alt' => false, 'shift' => false],
            ['type' => 'wheel', 'hwnd' => $handle, 'x' => 250, 'y' => 125,
             'delta' => 120, 'axis' => 'vertical'],
            ['type' => 'files-dropped', 'hwnd' => $handle, 'paths' => "/tmp/a\n/tmp/b",
             'x' => 500, 'y' => 250],
        ]);

        $input = $platform->input($handle);
        for ($i = 0; $i < 3; $i++) {
            self::assertSame(WakeReason::Message, $platform->waitEvents(-1.0));
            self::assertSame(1, $platform->pumpEvents());
        }

        $pointer = $input->poll();
        self::assertInstanceOf(PointerEvent::class, $pointer);
        self::assertSame(240.0, $pointer->x);
        self::assertSame(120.0, $pointer->y);

        $wheel = $input->poll();
        self::assertInstanceOf(ScrollEvent::class, $wheel);
        self::assertSame(200.0, $wheel->x);
        self::assertSame(100.0, $wheel->y);
        self::assertSame(1.0, $wheel->delta);
        self::assertSame(Axis::Vertical, $wheel->axis);

        $drop = $input->poll();
        self::assertInstanceOf(FilesDroppedEvent::class, $drop);
        self::assertSame(['/tmp/a', '/tmp/b'], $drop->paths());
        self::assertSame(400.0, $drop->x);
        self::assertSame(200.0, $drop->y);
    }

    #[Test]
    public function testMonitorsAssemblePhysicalRows(): void
    {
        $GLOBALS['DRIFT_FAKE_X11_MONITORS'] = [
            ['x' => 0, 'y' => 0, 'w' => 2560, 'h' => 1440,
             'wx' => 0, 'wy' => 0, 'ww' => 2560, 'wh' => 1400,
             'scale' => 1.5, 'primary' => true],
            ['x' => 2560, 'y' => 0, 'w' => 1920, 'h' => 1080,
             'wx' => 2560, 'wy' => 0, 'ww' => 1920, 'wh' => 1080,
             'scale' => 1.0, 'primary' => false],
        ];

        $monitors = (new X11Screen(new X11WindowHost(), 1))->monitors();

        self::assertCount(2, $monitors);
        self::assertSame(2560.0, $monitors[0]->bounds->width);
        self::assertSame(1400.0, $monitors[0]->workArea->height, '工作区按桥给的 wx/wy/ww/wh 组装');
        self::assertSame(1.5, $monitors[0]->scale);
        self::assertTrue($monitors[0]->primary);
        self::assertSame(2560.0, $monitors[1]->bounds->left);
        self::assertFalse($monitors[1]->primary);
    }

    #[Test]
    public function testHideAndFocusReachTheBridge(): void
    {
        unset($GLOBALS['DRIFT_FAKE_X11_HIDE'], $GLOBALS['DRIFT_FAKE_X11_FOCUS']);
        $host = new X11WindowHost();

        $host->hide(5);
        $host->focus(5);

        self::assertSame([5], $GLOBALS['DRIFT_FAKE_X11_HIDE'] ?? []);
        self::assertSame([5], $GLOBALS['DRIFT_FAKE_X11_FOCUS'] ?? []);
    }

    #[Test]
    public function testFullscreenAndTopmostRoundTripThroughFakeBridge(): void
    {
        $host = new X11WindowHost();
        self::assertFalse($host->isFullscreen(5));
        $host->setFullscreen(5, true);
        self::assertTrue($host->isFullscreen(5));
        $host->setAlwaysOnTop(5, true);
        self::assertTrue($GLOBALS['DRIFT_FAKE_X11_TOPMOST'][5]);
        $host->setFullscreen(5, false);
        self::assertFalse($host->isFullscreen(5));
        self::assertTrue($GLOBALS['DRIFT_FAKE_X11_TOPMOST'][5]);
    }

    #[Test]
    public function testPlatformWiresInstanceLock(): void
    {
        $platform = new X11Platform();
        self::assertNull($platform->instanceLock('app'));

        $dir = sys_get_temp_dir() . '/drift-x11-lock-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700, true);
        $GLOBALS['DRIFT_FAKE_X11_CONFIG_DIR'] = $dir;
        try {
            $lock = $platform->instanceLock('linux-app');
            self::assertNotNull($lock);
            self::assertTrue($lock->isPrimary());
            self::assertFileExists($dir . '/linux-app/instance.lock');
            $lock->release();
        } finally {
            $GLOBALS['DRIFT_FAKE_X11_CONFIG_DIR'] = '';
            @unlink($dir . '/linux-app/instance.lock');
            @rmdir($dir . '/linux-app');
            @rmdir($dir);
        }
    }

    #[Test]
    public function testBridgeKeepsNewCapabilityEntryPoints(): void
    {
        $root = dirname(__DIR__, 3);
        $cc = (string) file_get_contents($root . '/cpp-src/x11/drift_x11.cc');

        self::assertStringContainsString('XRRGetMonitors', $cc);
        self::assertStringContainsString('libXrandr.so.2', $cc);
        self::assertStringContainsString('XineramaQueryScreens', $cc);
        self::assertStringContainsString('php_drift_x11_monitors', $cc);
        self::assertStringContainsString('php_drift_x11_instance_activate', $cc);
        self::assertStringContainsString('_NET_ACTIVE_WINDOW', $cc);
        self::assertStringContainsString('_NET_CLIENT_LIST', $cc);
        // EWMH 要求客户端自设：不写 ⇒ 上面两条按 pid 认窗的路都恒找不到主实例。
        self::assertStringContainsString('_NET_WM_PID', $cc);
        self::assertStringContainsString('XdndAware', $cc);
        self::assertStringContainsString('XConvertSelection', $cc);
        self::assertStringContainsString('text/uri-list', $cc);
        self::assertStringContainsString('files-dropped', $cc);

        // XdndEnter 的 data[1] 是「版本 + bit0 = 有类型列表」标志，不是属性 Atom 名；
        // >3 种类型时须读源窗口的 XdndTypeList 属性（type=XA_ATOM），否则 text/uri-list
        // 排在前三种之后会被误判拒收（A266）。
        self::assertStringContainsString('"XdndTypeList"', $cc);
        $enterAt = strpos($cc, 'static bool xdndOffersUriList(');
        $enterEnd = strpos($cc, 'static void handleXdndClientMessage(', $enterAt === false ? 0 : $enterAt);
        $enterBody = $enterAt === false || $enterEnd === false
            ? ''
            : substr($cc, $enterAt, $enterEnd - $enterAt);
        self::assertStringContainsString('ev.client.data[1] & 1', $enterBody);
        self::assertStringContainsString('atoms.typeList, XA_ATOM_TYPE', $enterBody);
        self::assertStringNotContainsString('0x00ffffff', $enterBody);

        // wait() 必须把壳内消化掉的 noop 事件吞掉，并用统一截止时刻兜住超时。
        $waitAt = strpos($cc, 'Array php_drift_x11_wait(');
        $waitBody = $waitAt === false ? '' : substr($cc, $waitAt, 8000);
        self::assertStringContainsString('if (isNoopEvent(evt))', $waitBody);
        self::assertStringContainsString('deadlineMs', $waitBody);
    }

    #[Test]
    public function testXimCompositionAndKeyEventLayout(): void
    {
        $root = dirname(__DIR__, 3);
        $cc = (string) file_get_contents($root . '/cpp-src/x11/drift_x11.cc');

        // 组字键归输入法、提交串经 XIM 读回；不修 locale，XOpenIM 在 PHP 进程里恒 null。
        self::assertStringContainsString('XFilterEvent', $cc);
        self::assertStringContainsString('Xutf8LookupString', $cc);
        self::assertStringContainsString('XUnsetICFocus', $cc);
        self::assertStringContainsString('XSetLocaleModifiers', $cc);
        self::assertStringContainsString('setlocale(LC_CTYPE, "")', $cc);
        self::assertStringContainsString('g_pendingText', $cc);

        // 真实 XKeyEvent / XButtonEvent / XMotionEvent 有 root、XConfigureEvent 有 event；
        // 少写一个 Window 字段 ⇒ 后续字段整体错位 8 字节。
        self::assertStringContainsString('Window window, root, subwindow;', $cc);
        self::assertStringContainsString('Window event, window;', $cc);

        // 探针按真实偏移写合成事件，否则两边同错会掩盖桥的字段错位。
        $probe = (string) file_get_contents($root . '/probes/linux_x11/send_input.py');
        self::assertStringContainsString('buf, 80, 0', $probe);
        self::assertStringContainsString('buf, 84, code', $probe);
        self::assertStringContainsString('buf, 84, n', $probe);
    }
}
