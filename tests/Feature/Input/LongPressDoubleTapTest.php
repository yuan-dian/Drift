<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Input;

use Drift\App\Application;
use Drift\Dev\Smoke\Frame\SurfaceProbe;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Input\PointerEvent;
use Drift\Layout\RenderBox;
use Drift\Widget\Button;
use Drift\Widget\Column;
use Drift\Widget\Interaction\Draggable;
use Drift\Widget\Text;
use Drift\Widget\Widget;

/**
 * 时间维度手势：长按（arena `poll` 到点）+ 双击（单击挂起、连击替换）。
 *
 * 时间一律由 `dispatchInput` / `pump` 注入，不 sleep；长按与拖动让位在竞技场判据里另验。
 */
final class LongPressDoubleTapTest extends SmokeTestCase
{
    private const W = 240.0;

    private const H = 120.0;

    /** @return array{0: LabApplication, 1: float, 2: float} 应用 + 探针盒中心 */
    private static function boot(?LabApplication $app = null): array
    {
        $app ??= new GestureLabApplication();
        $tight = BoxConstraints::tight(new Size(self::W, self::H));
        $app->attach(new SurfaceProbe(), $tight);
        $app->frame(16.0, $tight);

        $box = $app->rootBox();
        if (!$box instanceof RenderBox || $box->size() === null) {
            self::fail('探针盒未布局');
        }
        [$x, $y] = boxOrigin($box);

        return [$app, $x + $box->size()->width / 2.0, $y + $box->size()->height / 2.0];
    }

    public function testLongPressFiresOnDeadlineAndUpDoesNotTap(): void
    {
        [$app, $x, $y] = self::boot();

        $app->dispatchInput(PointerEvent::down($x, $y), 1000.0);
        check('长按 · 按下后暴露到点时刻（500ms）', $app->nextDeadlineMs() === 1500.0, (string) $app->nextDeadlineMs());
        check('长按 · 前置：尚未触发', $app->log === [], \implode(',', $app->log));

        $app->pump(1499.0);
        check('长按 · 未到点不触发', $app->log === [], \implode(',', $app->log));

        $app->pump(1500.0);
        check('长按 · 到点触发一次', $app->log === ['longPress'], \implode(',', $app->log));
        check('长按 · 触发后不再需要手势截止时刻', $app->nextDeadlineMs() === null, (string) $app->nextDeadlineMs());

        $app->dispatchInput(PointerEvent::up($x, $y), 1600.0);
        check('长按 · 抬起不追加 tap', $app->log === ['longPress'], \implode(',', $app->log));
    }

    public function testMoveBeyondThresholdYieldsToDrag(): void
    {
        [$app, $x, $y] = self::boot();

        $app->dispatchInput(PointerEvent::down($x, $y), 1000.0);
        $app->dispatchInput(PointerEvent::move($x + 30.0, $y), 1100.0);
        $app->pump(2000.0);
        check('长按 vs 拖动 · 位移先过阈值 ⇒ 长按不触发', $app->log === [], \implode(',', $app->log));
    }

    public function testDoubleTapReplacesSingleTap(): void
    {
        [$app, $x, $y] = self::boot();

        $app->dispatchInput(PointerEvent::down($x, $y), 1000.0);
        $app->dispatchInput(PointerEvent::up($x, $y), 1050.0);
        check('双击 · 第一次 up 不立即触发 tap', $app->log === [], \implode(',', $app->log));
        check('双击 · 单击挂起暴露窗口截止时刻（与 TapTracker 同源，从 down 起算）', $app->nextDeadlineMs() === 1500.0, (string) $app->nextDeadlineMs());

        $app->dispatchInput(PointerEvent::down($x, $y), 1200.0);
        $app->dispatchInput(PointerEvent::up($x, $y), 1250.0);
        check('双击 · 窗口内第二次 up 只触发 doubleTap', $app->log === ['doubleTap'], \implode(',', $app->log));
        check('双击 · 触发后无挂起', $app->nextDeadlineMs() === null, (string) $app->nextDeadlineMs());
    }

    public function testSingleTapFiresAfterDoubleTapWindowExpires(): void
    {
        [$app, $x, $y] = self::boot();

        $app->dispatchInput(PointerEvent::down($x, $y), 1000.0);
        $app->dispatchInput(PointerEvent::up($x, $y), 1050.0);
        $app->pump(1499.0);
        check('双击 · 窗口未过期 ⇒ 不触发 tap', $app->log === [], \implode(',', $app->log));

        $app->pump(1500.0);
        check('双击 · 窗口过期后单击兑现', $app->log === ['tap'], \implode(',', $app->log));
        check('双击 · 挂起结束不误触发 doubleTap', $app->nextDeadlineMs() === null, (string) $app->nextDeadlineMs());
    }

    public function testTripleTapDoesNotFireDoubleTapTwice(): void
    {
        [$app, $x, $y] = self::boot();

        $app->dispatchInput(PointerEvent::down($x, $y), 1000.0);
        $app->dispatchInput(PointerEvent::up($x, $y), 1050.0);
        $app->dispatchInput(PointerEvent::down($x, $y), 1200.0);
        $app->dispatchInput(PointerEvent::up($x, $y), 1250.0);
        check('三击 · 恰好第 2 次触发 doubleTap', $app->log === ['doubleTap'], \implode(',', $app->log));

        $app->dispatchInput(PointerEvent::down($x, $y), 1400.0);
        $app->dispatchInput(PointerEvent::up($x, $y), 1450.0);
        check('三击 · 第 3 次不重复触发 doubleTap', $app->log === ['doubleTap'], \implode(',', $app->log));
    }

    public function testOverlayDownCancelsPendingSingleTap(): void
    {
        [$app, $x, $y] = self::boot();

        $app->dispatchInput(PointerEvent::down($x, $y), 1000.0);
        $app->dispatchInput(PointerEvent::up($x, $y), 1050.0);
        check('挂起前置：单击等待双击窗口', $app->nextDeadlineMs() === 1500.0, (string) $app->nextDeadlineMs());

        $app->showMenu(Text::make('面板'), null, 220.0, 100.0);
        $app->dispatchInput(PointerEvent::down(220.0, 100.0), 1100.0);
        check('浮层 · 按下即清挂起单击', $app->nextDeadlineMs() === null, (string) $app->nextDeadlineMs());

        $app->pump(1600.0);
        check('浮层 · 到点不误激活之前的按钮', $app->log === [], \implode(',', $app->log));
    }

    public function testDragOnSecondDownClearsArmedDoubleTap(): void
    {
        [$app, $x, $y] = self::boot();

        $app->dispatchInput(PointerEvent::down($x, $y), 1000.0);
        $app->dispatchInput(PointerEvent::up($x, $y), 1050.0);
        $app->dispatchInput(PointerEvent::down($x, $y), 1200.0);
        $app->dispatchInput(PointerEvent::move($x + 30.0, $y), 1250.0);
        $app->dispatchInput(PointerEvent::up($x + 30.0, $y), 1300.0);
        check('二次按下起拖 ⇒ 不触发 doubleTap', $app->log === [], \implode(',', $app->log));

        $app->dispatchInput(PointerEvent::down($x, $y), 1400.0);
        $app->dispatchInput(PointerEvent::up($x, $y), 1450.0);
        $app->pump(1900.0);
        check('二次按下起拖后无 doubleTap 残留', $app->log === ['tap'], \implode(',', $app->log));
    }

    public function testCancelClearsPendingGesture(): void
    {
        [$app, $x, $y] = self::boot();

        $app->dispatchInput(PointerEvent::down($x, $y), 1000.0);
        $app->dispatchInput(PointerEvent::leave($x, $y), 1100.0);
        check('取消 · leave 清掉长按截止时刻', $app->nextDeadlineMs() === null, (string) $app->nextDeadlineMs());
        $app->pump(2000.0);
        check('取消 · leave 后到点不触发', $app->log === [], \implode(',', $app->log));
    }

    public function testClickingOtherControlDropsPendingSingleTap(): void
    {
        $app = new PairLabApplication();
        $tight = BoxConstraints::tight(new Size(self::W, self::H));
        $app->attach(new SurfaceProbe(), $tight);
        $app->frame(16.0, $tight);
        $boxes = childBoxes($app->rootBox());
        if (\count($boxes) !== 2) {
            self::fail('对照应用需要两个按钮，实际 ' . \count($boxes));
        }
        $aSize = $boxes[0]->size();
        $bSize = $boxes[1]->size();
        if ($aSize === null || $bSize === null) {
            self::fail('按钮盒未布局');
        }
        [$ax, $ay] = boxOrigin($boxes[0]);
        [$bx, $by] = boxOrigin($boxes[1]);
        $ax += $aSize->width / 2.0;
        $ay += $aSize->height / 2.0;
        $bx += $bSize->width / 2.0;
        $by += $bSize->height / 2.0;

        $app->dispatchInput(PointerEvent::down($ax, $ay), 1000.0);
        $app->dispatchInput(PointerEvent::up($ax, $ay), 1050.0);
        check('两按钮 · A 单击挂起', $app->nextDeadlineMs() === 1500.0, (string) $app->nextDeadlineMs());

        $app->dispatchInput(PointerEvent::down($bx, $by), 1200.0);
        $app->dispatchInput(PointerEvent::up($bx, $by), 1250.0);
        check('两按钮 · 点 B 只触发 B，旧 A 单击作废（不兑现）', $app->log === ['B'], \implode(',', $app->log));
        check('两按钮 · 无残留截止时刻', $app->nextDeadlineMs() === null, (string) $app->nextDeadlineMs());
    }

    public function testLongPressClearsArmedDoubleTap(): void
    {
        [$app, $x, $y] = self::boot();

        $app->dispatchInput(PointerEvent::down($x, $y), 1000.0);
        $app->dispatchInput(PointerEvent::up($x, $y), 1050.0);
        $app->dispatchInput(PointerEvent::down($x, $y), 1200.0);
        check('长按+双击 · 第二击已武装', self::armedOf($app) !== null);

        $app->pump(1700.0);
        check('长按+双击 · 长按到点胜出', $app->log === ['longPress'], \implode(',', $app->log));
        check('长按+双击 · 长按胜出即清 armed', self::armedOf($app) === null);

        $app->dispatchInput(PointerEvent::up($x, $y), 1800.0);
        check('长按+双击 · 抬起后不残留 armed', self::armedOf($app) === null);
    }

    public function testLongPressRespectsCustomHoldMs(): void
    {
        [$app, $x, $y] = self::boot(new GestureLabApplication(300.0));

        $app->dispatchInput(PointerEvent::down($x, $y), 1000.0);
        check('自定义长按 · 截止时刻按声明时长', $app->nextDeadlineMs() === 1300.0, (string) $app->nextDeadlineMs());
        $app->pump(1299.0);
        check('自定义长按 · 未到点不触发', $app->log === [], \implode(',', $app->log));
        $app->pump(1300.0);
        check('自定义长按 · 到点触发', $app->log === ['longPress'], \implode(',', $app->log));
    }

    public function testWithoutTimestampFallsBackToImmediateTap(): void
    {
        [$app, $x, $y] = self::boot();

        $app->dispatchInput(PointerEvent::down($x, $y));
        $app->dispatchInput(PointerEvent::up($x, $y));
        check('无时间戳 · 单击立即触发（不挂起）', $app->log === ['tap'], \implode(',', $app->log));
        check('无时间戳 · 无定时手势截止', $app->nextDeadlineMs() === null, (string) $app->nextDeadlineMs());
    }

    /** 读 InputRouter 的 `doubleTapArmed`（验证长按胜出 / 抬起后的清理） */
    private static function armedOf(Application $app): ?\Closure
    {
        $shell = (new \ReflectionProperty(Application::class, 'shell'))->getValue($app);
        $interaction = (new \ReflectionProperty($shell, 'interaction'))->getValue($shell);
        $router = (new \ReflectionProperty($interaction, 'router'))->getValue($interaction);

        /** @var ?\Closure $armed */
        $armed = (new \ReflectionProperty($router, 'doubleTapArmed'))->getValue($router);

        return $armed;
    }
}

/** @internal 测试应用公共底座：记录回调顺序 */
abstract class LabApplication extends Application
{
    /** @var list<string> */
    public array $log = [];
}

/** @internal 手势判据专用最小应用 */
final class GestureLabApplication extends LabApplication
{
    public function __construct(private readonly ?float $holdMs = null)
    {
        parent::__construct();
    }

    public function buildRoot(): Widget
    {
        return Button::make('手势')
            ->draggable(Draggable::make('gesture'))
            ->onPressed(function (): void {
                $this->log[] = 'tap';
            })
            ->onLongPress(
                function (float $x, float $y): void {
                    $this->log[] = 'longPress';
                },
                $this->holdMs ?? 500.0,
            )
            ->onDoubleTap(function (float $x, float $y): void {
                $this->log[] = 'doubleTap';
            });
    }

    public function title(): string
    {
        return 'gesture-lab';
    }
}

/** @internal 双按钮对照应用：A 声明双击，B 只有单击 */
final class PairLabApplication extends LabApplication
{
    public function buildRoot(): Widget
    {
        return Column::make([
            Button::make('A')
                ->onPressed(function (): void {
                    $this->log[] = 'A';
                })
                ->onDoubleTap(function (float $x, float $y): void {
                    $this->log[] = 'A-dbl';
                }),
            Button::make('B')
                ->onPressed(function (): void {
                    $this->log[] = 'B';
                }),
        ])->spacing(12.0);
    }

    public function title(): string
    {
        return 'pair-lab';
    }
}
