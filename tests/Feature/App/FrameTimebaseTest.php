<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\App;

use Drift\App\Application;
use Drift\App\WindowSet;
use Drift\Dev\Smoke\App\EchoApplication;
use Drift\Dev\Smoke\Frame\SurfaceProbe;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Platform\Win32\Win32Platform;
use Drift\Rendering\RenderBackend;
use Drift\Widget\Animation\AnimationController;
use Drift\Widget\BuildContext;
use Drift\Widget\Element;
use Drift\Widget\Progress;
use Drift\Widget\State;
use Drift\Widget\StatefulElement;
use Drift\Widget\StatefulWidget;
use Drift\Widget\Widget;

/**
 * 首帧时基：壳只有一个时钟（平台单调毫秒），不能自己造 0 起点。
 *
 * 错位的形态全是静默的：attach 前的 `after(N)` 在真机首帧立即判过期；
 * 挂载那帧起手的动画把起点钉成 0，下一帧直接跳到终点。
 */
final class FrameTimebaseTest extends SmokeTestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        winLoopReset();
        $this->dir = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'drift-timebase-' . \getmypid();
        if (!\is_dir($this->dir)) {
            \mkdir($this->dir, 0777, true);
        }
    }

    private function constraints(): BoxConstraints
    {
        return BoxConstraints::loose(new Size(320.0, 400.0));
    }

    public function testPreAttachTimerAnchorsToFirstFrameTimestamp(): void
    {
        $app = new EchoApplication();
        $c = $this->constraints();
        $fired = 0;
        $app->after(400, function () use (&$fired): void {
            $fired++;
        });

        $app->attach(new SurfaceProbe(), $c, null, 1_000_000.0);
        check('时基 · attach 前 after() 不在首帧触发', $fired === 0, 'fired=' . $fired);

        $app->frame(1_000_300.0, $c);
        check('时基 · 首帧 +300ms 仍未到点（按首帧时间戳起算，不按 0）', $fired === 0, 'fired=' . $fired);

        $app->frame(1_000_400.0, $c);
        check('时基 · 首帧 +400ms 触发一次', $fired === 1, 'fired=' . $fired);

        $this->flushChecks();
    }

    public function testAnimationStartedAtMountUsesAttachTimestamp(): void
    {
        $app = new EarlyMotionApplication();
        $c = BoxConstraints::tight(new Size(200.0, 60.0));
        $app->attach(new SurfaceProbe(), $c, null, 1_000_000.0);

        $root = $app->root();
        if ($root === null) {
            throw new \LogicException('root 未建');
        }
        $el = findElement(
            $root,
            static fn(Element $el): bool => $el instanceof StatefulElement
                && $el->state() instanceof EarlyMotionState,
        );
        $state = $el instanceof StatefulElement ? $el->state() : null;
        if (!$state instanceof EarlyMotionState) {
            throw new \LogicException('EarlyMotionState 未定位');
        }

        check(
            '时基 · 起手帧后进度仍为 0',
            $state->ctl->progress() === 0.0,
            'p=' . $state->ctl->progress(),
        );

        $app->frame(1_000_100.0, $c);
        $p = $state->ctl->progress();
        check(
            '时基 · 100ms / 200ms 的动画走到一半（钉 0 起点的实现直接跳 1.0）',
            $p > 0.2 && $p < 0.8,
            'p=' . $p,
        );

        $this->flushChecks();
    }

    public function testWindowSetPassesPlatformClockToFirstFrame(): void
    {
        $platform = new Win32Platform(RenderBackend::Soft);
        $set = WindowSet::at($platform, $this->dir, 'test');

        $app = new EchoApplication();
        $fired = 0;
        $app->after(400, function () use (&$fired): void {
            $fired++;
        });

        winNowSet(1_000_000.0);
        $set->open('main', 320, 240, static function () use ($app): Application {
            return $app;
        }, '时基');

        check(
            '时基 · WindowSet 首帧时间戳 = 平台单调钟',
            $app->lastTimestampMs() === 1_000_000.0,
            'ts=' . $app->lastTimestampMs(),
        );
        check('时基 · open() 首帧不触发 attach 前的 after()', $fired === 0, 'fired=' . $fired);

        $c = $this->constraints();
        $app->frame(1_000_300.0, $c);
        check('时基 · 首帧 +300ms 不触发', $fired === 0, 'fired=' . $fired);

        $app->frame(1_000_400.0, $c);
        check('时基 · 首帧 +400ms 触发一次', $fired === 1, 'fired=' . $fired);

        $this->flushChecks();
    }
}

final class EarlyMotionApplication extends Application
{
    public function buildRoot(): Widget
    {
        return new EarlyMotionWidget();
    }
}

final class EarlyMotionWidget extends StatefulWidget
{
    public function createState(): State
    {
        return new EarlyMotionState();
    }
}

final class EarlyMotionState extends State
{
    public AnimationController $ctl;

    public function initState(): void
    {
        $this->ctl = AnimationController::make(200.0);
        $this->ctl->forward();
    }

    public function tickFrame(float $timestampMs): bool
    {
        $busy = $this->ctl->tick($timestampMs);
        if ($busy) {
            $this->markDirty();
        }

        return $busy;
    }

    public function build(BuildContext $ctx): Widget
    {
        return Progress::make($this->ctl->value());
    }
}
