<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\App;

use Drift\App\Application;
use Drift\Dev\Smoke\App\BarShadowApplication;
use Drift\Dev\Smoke\App\ScrollApplication;
use Drift\Dev\Smoke\App\TableScrollApplication;
use Drift\Dev\Smoke\Frame\SurfaceProbe;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\Axis;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Input\PointerEvent;
use Drift\Layout\RenderTable;

/**
 * 滚动条**整条**归它自己：thumb 上拖动，空白处翻一屏。
 *
 * ## 为什么不是"只有 thumb 能点"
 *
 * 条是 `paint()` 画的胶囊、不是子盒 ⇒ 命中测试看不见它。只接管 thumb 时，
 * 轨道就是个洞：按下会穿到内容（表格右缘一点就选中那一格），而且什么都不报。
 *
 * ## 三条判据的分工
 *
 * ① 空白处按下 ⇒ 偏移**恰好**加一屏（`pageStep()`）：加 0 是"洞没堵"，
 *    加到 `maxScroll` 是"把翻页写成了跳到底"；
 * ② 表格上的一屏 = **行区高**（扣表头）：用整盒高的话每翻一页多走一个表头；
 * ③ 同一笔按下**不穿透**：光标格没被条下的那一行占走。
 *
 * ★ 三条缺一不可：只做 ①，"照样穿透"也绿；只做 ③，"哪里都点不动"也绿。
 */
final class ScrollBarTrackTest extends SmokeTestCase
{
    private const W = 300.0;

    private const H = 200.0;

    private static function constraints(): BoxConstraints
    {
        return BoxConstraints::loose(new Size(self::W, self::H));
    }

    private static function open(): ScrollApplication
    {
        $app = new ScrollApplication();
        $app->attach(new SurfaceProbe(), self::constraints());
        $app->frame(16.0, self::constraints());

        return $app;
    }

    /** 点一下条（按下即生效，抬起只为收口） */
    private static function clickBar(Application $app, float $x, float $y): void
    {
        $app->dispatchInput(PointerEvent::down($x, $y));
        $app->dispatchInput(PointerEvent::up($x, $y));
    }

    /**
     * 轨道空白处（thumb 下方）按下 ⇒ 往下翻一屏。
     *
     * ★ 期望值是 `pageStep()` 而不是"变了"：只判"变了"的话，翻 1px 也绿。
     */
    public function testTrackClickBelowThumbPagesDown(): void
    {
        $app = self::open();
        $box = $app->scrollBox();
        $page = $box?->pageStep(Axis::Vertical) ?? 0.0;
        $w = $box?->size()?->width ?? 0.0;
        $h = $box?->size()?->height ?? 0.0;
        $max = $box?->maxScroll(Axis::Vertical) ?? 0.0;

        check(
            'Scroll · 轨道：前提是一屏装得下且还有更多可滚',
            $page > 0.0 && $max > $page,
            'page=' . $page . ' max=' . $max
        );

        // x 落在条带上、y 在 thumb 下方（未滚时 thumb 贴顶）
        $x = $w - 4.0;
        self::clickBar($app, $x, $h - 10.0);
        $app->frame(17.0, self::constraints());

        $now = $app->scrollBox()?->appliedOffset(Axis::Vertical) ?? -1.0;
        check(
            'Scroll · 轨道：点空白处 ⇒ 恰好翻一屏（不是 0，也不是跳到底）',
            \abs($now - $page) < 0.51,
            'now=' . $now . ' page=' . $page . ' max=' . $max
        );
    }

    /**
     * thumb **上方**按下 ⇒ 往回翻一屏。
     *
     * ★ 与"往下"分开测：只测一个方向的话，`$delta` 恒正也能绿。
     */
    public function testTrackClickAboveThumbPagesUp(): void
    {
        $app = self::open();
        $box = $app->scrollBox();
        $page = $box?->pageStep(Axis::Vertical) ?? 0.0;
        $w = $box?->size()?->width ?? 0.0;
        $h = $box?->size()?->height ?? 0.0;

        // 先把 thumb 推到中间（两屏），否则"上方"没有空间
        for ($i = 0; $i < 2; ++$i) {
            self::clickBar($app, $w - 4.0, $h - 10.0);
        }
        $app->frame(17.0, self::constraints());

        $before = $app->scrollBox()?->appliedOffset(Axis::Vertical) ?? -1.0;
        check(
            'Scroll · 轨道：前提是已滚到中间（thumb 上方有点击空间）',
            $before > $page,
            'before=' . $before . ' page=' . $page
        );

        self::clickBar($app, $w - 4.0, 2.0);
        $app->frame(18.0, self::constraints());

        $now = $app->scrollBox()?->appliedOffset(Axis::Vertical) ?? -1.0;
        check(
            'Scroll · 轨道：点 thumb 上方 ⇒ 往回翻一屏（方向由点在 thumb 哪一侧决定）',
            \abs(($before - $now) - $page) < 0.51,
            'before=' . $before . ' now=' . $now . ' page=' . $page
        );
    }

    /**
     * 表格：一屏 = **行区高**，且这笔按下不穿透到行。
     *
     * ★ 用整盒高（240）而不是行区高（208）的话，每翻一页多走一个表头 —— 画面不报错，
     *   只是"翻着翻着对不齐"。
     * ★ 穿透的判据是**行回调响没响**：纯展示表没有行手势，`focusedCell()` 也不会动
     *   ⇒ 拿它当判据是空转。夹具因此开了 `$tapProbe`，并且本方法末尾要反向点一次
     *   内容区，证明探针本身是活的（否则"0 次"只说明探针坏了）。
     */
    public function testTrackClickOnTablePagesByBodyHeightAndDoesNotReachContent(): void
    {
        $c = BoxConstraints::tight(new Size(320.0, 240.0));
        $app = new TableScrollApplication(100, true);
        $app->attach(new SurfaceProbe(), $c);
        $app->frame(16.0, $c);

        $box = $app->root()?->effectiveBoxOf(RenderTable::class);
        $page = $box instanceof RenderTable ? $box->pageStep(Axis::Vertical) : 0.0;
        $body = $box instanceof RenderTable ? $box->bodyHeight() : 0.0;

        check(
            'Table · 轨道：前提是行区比整盒矮（表头占掉一截）',
            $page > 0.0 && $page === $body && $page < 240.0,
            'page=' . $page . ' body=' . $body
        );

        // 竖向条带 x ∈ [311, 320]、y = 200 在行区且远在 thumb 下方
        $app->dispatchInput(PointerEvent::down(314.0, 200.0));
        $app->dispatchInput(PointerEvent::up(314.0, 200.0));
        $app->frame(17.0, $c);

        $now = $app->root()?->effectiveBoxOf(RenderTable::class);
        $offset = $now instanceof RenderTable ? $now->appliedOffset(Axis::Vertical) : -1.0;
        check(
            'Table · 轨道：点竖向空白处 ⇒ 翻一屏 = 行区高（不是整盒高）',
            \abs($offset - $page) < 0.51,
            'offset=' . $offset . ' page=' . $page
        );

        check(
            'Table · 轨道：轨道上的按下不穿透 ⇒ 条下那一行没收到行回调',
            $app->taps() === 0,
            'taps=' . $app->taps()
        );

        // 反方向：同样的按下落在内容区 ⇒ 探针必须响。缺这一条，"0 次"可能只是探针坏了。
        $app->dispatchInput(PointerEvent::down(150.0, 200.0));
        $app->dispatchInput(PointerEvent::up(150.0, 200.0));
        $app->frame(18.0, $c);
        check(
            'Table · 轨道：反方向 —— 点内容区确实会触发行回调（探针是活的）',
            $app->taps() === 1,
            'taps=' . $app->taps()
        );
    }

    /**
     * 外层条被内层"挡住"时仍可点：命中沿**整条父链**问，不是只问最近一个。
     *
     * ★ 内层装得下 ⇒ 它没有条，却盖在外层条的前面。只问最近一个 `Scrollable`
     *   就答"这里没有条"，而屏幕上画着外层那根 —— 表现为"条看得见、点不动"。
     */
    public function testOuterBarSurvivesInnerScrollableShadow(): void
    {
        $app = new BarShadowApplication();
        $app->attach(new SurfaceProbe(), self::constraints());
        $app->frame(16.0, self::constraints());

        $outer = $app->outerBox();
        $inner = $app->innerBox();
        $page = $outer?->pageStep(Axis::Vertical) ?? 0.0;
        $w = $outer?->size()?->width ?? 0.0;

        check(
            'Scroll · 轨道：前提是内层装得下（没条）且盖住外层右缘',
            $inner !== null && $inner->maxScroll(Axis::Vertical) === 0.0
                && ($inner->size()?->width ?? 0.0) >= $w - 4.0
                && ($inner->size()?->height ?? 0.0) >= 100.0,
            'inner=' . ($inner === null ? 'null' : \sprintf(
                'max=%.1f w=%.1f h=%.1f',
                $inner->maxScroll(Axis::Vertical),
                $inner->size()?->width ?? 0.0,
                $inner->size()?->height ?? 0.0
            )) . ' outerW=' . $w
        );

        self::clickBar($app, $w - 4.0, 100.0);
        $app->frame(17.0, self::constraints());

        $now = $app->outerBox()?->appliedOffset(Axis::Vertical) ?? -1.0;
        check(
            'Scroll · 轨道：外层条被内层挡住时仍可点（沿链问，不是只问最近一个）',
            \abs($now - $page) < 0.51,
            'now=' . $now . ' page=' . $page
        );
    }

}
