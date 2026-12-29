<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\App;

use Drift\App\AppScope;
use Drift\App\Application;
use Drift\App\FocusManager;
use Drift\App\Frame;
use Drift\App\Job;
use Drift\Commands\CommandArg;
use Drift\Commands\CommandHandler;
use Drift\Core\Pipeline;
use Drift\Dev\Preview\SvgSurface;
use Drift\Dev\Smoke\Frame\SurfaceProbe;
use Drift\Dev\Tests\Support\CounterProbe;
use Drift\Dev\Tests\Support\CounterState;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Input\PointerEvent;
use Drift\Widget\Button;
use Drift\Widget\Column;
use Drift\Widget\Semantics\SemanticsBuilder;
use Drift\Widget\Text;
use Drift\Widget\Widget;

/**
 * **两个应用的记账必须互不干扰**（技术债 D3 验收②）。
 *
 * ★ 为什么这条必须存在：D3 之前这 20 个字段全是 `private static` —— 判据"一次
 *   自增"在单应用下是对的，代价是两个 `Application` 共用一本账：A 建树会让 B 的
 *   结构版本号跳、A 跑一帧会让 B 的"跳过率"失真。搬进 `Pipeline` 之后，
 *   **"谁的帧记谁的账"必须能被一条测试证伪**，否则这次搬迁只是换了个住处。
 *
 * ★ 判据形态选"**交错**"而不是"各测各的"：单应用测试在两种实现下都绿
 *   （全局静态 vs 每应用一份），只有"建完 A 再建 B、回头看 A 的数字"才分得开。
 *
 * ★ 2026-12-23：入口改用 `Pipeline::scoped()`（退出恢复外层）之后，还额外钉住
 *   "嵌套驱动别的窗口后外层上下文仍恢复"——`enter()` 不恢复时这条必红。
 */
final class PipelineIsolationTest extends SmokeTestCase
{
    private function makeApp(string $label, ?AppScope $scope = null): Application
    {
        $app = new class ($label, $scope) extends Application {
            public function __construct(private string $label, ?AppScope $scope)
            {
                parent::__construct([], $scope);
            }

            public function buildRoot(): Widget
            {
                // 一棵小树就够：建树会推结构版本号、配对计数、盒换代序号
                return Column::make()->children([
                    Text::make($this->label),
                    Text::make($this->label . ' 二'),
                ]);
            }
        };

        $constraints = BoxConstraints::tight(new Size(160.0, 80.0));
        $app->attach(new SurfaceProbe(), $constraints);

        return $app;
    }

    private function makeButtonApp(string $label): Application
    {
        $app = new class ($label) extends Application {
            public function __construct(private string $label)
            {
                parent::__construct();
            }

            public function buildRoot(): Widget
            {
                return Button::make($this->label);
            }
        };
        $app->attach(new SurfaceProbe(), BoxConstraints::tight(new Size(160.0, 80.0)));

        return $app;
    }

    /** 帧量具必须一应用一份：两个应用各 attach 一次 ⇒ 各记 1 帧，不是 2 */
    public function testFrameCountersArePerApplication(): void
    {
        $a = $this->makeApp('A');
        $b = $this->makeApp('B');

        check(
            'D3 · A 的 settle 帧数 = 1（只数自己那一帧）',
            $a->pipeline()->settleRunCount() === 1,
            'A=' . $a->pipeline()->settleRunCount(),
        );
        check(
            'D3 · B 的 settle 帧数 = 1（共享计数会变成 2）',
            $b->pipeline()->settleRunCount() === 1,
            'B=' . $b->pipeline()->settleRunCount(),
        );

        $this->flushChecks();
    }

    /** 建 B 的树不许动 A 的结构版本号（这是"共用一条号"最典型的症状） */
    public function testBuildingAnotherAppDoesNotBumpStructureVersion(): void
    {
        $a = $this->makeApp('A');
        $before = $a->pipeline()->structureVersion();

        check(
            'D3 · A 建完树后结构版本号已推进（前置：这条号确实会被写）',
            $before > 0,
            'A=' . $before,
        );

        $outer = new Pipeline();
        $restored = null;
        $b = null;
        Pipeline::scoped($outer, function () use (&$b, &$restored): void {
            $b = $this->makeApp('B');
            $restored = Pipeline::active();
        });

        check(
            'D3 · 建 B 的树之后 A 的结构版本号没变',
            $a->pipeline()->structureVersion() === $before,
            'A 前=' . $before . ' 后=' . $a->pipeline()->structureVersion(),
        );
        check(
            'D3 · attach() 退出恢复外层上下文（不把当前管线留在 B 上）',
            $restored === $outer && $b !== null,
            'restored=' . ($restored === $outer ? 'outer' : 'other'),
        );

        $this->flushChecks();
    }

    /** 跑 A 的帧不许动 B 的量具（交错跑帧是最容易漏的一路） */
    public function testFramesOfOneAppDoNotTouchTheOther(): void
    {
        $a = $this->makeApp('A');
        $b = $this->makeApp('B');

        $snapshot = static fn (Application $app): array => [
            'settleRun' => $app->pipeline()->settleRunCount(),
            'paintRun' => $app->pipeline()->paintRunCount(),
            'layout' => $app->pipeline()->layoutCount(),
            'structure' => $app->pipeline()->structureVersion(),
        ];
        $bBefore = $snapshot($b);

        $constraints = BoxConstraints::tight(new Size(160.0, 80.0));
        $outer = new Pipeline();
        $restored = null;
        Pipeline::scoped($outer, function () use ($a, $constraints, &$restored): void {
            for ($i = 1; $i <= 4; $i++) {
                $a->frame((float) $i * 16.0, $constraints);
            }
            $restored = Pipeline::active();
        });

        check(
            'D3 · 跑 A 的 4 帧之后，B 的四项数字逐位不变',
            $snapshot($b) === $bBefore,
            'B 前=' . \json_encode($bBefore) . ' 后=' . \json_encode($snapshot($b)),
        );
        check(
            'D3 · A 的帧确实跑过（`frameCount` 不受 settle 整段跳过影响）',
            $a->frameStats()->frames > 1,
            'A frameCount=' . $a->frameStats()->frames,
        );
        check(
            'D3 · 嵌套帧退出后恢复外层上下文',
            $restored === $outer,
            'restored=' . ($restored === $outer ? 'outer' : 'other'),
        );

        $this->flushChecks();
    }

    /**
     * 输入 / 命令入口必须切到本窗管线，且退出恢复外层。
     *
     * ★ 回调里的 `setState()` / 静态写点是**帧外**写：不切的话它记到"外层正在执行的
     *   应用"账上 ⇒ 本应用的 `markedCount` 不涨 ⇒ 点了没反应且不报错。
     * ★ 退出不恢复的话，在 B 的帧 / 作用域里驱动 A 之后，B 后续的记账会被劫持到 A。
     */
    public function testInputAndCommandDispatchSwitchPipelineAndRestoreOuter(): void
    {
        $a = $this->makeApp('A');
        $b = $this->makeApp('B');

        $handler = new PipelineIsolationProbeHandler();
        $a->register('probe', $handler);

        $aEpoch = $a->pipeline()->layoutEpoch();
        $bEpoch = $b->pipeline()->layoutEpoch();
        $afterDispatch = null;
        $afterInput = null;

        Pipeline::scoped($b->pipeline(), function () use ($a, $b, &$afterDispatch, &$afterInput): void {
            $a->dispatch('probe');
            $afterDispatch = Pipeline::active();
            $a->dispatchInput(PointerEvent::move(5.0, 5.0));
            $afterInput = Pipeline::active();
        });

        check(
            'D3 · 命令 handler 里的静态写点落本应用管线（A 涨 1，B 不动）',
            $handler->seen === $a->pipeline()
                && $a->pipeline()->layoutEpoch() === $aEpoch + 1
                && $b->pipeline()->layoutEpoch() === $bEpoch,
            'A=' . $a->pipeline()->layoutEpoch() . '/' . ($aEpoch + 1)
                . ' B=' . $b->pipeline()->layoutEpoch() . '/' . $bEpoch,
        );
        check(
            'D3 · dispatch() / dispatchInput() 退出恢复外层上下文（B）',
            $afterDispatch === $b->pipeline() && $afterInput === $b->pipeline(),
            'dispatch=' . ($afterDispatch === $b->pipeline() ? 'B' : 'other')
                . ' input=' . ($afterInput === $b->pipeline() ? 'B' : 'other'),
        );

        $this->flushChecks();
    }

    /**
     * 帧内定时器回调里的静态写点必须落在正在跑帧的那个应用上。
     *
     * ★ 外层先进入 B：旧实现 `enter()` 不恢复，A 的帧跑完把上下文留在 A，
     *   嵌套调用方的后续记账全被劫持。
     */
    public function testFrameScopeAttributesWritesToRunningWindow(): void
    {
        $a = $this->makeApp('A');
        $b = $this->makeApp('B');
        $c = BoxConstraints::tight(new Size(160.0, 80.0));

        $aEpoch = $a->pipeline()->layoutEpoch();
        $bEpoch = $b->pipeline()->layoutEpoch();

        $seen = null;
        $a->after(0, function () use (&$seen): void {
            $seen = Pipeline::active();
            Pipeline::active()?->bumpLayoutEpoch();
        });

        $restored = null;
        Pipeline::scoped($b->pipeline(), function () use ($a, $c, &$restored): void {
            $a->frame(16.0, $c);
            $restored = Pipeline::active();
        });

        check(
            'D3 · 帧内定时器回调的静态写点落本窗管线（A 涨 1，B 不动）',
            $seen === $a->pipeline()
                && $a->pipeline()->layoutEpoch() === $aEpoch + 1
                && $b->pipeline()->layoutEpoch() === $bEpoch,
            'A=' . $a->pipeline()->layoutEpoch() . '/' . ($aEpoch + 1)
                . ' B=' . $b->pipeline()->layoutEpoch() . '/' . $bEpoch,
        );
        check(
            'D3 · 嵌套帧退出恢复外层上下文（B）',
            $restored === $b->pipeline(),
            'restored=' . ($restored === $b->pipeline() ? 'B' : 'other'),
        );

        $this->flushChecks();
    }

    /**
     * 焦点链显式注入管线：焦点变化排帧落所属窗口，不读环境 `current()`。
     */
    public function testFocusManagerUsesInjectedPipeline(): void
    {
        $a = $this->makeApp('A');
        $b = $this->makeApp('B');
        $target = Text::make('焦点')->createElement();

        $focus = new FocusManager($a->pipeline());
        $beforeA = $a->pipeline()->frameRequestCount();
        $beforeB = $b->pipeline()->frameRequestCount();
        Pipeline::scoped($b->pipeline(), function () use ($focus, $target): void {
            $focus->focus($target);
        });

        check(
            'D3 · FocusManager 排帧落注入管线（A +1，B 不动）',
            $a->pipeline()->frameRequestCount() === $beforeA + 1
                && $b->pipeline()->frameRequestCount() === $beforeB,
            'A=' . ($a->pipeline()->frameRequestCount() - $beforeA)
                . ' B=' . ($b->pipeline()->frameRequestCount() - $beforeB),
        );

        // 无注入（纯单测夹具）回落游离管线：作用域指向 B 时也不得把账记到 B 上
        $fallback = new FocusManager();
        $beforeB2 = $b->pipeline()->frameRequestCount();
        $beforeDetached = Pipeline::detached()->frameRequestCount();
        Pipeline::scoped($b->pipeline(), function () use ($fallback, $target): void {
            $fallback->focus($target);
        });
        check(
            'D3 · 无注入的 FocusManager（纯单测）回落游离管线，不落执行作用域',
            $b->pipeline()->frameRequestCount() === $beforeB2
                && Pipeline::detached()->frameRequestCount() === $beforeDetached + 1,
            'B=' . ($b->pipeline()->frameRequestCount() - $beforeB2)
                . ' detached=' . (Pipeline::detached()->frameRequestCount() - $beforeDetached),
        );

        $this->flushChecks();
    }

    /**
     * 游离对象（未绑定管线的节点 / 无参 Frame / 未挂载 State）落 `detached()`，不读执行作用域。
     *
     * ★ 多窗口交错时作用域指向 B：这些对象若回落 `current()`，会把账记到 B 身上
     *   （B 的版本号跳、settle 计数涨）。`detached()` 与任何真实窗口都不相干。
     */
    public function testUnboundObjectsFallBackToDetachedNotScope(): void
    {
        $b = $this->makeApp('B');
        $detached = Pipeline::detached();

        $el = Text::make('游离')->createElement();
        $el->mount(null, smokeContext());
        $probe = (new CounterProbe())->createElement();
        $probe->mount(null, smokeContext());
        $hit = $probe->findStateOf(CounterState::class);
        $state = $hit instanceof CounterState ? $hit : null;

        $surface = new SvgSurface();
        $surface->resize(200, 100, 1.0);
        $tight = BoxConstraints::tight(new Size(200.0, 100.0));

        $elPipeline = null;
        $settleBefore = $detached->settleRunCount();
        $bSettleBefore = $b->pipeline()->settleRunCount();
        $dirtyBefore = $detached->pendingDirty();
        $bDirtyBefore = $b->pipeline()->pendingDirty();
        $frame = null;

        Pipeline::scoped($b->pipeline(), function () use ($el, $state, $surface, $tight, &$elPipeline, &$frame): void {
            $elPipeline = $el->pipelineOf();
            $frame = new Frame($surface);
            $frame->run($el, $tight, 0.0);
            $state?->increment();
        });

        check(
            '游离 · 未绑定节点落 detached()，不是作用域管线',
            $elPipeline === $detached && $elPipeline !== $b->pipeline(),
            $elPipeline === $detached ? 'detached' : 'other',
        );
        check(
            '游离 · 无参 Frame 的 settle 记到 detached()（B 不动）',
            $detached->settleRunCount() === $settleBefore + 1
                && $b->pipeline()->settleRunCount() === $bSettleBefore,
            'detached=' . ($detached->settleRunCount() - $settleBefore)
                . ' B=' . ($b->pipeline()->settleRunCount() - $bSettleBefore),
        );
        check(
            '游离 · 未挂到应用的 State 标脏记到 detached()（B 的脏数不动）',
            $state !== null
                && $detached->pendingDirty() === $dirtyBefore + 1
                && $b->pipeline()->pendingDirty() === $bDirtyBefore,
            'state=' . ($state !== null ? '有' : '无')
                . ' detached=' . ($detached->pendingDirty() - $dirtyBefore)
                . ' B=' . ($b->pipeline()->pendingDirty() - $bDirtyBefore),
        );

        $this->flushChecks();
    }

    /**
     * 语义节点 id 从节点所属管线发号：环境指向别的窗口时不串号。
     */
    public function testSemanticsIdsIssuedFromOwningWindow(): void
    {
        $a = $this->makeButtonApp('甲');
        $b = $this->makeButtonApp('乙');

        // debug 的 a11y 挂载补审会先建一次语义树并给 A 的根发号；清零以模拟"新节点首次建树"。
        $aRoot = $a->root();
        self::assertNotNull($aRoot);
        $aRoot->semanticsId = 0;

        // 让两条序列错开：A 挂载补审发到 1、再手推 1 次到 2（下一个 3）；B 停在 1（下一个 2）
        $a->pipeline()->nextSemanticsId();

        $id = 0;
        Pipeline::scoped($b->pipeline(), function () use ($aRoot, &$id): void {
            $nodes = SemanticsBuilder::build([$aRoot])->toArrays()['nodes'];
            $id = (int) ($nodes[0]['id'] ?? 0);
        });
        $bNext = $b->pipeline()->nextSemanticsId();

        check(
            'D3 · 环境在 B 时建 A 的语义树 ⇒ id 取 A 的序列（3，不是 B 的 2）',
            $id === 3,
            'id=' . $id,
        );
        check(
            'D3 · B 的发号器没被 A 的语义树消耗（下一个仍是 2）',
            $bNext === 2,
            'B=' . $bNext,
        );

        $this->flushChecks();
    }

    /**
     * IO 回调在归属窗的帧作用域内跑；回调里嵌套驱动别的窗口后仍恢复归属窗。
     */
    public function testIoCallbackRunsUnderOwningWindowScope(): void
    {
        $scope = AppScope::make();
        $a = $this->makeApp('A', $scope);
        $b = $this->makeApp('B', $scope);

        $pair = \stream_socket_pair(2, 1, 0);
        if ($pair === false) {
            $this->markTestSkipped('platform has no stream_socket_pair');
        }
        \stream_set_blocking($pair[0], false);

        $seen = null;
        $afterNested = null;
        $token = 0;
        Pipeline::scoped($a->pipeline(), function () use ($scope, $pair, $b, &$seen, &$afterNested, &$token): void {
            $token = $scope->io()->watch($pair[0], true, function () use ($b, &$seen, &$afterNested): void {
                $seen = Pipeline::active();
                $b->dispatchInput(PointerEvent::move(1.0, 1.0));
                $afterNested = Pipeline::active();
            });
        });

        $c = BoxConstraints::tight(new Size(160.0, 80.0));
        \fwrite($pair[1], 'x');

        $b->frame(16.0, $c);
        check('D3 · 别的窗口的帧不派发本窗监听', $seen === null, $seen === null ? '未触发' : '提前触发');

        $a->frame(32.0, $c);
        check(
            'D3 · IO 回调在归属窗作用域内（嵌套驱动 B 后仍恢复 A）',
            $seen === $a->pipeline() && $afterNested === $a->pipeline(),
            'seen=' . ($seen === $a->pipeline() ? 'A' : 'other')
                . ' afterNested=' . ($afterNested === $a->pipeline() ? 'A' : 'other'),
        );

        $scope->io()->unwatch($token);
        \fclose($pair[0]);
        \fclose($pair[1]);

        $this->flushChecks();
    }

    /**
     * 帧外 `submit()` 的归属归提交它的应用：完成事件不在另一个窗口的帧里结算。
     *
     * ★ 旧实现依赖"上一个跑帧的窗口"残留（`Pipeline::active()` 不恢复）：先跑 B 的帧
     *   再调 A 的 `submit()`，完成事件会跑在 B 的帧里（回调里的 `setState()` 记错账）。
     */
    public function testSubmitOwnershipFollowsSubmittingAppOutsideFrame(): void
    {
        $scope = AppScope::make();
        $a = $this->makeApp('A', $scope);
        $b = $this->makeApp('B', $scope);
        $c = BoxConstraints::tight(new Size(160.0, 80.0));

        // 先跑 B 的帧：让环境"上一个跑帧的窗口"停在 B
        $b->frame(16.0, $c);

        $ranIn = null;
        $value = null;
        $job = new class implements Job {
            public function run(): mixed
            {
                return 'ok';
            }
        };
        $a->submit($job)->then(function (mixed $v) use (&$ranIn, &$value): void {
            $ranIn = Pipeline::active();
            $value = $v;
        });

        $b->frame(32.0, $c);
        $afterB = $ranIn;
        $a->frame(48.0, $c);

        check(
            'D3 · 帧外 submit 归本应用（B 的帧不结算 A 的完成事件）',
            $afterB === null,
            $afterB === null ? 'B 帧未结算' : '被 B 帧结算了',
        );
        check(
            'D3 · 完成回调在 A 的帧作用域内跑且拿到结果',
            $ranIn === $a->pipeline() && $value === 'ok',
            'ranIn=' . ($ranIn === $a->pipeline() ? 'A' : 'other') . ' value=' . \var_export($value, true),
        );

        $this->flushChecks();
    }
}

/** 命令探针：记录 handler 里看到的当前管线，并在其上做一次静态写点。 */
final class PipelineIsolationProbeHandler implements CommandHandler
{
    public ?Pipeline $seen = null;

    public function handle(string $name, CommandArg $arg): bool
    {
        $this->seen = Pipeline::active();
        Pipeline::active()?->bumpLayoutEpoch();

        return true;
    }
}
