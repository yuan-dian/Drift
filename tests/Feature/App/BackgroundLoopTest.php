<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\App;

use Drift\App\ActivationPayload;
use Drift\App\AppScope;
use Drift\App\Application;
use Drift\App\CancelSupport;
use Drift\App\Completion;
use Drift\App\EventLoop;
use Drift\App\FrameClock;
use Drift\App\Job;
use Drift\App\SingleInstance;
use Drift\App\TaskHost;
use Drift\App\WindowSet;
use Drift\Async\Future;
use Drift\Commands\CommandArg;
use Drift\Commands\CommandHandler;
use Drift\Dev\Smoke\App\CloseGuardApplication;
use Drift\Dev\Smoke\Frame\SurfaceProbe;
use Drift\Dev\Tests\Support\HeadlessInstanceLock;
use Drift\Dev\Tests\Support\HeadlessPlatform;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Input\TrayActivation;
use Drift\Input\TrayMenuItemActivatedEvent;
use Drift\Platform\WakeReason;
use Drift\Platform\Win32\Win32Platform;
use Drift\Rendering\RenderBackend;
use Drift\Widget\Text;
use Drift\Widget\Widget;

/**
 * 零窗口后台循环：`EventLoop` 没有窗口也能跑（`WindowSet::background()` + 应用级队列 0）。
 *
 * ## 钉什么
 *
 * | 契约 | 漏掉的后果（不报错） |
 * |---|---|
 * | 无窗口无后台 ⇒ 立即返回 | Win32 `waitEvents(-1)` 永远阻塞，进程挂死 |
 * | 后台应用跑 `tickBackground()` | `after()` 定时器 / 任务完成永远不触发 |
 * | 应用级事件走 `input(0)` | 托盘点击落到已销毁的主窗队列，后台应用收不到 |
 * | 最后一窗关闭后循环仍活 | 托盘应用关窗即退，图标成僵尸 |
 * | `quit()` 退出循环 | 托盘菜单"退出"点了没反应（进程退不出去） |
 * | 单实例激活载荷交给后台应用 | 零窗口时第二实例的打开文件请求石沉大海 |
 */
final class BackgroundLoopTest extends SmokeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        winLoopReset();
        HeadlessInstanceLock::reset();
        SingleInstance::release();
    }

    protected function tearDown(): void
    {
        SingleInstance::release();
        HeadlessInstanceLock::reset();
        parent::tearDown();
    }

    public function testZeroWindowLoopRunsTimersAndStopsOnQuit(): void
    {
        $platform = new Win32Platform();
        $bg = new BackgroundProbeApplication();
        $bg->attachBackground($platform->now());

        $fired = 0;
        $bg->after(0, static function () use (&$fired, $bg): void {
            ++$fired;
            $bg->quit();
        });

        winPumpScript([['type' => 'timeout']]);
        EventLoop::run($platform, [], $bg);

        check('零窗口后台 · after() 定时器在后台 tick 里触发', $fired === 1, "fired={$fired}");
        check(
            '零窗口后台 · 有定时器待触发 ⇒ 等待层给 0ms（不是无限等）',
            winWaitCalls() === [0.0],
            \json_encode(winWaitCalls()),
        );
    }

    public function testEmptyMembersExitWithoutWaiting(): void
    {
        $platform = new Win32Platform();
        winPumpScript([['type' => 'quit']]);

        EventLoop::run($platform, []);

        check(
            '零窗口后台 · 无窗口且无后台成员 ⇒ 立即返回（不进 wait、脚本没被消费）',
            winPumpRemaining() === 1 && winWaitCalls() === [],
            'remaining=' . winPumpRemaining() . ' waits=' . \json_encode(winWaitCalls()),
        );
    }

    public function testWindowSetWithNoWindowsOrBackgroundReturnsImmediately(): void
    {
        $platform = new Win32Platform(RenderBackend::Soft);
        $set = WindowSet::at($platform, '', 'bg-empty');
        winPumpScript([['type' => 'quit']]);

        $set->run();

        check(
            'WindowSet · 零窗口且无后台应用 ⇒ run() 立即返回（不挂死在 wait）',
            winPumpRemaining() === 1 && winWaitCalls() === [],
            'remaining=' . winPumpRemaining() . ' waits=' . \json_encode(winWaitCalls()),
        );
    }

    public function testBackgroundReceivesAppLevelTrayEventsWithoutWindow(): void
    {
        $platform = new Win32Platform();
        $bg = new BackgroundProbeApplication();
        $bg->attachBackground($platform->now());

        winPumpScript([
            ['type' => 'tray', 'action' => 'context'],
            ['type' => 'quit'],
        ]);
        EventLoop::run($platform, [], $bg);

        check(
            '零窗口后台 · 托盘激活经应用级队列（无 hwnd）到达 onTrayActivated',
            $bg->tray === [TrayActivation::Context],
            \json_encode($bg->tray),
        );
        check('零窗口后台 · 应用级队列已抽干', $platform->input(0)->poll() === null);
    }

    public function testBackgroundReceivesTrayEventThroughWindowSet(): void
    {
        $platform = new Win32Platform(RenderBackend::Soft);
        $set = WindowSet::at($platform, '', 'bg-tray');
        $bg = new QuitOnTrayApplication();
        $set->background($bg);

        winPumpScript([['type' => 'tray', 'action' => 'click']]);
        $set->run();

        check(
            'WindowSet · background() 登记零窗口后台应用；托盘点击到达钩子后 quit() 退出',
            $bg->tray === [TrayActivation::Click],
            \json_encode($bg->tray),
        );
    }

    public function testLastWindowCloseKeepsBackgroundAlive(): void
    {
        $platform = new Win32Platform();
        $handle = $platform->window()->createWindow('主窗', 320, 200);
        $windowApp = new CloseGuardApplication(allow: true);
        $windowApp->attach(new SurfaceProbe(), BoxConstraints::tight(new Size(160.0, 120.0)));
        $framesBefore = $windowApp->frameStats()->frames;

        $bg = new BackgroundProbeApplication();
        $bg->attachBackground($platform->now());

        winPumpScript([
            ['type' => 'close-requested', 'hwnd' => $handle],
            ['type' => 'tray', 'action' => 'click'],
            ['type' => 'quit'],
        ]);
        EventLoop::run($platform, [$handle => $windowApp], $bg);

        check(
            '零窗口后台 · 最后一窗关闭后循环仍活着（后台收到后续托盘事件）',
            $bg->tray === [TrayActivation::Click],
            \json_encode($bg->tray),
        );
        check(
            '零窗口后台 · 关掉的窗口已 willDestroy（管线关闭）且不再跑帧',
            $windowApp->pipeline()->isClosed() && $windowApp->frameStats()->frames === $framesBefore,
            'closed=' . var_export($windowApp->pipeline()->isClosed(), true)
                . ' frames=' . $windowApp->frameStats()->frames,
        );
    }

    public function testAppLevelTrayEventFallsBackToFirstWindowApplication(): void
    {
        $platform = new Win32Platform();
        $handle = $platform->window()->createWindow('主窗', 320, 200);
        $app = new BackgroundProbeApplication();
        $app->attach(new SurfaceProbe(), BoxConstraints::tight(new Size(160.0, 120.0)));

        winPumpScript([
            ['type' => 'tray', 'action' => 'click'],
            ['type' => 'quit'],
        ]);
        EventLoop::run($platform, [$handle => $app]);

        check(
            '应用级队列 · 无后台应用 ⇒ 交首个窗口应用（原单窗行为不变）',
            $app->tray === [TrayActivation::Click],
            \json_encode($app->tray),
        );
        check(
            '应用级队列 · 托盘事件不再塞进窗口队列（队列键 0 独立）',
            $platform->input($handle)->poll() === null && $platform->input(0)->poll() === null,
        );
    }

    public function testBackgroundPumpsTaskCompletion(): void
    {
        $host = new OneShotBackgroundTaskHost();
        $scope = AppScope::make()->setTaskHost($host);
        $platform = new Win32Platform();
        $bg = new BackgroundProbeApplication([], $scope);
        $bg->attachBackground($platform->now());

        $got = null;
        $future = $bg->submit(new BackgroundPingJob());
        $future->then(static function (mixed $value) use (&$got, $bg): void {
            $got = $value;
            $bg->quit();
        });

        winPumpScript([['type' => 'timeout']]);
        EventLoop::run($platform, [], $bg);

        check('零窗口后台 · 后台任务完成在后台 tick 结算', $got === 'pong', var_export($got, true));
        $waits = winWaitCalls();
        check(
            '零窗口后台 · 只能轮询的后端在途 ⇒ 等待层按帧节奏（FRAME_MS）',
            \count($waits) === 1 && \abs($waits[0] - FrameClock::FRAME_MS) < 1e-9,
            \json_encode($waits),
        );
    }

    public function testBackgroundRegistersCommandsAndTrayMenu(): void
    {
        $menuHits = 0;
        $scope = AppScope::make()->setTrayMenuHandlers([
            7 => static function () use (&$menuHits): void {
                ++$menuHits;
            },
        ]);
        $bg = new CommandBackgroundApplication([], $scope);
        $bg->attachBackground(0.0);

        check(
            '零窗口后台 · attachBackground 注册 commands()（无树也能 dispatch）',
            $bg->dispatch('bg.ping') === true && $bg->ping->hits === 1,
            'hits=' . $bg->ping->hits,
        );
        check(
            '零窗口后台 · 托盘菜单回调走 scope 表（无 root 也生效）',
            $bg->handleSystemEvent(new TrayMenuItemActivatedEvent(7)) === true && $menuHits === 1,
            'menuHits=' . $menuHits,
        );
    }

    public function testSingleInstanceActivationReachesBackgroundAppWithoutWindows(): void
    {
        $dir = \sys_get_temp_dir() . '/drift-bgloop-' . \bin2hex(\random_bytes(4));
        \mkdir($dir, 0700, true);
        try {
            $platform = (new HeadlessPlatform())->withConfigDir($dir);
            check('单实例 · 主实例起得来', SingleInstance::claim($platform, 'bgloop') === true);

            $secondary = (new HeadlessPlatform())->withConfigDir($dir);
            $payload = ActivationPayload::of(['/tmp/doc.txt'], '/work', 'tok');
            check('单实例 · 第二实例被拒', SingleInstance::claim($secondary, 'bgloop', $payload) === false);

            $bg = new BackgroundProbeApplication();
            $bg->attachBackground($platform->now());
            $platform->waitScript(WakeReason::Message);
            EventLoop::run($platform, [], $bg);

            $first = $bg->activations[0] ?? null;
            check(
                '零窗口后台 · 单实例激活载荷交给后台应用 onActivation（无窗口也收得到）',
                \count($bg->activations) === 1 && $first !== null
                    && $first->args === ['/tmp/doc.txt'] && $first->cwd === '/work' && $first->token === 'tok',
                $first === null ? 'null' : \json_encode($first->toArray(), \JSON_UNESCAPED_UNICODE),
            );
        } finally {
            @\unlink($dir . '/bgloop/activation.json');
            @\rmdir($dir . '/bgloop');
            @\rmdir($dir);
        }
    }

    public function testQuitBeforeRunTakesEffectOnceAndResets(): void
    {
        $platform = new Win32Platform();
        $bg = new BackgroundProbeApplication();
        $bg->attachBackground($platform->now());

        $bg->quit();
        winPumpScript([['type' => 'quit']]);
        EventLoop::run($platform, [], $bg);
        check(
            '退出收尾 · EventLoop 直接调用时后台应用也 willDestroy（管线关闭）',
            $bg->pipeline()->isClosed(),
            'closed=' . var_export($bg->pipeline()->isClosed(), true),
        );
        check(
            '退出请求 · run() 前 quit() 首轮即退（不进 wait）',
            winWaitCalls() === [] && winPumpRemaining() === 1,
            'waits=' . \json_encode(winWaitCalls()) . ' remaining=' . winPumpRemaining(),
        );

        EventLoop::run($platform, [], $bg);
        check(
            '退出请求 · 上一轮 quit() 不残留（下一轮照常进循环消费脚本退出）',
            winPumpRemaining() === 0,
            'remaining=' . winPumpRemaining() . ' waits=' . \json_encode(winWaitCalls()),
        );
    }

    public function testPlatformShellsWakeInsteadOfAutoQuitOnLastWindow(): void
    {
        $root = \dirname(__DIR__, 3);
        $win32 = (string) \file_get_contents($root . '/cpp-src/win32/drift_win32.cc');
        $wakeHeader = (string) \file_get_contents($root . '/cpp-src/win32/io_wake.h');
        $ioWake = (string) \file_get_contents($root . '/cpp-src/win32/io_wake.cc');
        $macos = (string) \file_get_contents($root . '/cpp-src/macos/drift_macos.mm');

        check(
            '壳 · Win32 关最后一窗只叫醒循环，不再 PostQuitMessage(0)',
            !\str_contains($win32, 'PostQuitMessage(0)') && \str_contains($win32, 'drift::win32::requestWake()'),
        );
        check(
            '壳 · Win32 托盘事件无窗口归属 + 唤醒支持线程消息',
            \str_contains($win32, 'event.hwnd = NULL;')
                && \str_contains($win32, 'PostThreadMessageW(GetCurrentThreadId(), kMsgWake'),
        );
        check(
            '壳 · io_wake 暴露 requestWake（UI 线程置位）',
            \str_contains($wakeHeader, 'void requestWake();') && \str_contains($ioWake, 'void requestWake()'),
        );
        check(
            '壳 · macOS 关窗推 wake 不再置 g_quit；零窗口 wait 前 ensureApp',
            !\str_contains($macos, 'g_quit')
                && \str_contains($macos, 'out.type = "wake";')
                && \preg_match('/Array php_drift_macos_wait[^{]*\{[^}]*ensureApp\(\);/s', $macos) === 1,
        );
    }
}

/** 记下托盘动作 / 激活载荷的后台夹具（无窗口；`buildRoot()` 不会被调） */
class BackgroundProbeApplication extends Application
{
    /** @var list<TrayActivation> */
    public array $tray = [];

    /** @var list<ActivationPayload> */
    public array $activations = [];

    public function buildRoot(): Widget
    {
        return Text::make('background');
    }

    protected function onTrayActivated(TrayActivation $action): void
    {
        $this->tray[] = $action;
    }

    protected function onActivation(ActivationPayload $payload): void
    {
        $this->activations[] = $payload;
    }
}

/** 托盘点击后自行 quit（`WindowSet::run()` 的退出口） */
final class QuitOnTrayApplication extends BackgroundProbeApplication
{
    protected function onTrayActivated(TrayActivation $action): void
    {
        parent::onTrayActivated($action);
        $this->quit();
    }
}

/** 声明一条 `bg.ping` 命令的后台夹具 */
final class CommandBackgroundApplication extends BackgroundProbeApplication
{
    public BackgroundPingHandler $ping;

    public function __construct(iterable $handlers = [], ?AppScope $scope = null)
    {
        $this->ping = new BackgroundPingHandler();
        parent::__construct($handlers, $scope);
    }

    public function commands(): iterable
    {
        return ['bg.ping' => $this->ping];
    }
}

/** 具名命令处理器（`CommandHandler` 不收闭包） */
final class BackgroundPingHandler implements CommandHandler
{
    public int $hits = 0;

    public function handle(string $name, CommandArg $arg): bool
    {
        ++$this->hits;

        return true;
    }
}

/** 只跑一次的假任务（`run()` 不会被调：结果由 host 给） */
final class BackgroundPingJob implements Job
{
    public function run(): mixed
    {
        return 'pong';
    }
}

/** 交付一条 `Completion` 的 `TaskHost` 替身（`needsPolling=true` ⇒ 后台等待按帧节奏） */
final class OneShotBackgroundTaskHost implements TaskHost
{
    public ?Future $future = null;

    private bool $delivered = false;

    public function submit(Job $job): Future
    {
        return $this->future = Future::pending();
    }

    public function cancelSupport(): CancelSupport
    {
        return CancelSupport::AlreadyDone;
    }

    public function pending(): int
    {
        return $this->delivered ? 0 : 1;
    }

    public function needsPolling(): bool
    {
        return true;
    }

    public function drain(callable $onEach, ?int $budgetMs = null): void
    {
        if ($this->delivered || $this->future === null) {
            return;
        }
        $this->delivered = true;
        $onEach(new Completion('pong', null, $this->future));
    }

    public function shutdown(): void
    {
    }
}
