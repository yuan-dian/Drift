<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\App;

use Drift\App\Application;
use Drift\App\EventLoop;
use Drift\App\FrameClock;
use Drift\Dev\Smoke\App\EchoApplication;
use Drift\Dev\Smoke\App\SpinnerApplication;
use Drift\Dev\Smoke\Frame\SurfaceProbe;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Errors;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Platform\Win32\Win32Platform;

/**
 * 动态刷新率：帧时钟周期、卡顿阈值、预算与每窗到期门控。
 */
final class RefreshRateTest extends SmokeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Errors::reset();
        winLoopReset();
    }

    public function testClockFollowsRefreshRateWithFallback(): void
    {
        [$platform, $app] = self::mountSpinner();
        $clock = new FrameClock();

        foreach ([120.0 => 1000.0 / 120.0, 144.0 => 1000.0 / 144.0, 30.0 => 1000.0 / 30.0] as $hz => $period) {
            $clock->setRefreshRate($hz);
            $wait = $clock->nextWaitMs($app, 0.0);
            check(
                '刷新率 · ' . $hz . 'Hz ⇒ 周期 ' . $period . 'ms',
                \abs($wait - $period) < 1e-9,
                'wait=' . $wait,
            );
        }

        foreach ([null, 0.0, -60.0, \NAN, \INF, 0.5, 2000.0] as $bad) {
            $clock->setRefreshRate($bad);
            check(
                '刷新率 · 非法值回退 60Hz：' . \var_export($bad, true),
                $clock->nextWaitMs($app, 0.0) === (float) FrameClock::FRAME_MS,
                'wait=' . $clock->nextWaitMs($app, 0.0),
            );
        }

        $this->flushChecks();
    }

    public function testPhaseResetsOnRateChangeAndDueFollowsPeriod(): void
    {
        [$platform, $app] = self::mountSpinner();
        $clock = new FrameClock();
        $period = 1000.0 / 120.0;
        $clock->setRefreshRate(120.0);

        check('到期 · 未到帧点不算到期', !$clock->shouldAdvance($app, 0.0), 'due=1');
        check(
            '到期 · 首次等待 = 周期',
            \abs($clock->nextWaitMs($app, 0.0) - $period) < 1e-9,
            'wait=' . $clock->nextWaitMs($app, 0.0),
        );
        check(
            '到期 · 到点判定',
            !$clock->shouldAdvance($app, $period - 0.001) && $clock->shouldAdvance($app, $period),
            'due',
        );

        // 同值刷新不重置相位：半帧后问仍剩半帧。
        $clock->setRefreshRate(120.0);
        check(
            '周期 · 同值刷新不重置相位',
            \abs($clock->nextWaitMs($app, $period / 2.0) - $period / 2.0) < 1e-9,
            'wait=' . $clock->nextWaitMs($app, $period / 2.0),
        );

        // 切周期后下一帧按新周期完整起算，不挤旧相位的残余。
        $clock->setRefreshRate(60.0);
        check(
            '周期 · 换刷新率后重新起算',
            $clock->nextWaitMs($app, $period / 2.0) === (float) FrameClock::FRAME_MS,
            'wait=' . $clock->nextWaitMs($app, $period / 2.0),
        );

        $this->flushChecks();
    }

    public function testStallThresholdAndBudgetScaleWithPeriod(): void
    {
        [$platform, $app] = self::mountSpinner();
        $c = BoxConstraints::tight(new Size(320.0, 240.0));
        $clock = new FrameClock();
        $clock->setRefreshRate(120.0);

        $clock->nextWaitMs($app, 0.0);
        $clock->advance($app, 1000.0, $c);
        $clock->nextWaitMs($app, 1000.0);
        $clock->advance($app, 1030.0, $c);
        check(
            '卡顿阈值 · 120Hz 下 30ms < 4 帧(33.3ms) ⇒ 不报',
            $clock->stallCount() === 0,
            'stalls=' . $clock->stallCount(),
        );

        $clock->nextWaitMs($app, 1030.0);
        $clock->advance($app, 1070.0, $c);
        check(
            '卡顿阈值 · 120Hz 下 40ms > 4 帧 ⇒ 报',
            $clock->stallCount() === 1,
            'stalls=' . $clock->stallCount(),
        );

        $budgetApp = self::mountSpinner()[1];
        $budgetClock = new FrameClock();
        $budgetClock->setRefreshRate(120.0);
        $budgetClock->nextWaitMs($budgetApp, 0.0);
        $budgetClock->advance($budgetApp, 16.0, $c);
        for ($i = 0; $i < Application::OVER_BUDGET_FRAMES; $i++) {
            $budgetApp->noteFrameCost(9.0);
        }
        check(
            '预算 · 120Hz 下 9ms 连续超 8.3ms 预算 ⇒ overBudget',
            $budgetApp->frameStats()->overBudget,
            'over=' . ($budgetApp->frameStats()->overBudget ? '1' : '0'),
        );

        $modalApp = self::mountSpinner()[1];
        $modalClock = new FrameClock();
        $modalClock->nextWaitMs($modalApp, 0.0);
        $modalClock->advance($modalApp, 1000.0, $c);
        $modalClock->noteSuspended(80.0);
        $modalClock->nextWaitMs($modalApp, 1000.0);
        $modalClock->advance($modalApp, 1080.0, $c);
        check(
            '模态 · 未跑帧轮次记下的挂起时长在下次渲染扣除',
            $modalClock->stallCount() === 0,
            'stalls=' . $modalClock->stallCount(),
        );

        $this->flushChecks();
    }

    public function testEventLoopWaitsAtWindowRefreshPeriod(): void
    {
        $GLOBALS['DRIFT_SMOKE_REFRESH_RATE'] = 120.0;
        $GLOBALS['DRIFT_SMOKE_WAIT_ADVANCE'] = true;
        [$platform, $app, $handle] = self::mountLoopSpinner();

        winPumpScript([['type' => 'timeout'], ['type' => 'quit']]);
        $frames = $app->frameStats()->frames;
        EventLoop::run($platform, [$handle => $app]);

        $waits = \array_map(static fn (float $ms): float => $ms, winWaitCalls());
        check(
            '主循环 · 120Hz 等待周期 8.33ms',
            $waits !== [] && \abs($waits[0] - 1000.0 / 120.0) < 1e-6,
            \json_encode($waits),
        );
        check(
            '主循环 · 到期帧照常渲染',
            $app->frameStats()->frames === $frames + 1,
            'frames+' . ($app->frameStats()->frames - $frames),
        );

        $this->flushChecks();
    }

    public function testEarlyTimerWakePumpsWithoutPainting(): void
    {
        $GLOBALS['DRIFT_SMOKE_WAIT_ADVANCE'] = true;
        [$platform, $app, $handle] = self::mountLoopSpinner();
        $fired = 0;
        $app->after(5, static function () use (&$fired): void {
            ++$fired;
        });

        winPumpScript([['type' => 'timeout'], ['type' => 'timeout'], ['type' => 'quit']]);
        $frames = $app->frameStats()->frames;
        EventLoop::run($platform, [$handle => $app]);

        $waits = \array_map(static fn (float $ms): float => $ms, winWaitCalls());
        check('早醒 · 定时器按 5ms 触发', $fired === 1, 'fired=' . $fired);
        check(
            '早醒 · 定时器先醒不等于动画帧到期：只画到点那一帧',
            $app->frameStats()->frames === $frames + 1,
            'frames+' . ($app->frameStats()->frames - $frames) . ' waits=' . \json_encode($waits),
        );
        check(
            '早醒 · 首轮等 5ms，次轮补足到帧点的 11.67ms',
            \abs($waits[0] - 5.0) < 1e-6 && \abs($waits[1] - (FrameClock::FRAME_MS - 5.0)) < 1e-6,
            \json_encode($waits),
        );

        $this->flushChecks();
    }

    public function testMixedRefreshWindowsRenderIndependently(): void
    {
        $GLOBALS['DRIFT_SMOKE_WAIT_ADVANCE'] = true;
        $platform = new Win32Platform();
        $window = $platform->window();
        $fastHandle = $window->createWindow('高刷', 640, 480);
        $slowHandle = $window->createWindow('低刷', 320, 200);
        $GLOBALS['DRIFT_SMOKE_REFRESH_RATES'] = [$fastHandle => 144.0, $slowHandle => 60.0];

        $fast = new SpinnerApplication();
        $slow = new SpinnerApplication();
        $fast->attach(new SurfaceProbe(), BoxConstraints::tight(new Size(320.0, 240.0)));
        $slow->attach(new SurfaceProbe(), BoxConstraints::tight(new Size(160.0, 120.0)));
        $fastFrames = $fast->frameStats()->frames;
        $slowFrames = $slow->frameStats()->frames;

        winPumpScript([['type' => 'timeout'], ['type' => 'timeout'], ['type' => 'timeout'], ['type' => 'quit']]);
        EventLoop::run($platform, [$fastHandle => $fast, $slowHandle => $slow]);

        $waits = \array_map(static fn (float $ms): float => $ms, winWaitCalls());
        check(
            '混合刷新 · 144Hz 窗到期两次，60Hz 窗只到点才画一次',
            $fast->frameStats()->frames === $fastFrames + 2 && $slow->frameStats()->frames === $slowFrames + 1,
            'fast+' . ($fast->frameStats()->frames - $fastFrames)
                . ' slow+' . ($slow->frameStats()->frames - $slowFrames)
                . ' waits=' . \json_encode($waits),
        );
        check(
            '混合刷新 · 等待取最急窗口的剩余时间',
            \count($waits) >= 3
                && \abs($waits[0] - 1000.0 / 144.0) < 1e-6
                && \abs($waits[1] - 1000.0 / 144.0) < 1e-6
                && \abs($waits[2] - (FrameClock::FRAME_MS - 2.0 * 1000.0 / 144.0)) < 1e-6,
            \json_encode($waits),
        );

        $this->flushChecks();
    }

    public function testTimerWakeWithoutPendingFrameOnlyPumps(): void
    {
        $GLOBALS['DRIFT_SMOKE_WAIT_ADVANCE'] = true;
        [$platform, $app, $handle] = self::mountLoopEcho();
        $fired = 0;
        $app->after(50, static function () use (&$fired): void {
            ++$fired;
        });
        // 一轮节奏帧（消化后无后续欠账），再挂一个更晚的定时器。
        $app->pipeline()->scheduleNextFrame();
        $frames = $app->frameStats()->frames;

        winPumpScript([['type' => 'timeout'], ['type' => 'timeout'], ['type' => 'quit']]);
        EventLoop::run($platform, [$handle => $app]);

        $waits = \array_map(static fn (float $ms): float => $ms, winWaitCalls());
        check('无欠账 · 定时器到点仍被泵消费', $fired === 1, 'fired=' . $fired);
        check(
            '无欠账 · 节奏帧结束后定时器唤醒不跑空帧',
            $app->frameStats()->frames === $frames + 1,
            'frames+' . ($app->frameStats()->frames - $frames) . ' waits=' . \json_encode($waits),
        );

        $this->flushChecks();
    }

    public function testStateChangeInPumpRendersImmediately(): void
    {
        $GLOBALS['DRIFT_SMOKE_WAIT_ADVANCE'] = true;
        [$platform, $app, $handle] = self::mountLoopEcho();
        $fired = 0;
        $app->after(5, static function () use (&$fired, $app): void {
            ++$fired;
            $app->pipeline()->scheduleFrame();
        });
        $frames = $app->frameStats()->frames;

        winPumpScript([['type' => 'timeout'], ['type' => 'timeout'], ['type' => 'quit']]);
        EventLoop::run($platform, [$handle => $app]);

        $waits = \array_map(static fn (float $ms): float => $ms, winWaitCalls());
        check('泵内标脏 · 定时器先被泵消费', $fired === 1, 'fired=' . $fired);
        check(
            '泵内标脏 · 急账下一轮立即出帧（不等帧周期）',
            $app->frameStats()->frames === $frames + 1,
            'frames+' . ($app->frameStats()->frames - $frames) . ' waits=' . \json_encode($waits),
        );
        check(
            '泵内标脏 · 等待先 5ms 到定时器，再 0ms 立即出帧',
            \count($waits) >= 2 && \abs($waits[0] - 5.0) < 1e-6 && $waits[1] === 0.0,
            \json_encode($waits),
        );

        $this->flushChecks();
    }

    /** @return array{0: Win32Platform, 1: Application} */
    private static function mountSpinner(): array
    {
        $platform = new Win32Platform();
        $app = new SpinnerApplication();
        $app->attach(new SurfaceProbe(), BoxConstraints::tight(new Size(320.0, 240.0)));

        return [$platform, $app];
    }

    /** @return array{0: Win32Platform, 1: Application, 2: int} */
    private static function mountLoopEcho(): array
    {
        $platform = new Win32Platform();
        $handle = $platform->window()->createWindow('无欠账', 640, 480);
        $app = new EchoApplication();
        $app->attach(new SurfaceProbe(), BoxConstraints::tight(new Size(320.0, 240.0)));

        return [$platform, $app, $handle];
    }

    /** @return array{0: Win32Platform, 1: Application, 2: int} */
    private static function mountLoopSpinner(): array
    {
        $platform = new Win32Platform();
        $handle = $platform->window()->createWindow('刷新率', 640, 480);
        $app = new SpinnerApplication();
        $app->attach(new SurfaceProbe(), BoxConstraints::tight(new Size(320.0, 240.0)));

        return [$platform, $app, $handle];
    }
}
