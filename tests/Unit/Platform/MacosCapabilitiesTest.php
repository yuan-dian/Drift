<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Platform;

use Drift\Input\FilesDroppedEvent;
use Drift\Platform\Macos\MacosAppearance;
use Drift\Platform\Macos\MacosDialog;
use Drift\Platform\Macos\MacosNotifier;
use Drift\Platform\Macos\MacosPlatform;
use Drift\Platform\Macos\MacosScreen;
use Drift\Platform\Macos\MacosWindowHost;
use Drift\Platform\WakeReason;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * macOS 补齐的 Shell 能力：全屏 / 置顶 / 显示器 / 拖放 / 对话框 / 通知。
 *
 * ★ 只验翻译层与端口接线（AppKit 真机效果由 `probes/macos_apple` 守）；
 *   所有桥函数走 `tools/fakes/macos.php`。
 */
final class MacosCapabilitiesTest extends TestCase
{
    protected function setUp(): void
    {
        if (!function_exists('macosFakeReset')) {
            require_once dirname(__DIR__, 3) . '/tools/fakes/macos.php';
        }
        macosFakeReset();
    }

    protected function tearDown(): void
    {
        macosFakeReset();
    }

    #[Test]
    public function testHideAndFocusReachTheBridge(): void
    {
        unset($GLOBALS['DRIFT_FAKE_MACOS_HIDE'], $GLOBALS['DRIFT_FAKE_MACOS_FOCUS']);
        $host = new MacosWindowHost();

        $host->hide(7);
        $host->focus(7);

        self::assertSame([7], $GLOBALS['DRIFT_FAKE_MACOS_HIDE'] ?? []);
        self::assertSame([7], $GLOBALS['DRIFT_FAKE_MACOS_FOCUS'] ?? []);
    }

    #[Test]
    public function testFullscreenAndTopmostAreIndependent(): void
    {
        $host = new MacosWindowHost();

        self::assertFalse($host->isFullscreen(7));
        $host->setFullscreen(7, true);
        self::assertTrue($host->isFullscreen(7));
        self::assertTrue($GLOBALS['DRIFT_FAKE_MACOS_FULLSCREEN'][7]);

        $host->setAlwaysOnTop(7, true);
        self::assertTrue($GLOBALS['DRIFT_FAKE_MACOS_TOPMOST'][7]);

        $host->setFullscreen(7, false);
        self::assertFalse($host->isFullscreen(7));
        self::assertTrue($GLOBALS['DRIFT_FAKE_MACOS_TOPMOST'][7], '退出全屏不关置顶');
    }

    #[Test]
    public function testMonitorsKeepPhysicalPixelsAndScale(): void
    {
        $GLOBALS['DRIFT_FAKE_MACOS_MONITORS'] = [
            ['x' => 0, 'y' => 0, 'w' => 2880, 'h' => 1800,
             'wx' => 0, 'wy' => 50, 'ww' => 2880, 'wh' => 1700,
             'scale' => 2.0, 'primary' => true],
            ['x' => -1920, 'y' => 0, 'w' => 1920, 'h' => 1080,
             'wx' => -1920, 'wy' => 0, 'ww' => 1920, 'wh' => 1080,
             'scale' => 1.0, 'primary' => false],
        ];

        $monitors = (new MacosScreen(new MacosWindowHost(), 1))->monitors();

        self::assertCount(2, $monitors);
        self::assertSame(2880.0, $monitors[0]->bounds->width);
        self::assertSame(1700.0, $monitors[0]->workArea->height);
        self::assertSame(2.0, $monitors[0]->scale);
        self::assertTrue($monitors[0]->primary);
        self::assertSame(-1920.0, $monitors[1]->bounds->left);
        self::assertFalse($monitors[1]->primary);
    }

    #[Test]
    public function testDialogFormatsExtensionsAndTracksModalTime(): void
    {
        $host = new MacosWindowHost();
        $handle = $host->createWindow('测试', 320, 240);
        $dialog = new MacosDialog($host);

        $GLOBALS['DRIFT_FAKE_MACOS_OPEN_FILE'] = '/tmp/report.txt';
        $path = $dialog->openFile('打开', [
            ['文本文件 (*.txt)', '*.txt'],
            ['图片 (*.png;*.jpg)', '*.png;*.jpg'],
        ]);
        self::assertSame('/tmp/report.txt', $path);

        $calls = $GLOBALS['DRIFT_FAKE_MACOS_DIALOG'] ?? [];
        self::assertSame(
            ['open_file', $handle, '打开', "txt\npng\njpg", ''],
            $calls[0] ?? null,
        );

        $GLOBALS['DRIFT_FAKE_MACOS_OPEN_FILES'] = "/tmp/a.txt\n/tmp/b.txt\r\n";
        self::assertSame(['/tmp/a.txt', '/tmp/b.txt'], $dialog->openFiles('多选'));
        $GLOBALS['DRIFT_FAKE_MACOS_OPEN_FILE'] = '';
        self::assertNull($dialog->openFile('取消'));

        $GLOBALS['DRIFT_FAKE_MACOS_SAVE_FILE'] = '/tmp/out.bin';
        self::assertSame('/tmp/out.bin', $dialog->saveFile('保存', 'out.bin', [['All', '*.*']]));

        $GLOBALS['DRIFT_FAKE_MACOS_CONFIRM'] = false;
        // 让假桥在"内层循环"里停 60ms，模态时长记账才有可断的真值（否则恒为 0 也能过）。
        // ★ 断言阈值只取一半：CI 上 usleep(30ms) 实测只计到 27.55ms（定时器粒度/调度），
        //   拿标称值当下界会把实现正确、计时偏短的构建判红。
        $GLOBALS['DRIFT_FAKE_MACOS_DIALOG_SLEEP_MS'] = 60;
        self::assertFalse($dialog->confirm('确认', '继续？'));
        $GLOBALS['DRIFT_FAKE_MACOS_DIALOG_SLEEP_MS'] = 0;
        $dialog->alert('提示', '内容');

        self::assertSame(['ok' => 'OK', 'yes' => 'Yes', 'no' => 'No'], MacosDialog::systemButtonLabels());
        $calls = $GLOBALS['DRIFT_FAKE_MACOS_DIALOG'] ?? [];
        self::assertSame(['confirm', $handle, '确认', '继续？', 'Yes', 'No'], $calls[\count($calls) - 2] ?? null);
        self::assertSame(['alert', $handle, '提示', '内容', 'OK'], $calls[\count($calls) - 1] ?? null);

        // 中文系统：按钮文案跟系统首选语言走，不再写死英文。
        $GLOBALS['DRIFT_FAKE_MACOS_UI_LANGUAGES'] = ['zh-Hans-CN', 'en'];
        $dialog->confirm('确认', '继续？');
        $dialog->alert('提示', '内容');
        $calls = $GLOBALS['DRIFT_FAKE_MACOS_DIALOG'] ?? [];
        self::assertSame(['confirm', $handle, '确认', '继续？', '是', '否'], $calls[\count($calls) - 2] ?? null);
        self::assertSame(['alert', $handle, '提示', '内容', '好'], $calls[\count($calls) - 1] ?? null);

        self::assertGreaterThanOrEqual(30.0, $dialog->consumeModalBlockedMs(), '模态阻塞时长必须真的被记账（60ms 睡眠按一半下界判）');
        self::assertSame(0.0, $dialog->consumeModalBlockedMs(), '读后即清');
    }

    #[Test]
    public function testPlatformWiresDialogNotifierAndInstanceLock(): void
    {
        $platform = new MacosPlatform();
        $dialog = $platform->dialog();
        self::assertInstanceOf(MacosDialog::class, $dialog);
        self::assertSame($dialog, $platform->dialog(), '壳服务懒建后复用');

        $notifier = $platform->notifier();
        self::assertInstanceOf(MacosNotifier::class, $notifier);
        self::assertTrue($notifier->notify('标题', '正文', 'info'));
        self::assertSame([['标题', '正文', 'info']], $GLOBALS['DRIFT_FAKE_MACOS_NOTIFY'] ?? []);
        $GLOBALS['DRIFT_FAKE_MACOS_NOTIFY_OK'] = false;
        self::assertFalse($notifier->notify('t', 'b', 'warning'));

        self::assertNull($platform->instanceLock('app'), '没有 configDir 时返回 null');

        $dir = sys_get_temp_dir() . '/drift-macos-lock-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700, true);
        $GLOBALS['DRIFT_FAKE_MACOS_CONFIG_DIR'] = $dir;
        try {
            $lock = $platform->instanceLock('mac-app');
            self::assertNotNull($lock);
            self::assertTrue($lock->isPrimary());
            self::assertFileExists($dir . '/mac-app/instance.lock');
            $lock->release();
        } finally {
            $GLOBALS['DRIFT_FAKE_MACOS_CONFIG_DIR'] = '';
            @unlink($dir . '/mac-app/instance.lock');
            @rmdir($dir . '/mac-app');
            @rmdir($dir);
        }
    }

    #[Test]
    public function testSystemColorsOnlyUnderHighContrast(): void
    {
        $GLOBALS['DRIFT_FAKE_MACOS_COLORS'] = [
            0 => 0xF2F2F2,
            1 => 0x101010,
            2 => 0xE8E8E8,
            3 => 0x007AFF,
        ];
        $screen = new MacosScreen(new MacosWindowHost(), 1);

        $GLOBALS['DRIFT_FAKE_MACOS_HC'] = false;
        MacosAppearance::invalidate();
        $plain = $screen->appearance();
        self::assertFalse($plain->highContrast);
        self::assertNull($plain->window, '非 HC 不读系统色');

        $GLOBALS['DRIFT_FAKE_MACOS_HC'] = true;
        MacosAppearance::invalidate();
        $hc = $screen->appearance();
        self::assertTrue($hc->highContrast);
        self::assertSame([0xF2, 0xF2, 0xF2], [$hc->window?->r, $hc->window?->g, $hc->window?->b]);
        self::assertSame([0x10, 0x10, 0x10], [$hc->windowText?->r, $hc->windowText?->g, $hc->windowText?->b]);
        self::assertSame(0x00, $hc->hotlight?->r);
        self::assertSame(0x7A, $hc->hotlight?->g);
        self::assertSame(0xFF, $hc->hotlight?->b);

        // 桥返回 -1（未知槽位 / 解析失败）⇒ null，不把纯黑当系统色。
        $GLOBALS['DRIFT_FAKE_MACOS_COLORS'] = [0 => 0xFFFFFF, 3 => -1];
        MacosAppearance::invalidate();
        $partial = $screen->appearance();
        self::assertNotNull($partial->window);
        self::assertNull($partial->windowText);
        self::assertNull($partial->hotlight);
    }

    #[Test]
    public function testFilesDroppedTranslatesPhysicalToLogical(): void
    {
        $platform = new MacosPlatform();
        $handle = $platform->window()->createWindow('拖放', 320, 240);
        $GLOBALS['DRIFT_FAKE_MACOS_DPR'] = 2.0;
        macosFakeEvents([
            ['type' => 'files-dropped', 'hwnd' => $handle, 'paths' => "/a.txt\n/b.txt", 'x' => 300, 'y' => 150],
        ]);

        self::assertSame(WakeReason::Message, $platform->waitEvents(-1.0));
        self::assertSame(1, $platform->pumpEvents());
        $event = $platform->input($handle)->poll();

        self::assertInstanceOf(FilesDroppedEvent::class, $event);
        self::assertSame(['/a.txt', '/b.txt'], $event->paths());
        self::assertSame(150.0, $event->x);
        self::assertSame(75.0, $event->y);
    }
}
