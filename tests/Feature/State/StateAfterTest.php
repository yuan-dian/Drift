<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\State;

use Drift\App\Application;
use Drift\Dev\Smoke\App\MenuApplication;
use Drift\Dev\Smoke\Frame\SurfaceProbe;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Errors;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Widget\BuildContext;
use Drift\Widget\PopupPanel;
use Drift\Widget\State;
use Drift\Widget\StatefulWidget;
use Drift\Widget\Text;
use Drift\Widget\Widget;

/**
 * `State::after()`：定时器随 State 卸载自动取消 + 异常留痕带归属。
 *
 * ★ 判据分三条：
 *   ① 卸载后定时器不再触发（修复的正是"关浮层 / 切页后残留回调"）；
 *   ② 到期触发与 `cancelAfter()` 手动取消照常；
 *   ③ 回调异常仍走 `RECOVERABLE`（debug 中止 / release 留痕），文案带 State 类名。
 */
final class StateAfterTest extends SmokeTestCase
{
    private const array SIZE = [320.0, 240.0];

    /** @return array{0: MenuApplication, 1: BoxConstraints} */
    private function boot(): array
    {
        [$w, $h] = self::SIZE;
        $tight = BoxConstraints::tight(new Size($w, $h));
        $app = new MenuApplication();
        $app->attach(new SurfaceProbe(), $tight);
        $app->showMenu(PopupPanel::make(AfterProbeWidget::make()));
        $app->frame(16.0, $tight);

        return [$app, $tight];
    }

    private function probeState(Application $app): AfterProbeState
    {
        $state = $app->overlays()->top()?->element?->findStateOf(AfterProbeState::class);
        self::assertInstanceOf(AfterProbeState::class, $state);

        return $state;
    }

    public function testAfterIsCancelledOnUnmount(): void
    {
        [$app, $tight] = $this->boot();
        $state = $this->probeState($app);
        $ran = [];
        $state->after(100, static function () use (&$ran): void {
            $ran[] = 'late';
        });

        // 关掉浮层 ⇒ 面板子树卸载 ⇒ dropDisposers 取消定时器。
        $app->closeMenu();
        $app->frame(1000.0, $tight);

        check(
            'State::after · 卸载后自动取消（关浮层后定时器不再触发）',
            $ran === [],
            \json_encode($ran),
        );

        $this->flushChecks();
    }

    public function testAfterFiresWhenDueAndManualCancelWorks(): void
    {
        [$app, $tight] = $this->boot();
        $state = $this->probeState($app);
        $ran = [];

        $id = $state->after(50, static function () use (&$ran): void {
            $ran[] = 'hit';
        });
        check('State::after · 返回非 0 id', $id > 0, (string) $id);

        $app->frame(30.0, $tight);   // due = 16 + 50 = 66 > 30
        check('State::after · 未到期不触发', $ran === [], \json_encode($ran));

        $app->frame(70.0, $tight);
        check('State::after · 到期触发一次', $ran === ['hit'], \json_encode($ran));

        $ran = [];
        $id2 = $state->after(50, static function () use (&$ran): void {
            $ran[] = 'cancelled';
        });
        $state->cancelAfter($id2);
        $app->frame(500.0, $tight);
        check('State::after · cancelAfter 手动取消生效', $ran === [], \json_encode($ran));

        $this->flushChecks();
    }

    public function testRepeatedAfterDoesNotAccumulateDisposers(): void
    {
        [$app, $tight] = $this->boot();
        $state = $this->probeState($app);
        $baseline = $state->disposerCount();

        $fired = 0;
        for ($i = 0; $i < 20; $i++) {
            $state->after(10, static function () use (&$fired): void {
                $fired++;
            });
        }
        check(
            'State::after · 20 次排期只多一条清理（不按调用次数累积闭包）',
            $state->disposerCount() === $baseline + 1,
            'baseline=' . $baseline . ' now=' . $state->disposerCount(),
        );

        $app->frame(100.0, $tight);
        check('State::after · 20 条到期回调全部触发', $fired === 20, 'fired=' . $fired);
        check('State::after · 触发后清理条数不增长', $state->disposerCount() === $baseline + 1);

        for ($i = 0; $i < 10; $i++) {
            $id = $state->after(50, static function () use (&$fired): void {
                $fired++;
            });
            if ($i % 2 === 0) {
                $state->cancelAfter($id);
            }
        }
        check('State::after · 再排 + 取消仍不增长', $state->disposerCount() === $baseline + 1);
        $app->frame(200.0, $tight);
        check('State::after · 取消的一半不触发、其余触发', $fired === 25, 'fired=' . $fired);

        $state->after(500, static function () use (&$fired): void {
            $fired++;
        });
        $app->closeMenu();
        $app->frame(1000.0, $tight);
        check('State::after · 卸载取消剩余定时器', $fired === 25, 'fired=' . $fired);

        $this->flushChecks();
    }

    public function testAfterFailureCarriesOwnerInRelease(): void
    {
        $log = \sys_get_temp_dir() . '/drift-state-after-' . \getmypid() . '.log';
        $debugWas = Errors::isDebug();
        $logWas = Errors::logPath();
        Errors::reset();
        Errors::setDebug(false);
        Errors::setLogPath($log);
        $text = '';

        try {
            [$app, $tight] = $this->boot();
            $state = $this->probeState($app);
            $state->after(0, static function (): void {
                throw new \RuntimeException('after boom');
            });
            $app->frame(20.0, $tight);
        } finally {
            if (\is_file($log)) {
                $text = (string) \file_get_contents($log);
            }
            Errors::setDebug($debugWas);
            Errors::setLogPath($logWas);
            @\unlink($log);
        }

        check(
            'State::after · 回调异常在 release 留痕（RECOVERABLE）且文案带归属 State 类名',
            \str_contains($text, 'RECOVERABLE')
                && \str_contains($text, '定时器回调未捕获异常（')
                && \str_contains($text, AfterProbeState::class)
                && \str_contains($text, 'after boom'),
            $text,
        );

        $this->flushChecks();
    }
}

/** @internal 测试夹具：由外部读 ran 的浮层面板 */
final class AfterProbeWidget extends StatefulWidget
{
    /** @var list<string> */
    public array $ran = [];

    public static function make(): self
    {
        return new self();
    }

    public function createState(): State
    {
        return new AfterProbeState();
    }
}

/** @internal 见 `AfterProbeWidget` */
final class AfterProbeState extends State
{
    public function build(BuildContext $context): Widget
    {
        return Text::make('after probe');
    }
}
