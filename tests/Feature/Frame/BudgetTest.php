<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Frame;

use Drift\App\Application;
use Drift\App\FrameClock;
use Drift\Dev\Smoke\App\RevealApplication;
use Drift\Dev\Smoke\App\SlowFrameApplication;
use Drift\Dev\Tests\Support\Frame;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Input\KeyChord;
use Drift\Input\KeyEvent;

/**
 * 帧预算与 D1 降级（W7 L5-2 / L5-3）。
 *
 * `06` §3：一帧 16.7ms；超了先砍语义推送（D1），layout / paint / present 永不砍。
 * 这一组把 `overBudget` 与它的唯一消费者（D1）一起验 —— 只立标志不消费就是空转分支。
 *
 * ⑭~⑯ 各自独立构造 app（判据是"连续 N 帧"，从 0 起也成立）；
 * ⑰⑱ 共享一个 app 的状态流（⑱ 依赖 ⑰ 跑完 8 帧后的节流周期）。
 */
final class BudgetTest extends SmokeTestCase
{
    // ⑭ 连续 9 帧超预算 ⇒ 还没立（单帧超多半是 GC / 系统抢占）
    public function testNineOverBudgetFramesDoNotTrigger(): void
    {
        $app = Frame::open(new RevealApplication(), 320.0, 200.0);
        for ($i = 0; $i < 9; $i++) {
            $app->app->noteFrameCost(20.0);
        }
        check(
            '帧预算 · 连续 9 帧超预算 ⇒ 还不降级（单帧超不算"真超"）',
            !$app->app->frameStats()->overBudget && $app->app->frameStats()->lastMs === 20.0,
            'over=' . ($app->app->frameStats()->overBudget ? '1' : '0') . ' cost=' . $app->app->frameStats()->lastMs,
        );
        $this->flushChecks();
    }

    // ⑮ 第 10 帧 ⇒ 立起来，且只报一条 DIAGNOSTIC
    public function testTenthFrameTriggersOverBudgetAndReportsOnce(): void
    {
        $app = Frame::open(new RevealApplication(), 320.0, 200.0)->resetErrors();
        for ($i = 0; $i < Application::OVER_BUDGET_FRAMES; $i++) {
            $app->app->noteFrameCost(20.0);
        }
        $diag = $app->diagnostics();
        check(
            '帧预算 · 第 10 帧立 overBudget 并只报一条 DIAGNOSTIC',
            $app->app->frameStats()->overBudget
                && count($diag) === 1
                && str_contains($diag[0], '连续 10 帧超过'),
            'over=' . ($app->app->frameStats()->overBudget ? '1' : '0') . ' diag=' . count($diag),
        );
        $this->flushChecks();
    }

    // ⑯ 一帧回到预算内 ⇒ 立刻复位
    public function testBackUnderBudgetResetsImmediately(): void
    {
        $app = Frame::open(new RevealApplication(), 320.0, 200.0);
        for ($i = 0; $i < Application::OVER_BUDGET_FRAMES; $i++) {
            $app->app->noteFrameCost(20.0);
        }
        $app->app->noteFrameCost(10.0);
        check(
            '帧预算 · 回到预算内 ⇒ 立刻复位（不用等 10 帧好帧）',
            !$app->app->frameStats()->overBudget && $app->app->frameStats()->lastMs === 10.0,
            'over=' . ($app->app->frameStats()->overBudget ? '1' : '0') . ' cost=' . $app->app->frameStats()->lastMs,
        );
        $this->flushChecks();
    }

    // ⑰ D1：超预算时语义推送降到每 4 帧一次
    // ⑰b `none` 档优先于 D1：不脏的帧一次都不推
    // ⑱ D1：焦点变化永不节流（skip=3 也照样立刻推）
    public function testD1ThrottlesSemanticsAndUnblocksFocus(): void
    {
        // ⑰ 先立 overBudget
        $app = Frame::open(new RevealApplication(), 320.0, 200.0)->resetErrors();
        for ($i = 0; $i < Application::OVER_BUDGET_FRAMES; $i++) {
            $app->app->noteFrameCost(20.0);
        }

        // ★ 必须让每帧都真的脏（bump 内容版本），否则 A196 的 `none` 档先一步拦住。
        //   D1 约束的是"有东西要推时推多密"，不是"空闲帧也得推"。
        for ($i = 0; $i < 8; $i++) {
            $app->app->pipeline()->bumpContent();
            $app->tick(16.0);
        }
        check(
            '帧预算 · D1：超预算时语义推送每 4 帧一次（8 个脏帧 ⇒ 2 次，不是 8 次）',
            $app->pushCount() === 2 && $app->app->frameStats()->overBudget,
            'pushes=' . $app->pushCount(),
        );

        // ⑰b 被跳过的脏帧不丢标记：下一帧补推；补推之后连续空闲帧一次都不推
        $app->resetPushes();
        $app->tick(16.0);
        $settled = $app->pushCount();
        $app->resetPushes();
        for ($i = 0; $i < 4; $i++) {
            $app->tick(16.0);
        }
        check(
            '帧预算 · D1：空闲帧不推、也不占节流周期（4 帧 ⇒ 0 次，mode=none）',
            $settled === 1 && $app->pushCount() === 0 && $app->app->semanticsMode() === 'none',
            '补推=' . $settled . ' 空闲=' . $app->pushCount() . ' mode=' . $app->app->semanticsMode(),
        );

        // ⑱ 节流窗口内 Tab：常态脏帧被跳，焦点变化照样立刻推
        $app->resetPushes();
        $app->app->pipeline()->bumpContent();
        $app->tick(16.0);
        $throttled = $app->pushCount();
        $app->app->dispatchInput(KeyEvent::down(KeyChord::tab()));
        $app->tick(16.0, 320.0, 200.0);
        check(
            '帧预算 · D1：焦点变化永不节流（skip=3 也照样立刻推）',
            $throttled === 0 && $app->pushCount() === 1,
            '节流帧=' . $throttled . ' Tab后=' . $app->pushCount(),
        );
        $this->flushChecks();
    }

    // ⑲ FrameClock 真的在量帧耗时（不是只有算术对）
    public function testFrameClockFeedsCostToApp(): void
    {
        $app = Frame::open(new SlowFrameApplication(), 320.0, 200.0);
        // ★ N2 起 `FrameClock` 不持定时器、也没有 `tick()`：跑一帧 = `advance()`
        $clock = new FrameClock();
        $clock->advance($app->app, 16.0, BoxConstraints::tight(new Size(320.0, 200.0)));
        check(
            '帧预算 · FrameClock 真的把帧耗时喂给应用（慢帧 ⇒ frameCostMs > 预算）',
            $app->app->frameStats()->lastMs > Application::BUDGET_MS,
            (string) $app->app->frameStats()->lastMs,
        );
        $this->flushChecks();
    }
}
