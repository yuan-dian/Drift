<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Support;

use Drift\App\Application;
use Drift\App\EventLoop;
use Drift\App\FramePhase;
use Drift\App\SingleInstance;
use Drift\Core\Pipeline;
use Drift\Dev\Tests\Support\HeadlessPlatform;
use Drift\Dev\Tests\Support\ProcessState;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Diagnostics;
use Drift\Errors;
use Drift\Layout\LayoutSelfCheck;
use Drift\Layout\LayoutTolerance;
use Drift\Platform\WakeReason;
use Drift\Widget\Text;
use Drift\Widget\Widget;

/**
 * `ProcessState::reset()` 的协议判据：每一条都"先弄脏 → 再清场 → 断言干净"。
 *
 * ★ 为什么要"弄脏"：只断言"清场后是初值"会被**恒真**骗过（原本就是初值）。
 *   必须证明这个静态状态真的能被写上、且 reset 真的把它写回。
 * ★ 为什么集中守：这些状态都是进程级静态，漏清一个就串到下一个用例（`Errors` 环
 *   噪音、`Diagnostics` 去重键把"第一次报"变"第二次不报"、`EventLoop` 退出请求让
 *   `run()` 一帧不跑、`FramePhase::$on` 让后面用例往仓库写报告）。
 * ★ 新增进程级静态状态 ⇒ 在 `ProcessState::reset()` 加一行 + 这里补一条判据。
 */
final class ProcessStateResetTest extends SmokeTestCase
{
    public function testErrorsAndDiagnosticsAreCleared(): void
    {
        Errors::report('探针：残留诊断', Errors::DIAGNOSTIC);
        Diagnostics::degraded('probe/leak', '探针');
        check('弄脏：Errors 环里有诊断', Errors::recentDiagnostics() !== []);
        check('弄脏：Diagnostics 记下去重键', Diagnostics::reported() === ['probe/leak'], \json_encode(Diagnostics::reported()));

        ProcessState::reset();
        check('清场：Errors 环清空', Errors::recentDiagnostics() === []);
        check('清场：Diagnostics 去重键清空', Diagnostics::reported() === []);

        // 去重键真被清了（不是只清了 Errors 环）：同一个 key 再报一次仍能进环。
        Diagnostics::degraded('probe/leak', '探针');
        check('清场：同一去重键能再报一次', Errors::recentDiagnostics() !== []);

        $this->flushChecks();
    }

    public function testPipelineDefaultInstanceIsReplaced(): void
    {
        $before = Pipeline::current();
        ProcessState::reset();
        $after = Pipeline::current();
        check(
            '清场：Pipeline 默认实例换新（旧实例上登记的观察者不串到下一个用例）',
            $before !== $after
        );

        $this->flushChecks();
    }

    public function testHarnessSwitchesAndCountersAreReset(): void
    {
        FramePhase::$on = true;
        FramePhase::$violations = 7;
        LayoutSelfCheck::$on = true;
        LayoutSelfCheck::$mismatches = 3;
        LayoutTolerance::$windowDriven = true;
        LayoutTolerance::noted('Probe', '探针裁剪');

        ProcessState::reset();

        check(
            '清场：FramePhase 开关 / 违规计数 / 摘要归零',
            FramePhase::$on === false && FramePhase::$violations === 0 && FramePhase::$recent === []
        );
        check(
            '清场：LayoutSelfCheck 开关 / 不一致计数归零',
            LayoutSelfCheck::$on === false && LayoutSelfCheck::$mismatches === 0 && LayoutSelfCheck::$checks === 0
        );
        check('清场：LayoutTolerance 窗口开关复位', LayoutTolerance::$windowDriven === false);

        // 去重表也清了：同一处裁剪能再记一条（否则下一条用例的断言恒假）。
        LayoutTolerance::noted('Probe', '探针裁剪');
        check('清场：LayoutTolerance 去重表清空（同一处能再记一条）', Errors::recentDiagnostics() !== []);

        $this->flushChecks();
    }

    public function testSingleInstanceLockIsReleased(): void
    {
        $platform = new HeadlessPlatform();
        check('弄脏：主实例占住锁', SingleInstance::claim($platform, 'probe-reset') === true);
        check('弄脏：同 id 第二次被拒', SingleInstance::claim($platform, 'probe-reset') === false);

        ProcessState::reset();

        check('清场：锁与占用表都放掉（同 id 又能当主实例）', SingleInstance::claim($platform, 'probe-reset') === true);

        $this->flushChecks();
    }

    public function testEventLoopQuitRequestIsCleared(): void
    {
        EventLoop::requestQuit();
        ProcessState::reset();

        $platform = (new HeadlessPlatform())->waitScript(WakeReason::Timeout);
        $bg = new class extends Application {
            public int $ticks = 0;

            public function buildRoot(): Widget
            {
                return Text::make('probe');
            }
        };
        $bg->attachBackground($platform->now());
        $bg->after(0, static function () use ($bg): void {
            ++$bg->ticks;
            $bg->quit();
        });

        EventLoop::run($platform, [], $bg);

        // 若退出请求没清，run() 进循环就 break：一帧不跑、定时器不触发、ticks=0。
        check(
            '清场：EventLoop 退出请求清掉（run 真跑起来，后台定时器触发一次才退）',
            $bg->ticks === 1,
            'ticks=' . $bg->ticks
        );

        $this->flushChecks();
    }
}
