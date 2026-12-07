<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\App;

use Drift\Dev\Smoke\App\NestedScrollApplication;
use Drift\Dev\Smoke\Frame\SurfaceProbe;
use Drift\Dev\Smoke\Layout\SolidBox;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\Axis;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Input\KeyChord;
use Drift\Input\KeyEvent;
use Drift\Input\ScrollEvent;
use Drift\Layout\RenderBox;
use Drift\Layout\RenderScrollView;
use Drift\Rendering\Color;

/**
 * 滚动链：滚轮与焦点显现都沿父链走到**真能动的那一个**，而不是"最近的那一个"。
 *
 * ## 被钉住的缺陷
 *
 * 旧口径是"只滚最近的 `Scrollable`"。内层**装得下**（`maxScroll == 0`）或
 * 已经**滚到头**时，最近的那个收下这笔增量却什么都不做 —— 用户看到的是一片
 * 死区：表单页里的短列表、滚到底的表格，轮子转它不动、页面也不动。
 * 命中的祖先视口同样罩着这个坐标，所以"内层不动就换外层"不抢它的活。
 *
 * ## 为什么判据落在"外层偏移"
 *
 * 缺陷的形态是"两层都不动"，而"内层不动"本身在旧实现下**也是对的**
 * （它本来就动不了）⇒ 只看内层的话新旧两版都绿。只有"外层动了"能分开两版。
 *
 * ★ 每条用例都先断言夹具的前提（② 真的装得下 / ③ 真的能滚），否则夹具
 *   铺错了（比如 `SizedBox` 忘了给高）会变成"两层都不动" ⇒ 用例在测空气。
 */
final class ScrollChainTest extends SmokeTestCase
{
    private const W = 300.0;

    private const H = 200.0;

    /** 滚轮一格（`InputRouter::WHEEL_NOTCH_PX`）——判据钉住**每格**的量，不是"变了" */
    private const NOTCH = 48.0;

    private float $clock = 16.0;

    private static function constraints(): BoxConstraints
    {
        return BoxConstraints::tight(new Size(self::W, self::H));
    }

    private function open(): NestedScrollApplication
    {
        $app = new NestedScrollApplication();
        $app->attach(new SurfaceProbe(), self::constraints());
        $app->frame($this->clock, self::constraints());

        return $app;
    }

    /** 盒中心（滚轮坐标按视口算，随外层滚动一起漂 ⇒ 每次现取，不缓存） */
    private static function centreOf(?RenderBox $box): array
    {
        if ($box === null) {
            return [0.0, 0.0];
        }
        [$x, $y] = RenderBox::absoluteOrigin($box);
        $size = $box->size();

        return [$x + ($size?->width ?? 0.0) / 2.0, $y + ($size?->height ?? 0.0) / 2.0];
    }

    private static function originY(?RenderBox $box): ?float
    {
        return $box === null ? null : RenderBox::absoluteOrigin($box)[1];
    }

    private static function vertical(?RenderScrollView $box): float
    {
        return $box === null ? -1.0 : $box->appliedOffset(Axis::Vertical);
    }

    /** 发一格滚轮并把动画跑到收口 */
    private function wheel(NestedScrollApplication $app, float $x, float $y): void
    {
        $app->dispatchInput(ScrollEvent::make($x, $y, 1.0));
        pumpScroll($app, self::constraints(), $this->clock);
    }

    /**
     * ★ 主场景：内层**装得下**（`maxScroll == 0`）⇒ 轮子必须交给外层。
     *
     * 旧实现下这条是死的：短列表收下增量、`ScrollLane::move()` 在 `next === offset`
     * 时早退 ⇒ 连一帧都不标，外层永远不动，用户以为页面卡住了。
     */
    public function testShortInnerHandsTheWheelToTheOuter(): void
    {
        $app = $this->open();
        $short = $app->shortBox();
        check(
            '滚动链 · 夹具：② 装得下（maxScroll == 0 ⇒ 它自己滚不动）',
            $short !== null && $short->maxScroll(Axis::Vertical) === 0.0,
            'max=' . ($short === null ? 'null' : (string) $short->maxScroll(Axis::Vertical)),
        );

        [$x, $y] = self::centreOf($short);
        $this->wheel($app, $x, $y);

        check(
            '滚动链 · 短列表不吞轮 ⇒ 外层滚一格 ' . self::NOTCH,
            self::vertical($app->outerBox()) === self::NOTCH,
            'outer=' . self::vertical($app->outerBox()),
        );
        check(
            '滚动链 · 短列表自己不动（装得下 ⇒ 本来也动不了）',
            self::vertical($app->shortBox()) === 0.0,
            'short=' . self::vertical($app->shortBox()),
        );
    }

    /**
     * ★ 反方向：内层**还能动**时，外层一格都不许动。
     *
     * 没有这条，把 `canScrollBy()` 写成恒 `false`（"永远交给外层"）也能让上一条绿 ——
     * 那就是把"滚动链"做成了"外层吞掉一切"。
     */
    public function testInnerScrollsBeforeTheOuter(): void
    {
        $app = $this->open();
        $tall = $app->tallBox();
        check(
            '滚动链 · 夹具：③ 真能滚（maxScroll > 100）',
            $tall !== null && $tall->maxScroll(Axis::Vertical) > 100.0,
            'max=' . ($tall === null ? 'null' : (string) $tall->maxScroll(Axis::Vertical)),
        );

        [$x, $y] = self::centreOf($tall);
        $this->wheel($app, $x, $y);

        check(
            '滚动链 · 内层还能动 ⇒ 只滚内层一格',
            self::vertical($app->tallBox()) === self::NOTCH,
            'tall=' . self::vertical($app->tallBox()),
        );
        check(
            '滚动链 · 内层还能动 ⇒ 外层纹丝不动（不抢内层的活）',
            self::vertical($app->outerBox()) === 0.0,
            'outer=' . self::vertical($app->outerBox()),
        );
    }

    /**
     * ★ 到头那一刻：顶到底的那一笔仍归内层（它在当时还能动），**下一笔**才换外层。
     *
     * ★ 这一条同时钉住"链是逐笔判的"：不是"一旦顶到过底就永久让位"。
     */
    public function testInnerAtBoundaryHandsOverOnTheNextNotch(): void
    {
        $app = $this->open();
        $max = $app->tallBox()?->maxScroll(Axis::Vertical) ?? 0.0;
        [$x, $y] = self::centreOf($app->tallBox());

        // 一大笔：内层当时还能动 ⇒ 归内层，一路顶到 max
        $app->dispatchInput(ScrollEvent::make($x, $y, 1.0e6));
        pumpScroll($app, self::constraints(), $this->clock);
        check(
            '滚动链 · 顶到底（内层 applied == max）',
            self::vertical($app->tallBox()) === $max && $max > 0.0,
            'tall=' . self::vertical($app->tallBox()) . ' max=' . $max,
        );
        check(
            '滚动链 · 顶到底的那一笔仍归内层（外层还没动）',
            self::vertical($app->outerBox()) === 0.0,
            'outer=' . self::vertical($app->outerBox()),
        );

        // 下一格：内层已在边界 ⇒ 换外层
        [$x2, $y2] = self::centreOf($app->tallBox());
        $this->wheel($app, $x2, $y2);
        check(
            '滚动链 · 内层到头 ⇒ 下一格交给外层',
            self::vertical($app->outerBox()) === self::NOTCH,
            'outer=' . self::vertical($app->outerBox()),
        );
        check(
            '滚动链 · 内层停在 max（不越界、也不回弹）',
            self::vertical($app->tallBox()) === $max,
            'tall=' . self::vertical($app->tallBox()) . ' max=' . $max,
        );
    }

    /**
     * ★ 三态判据本身：`null`（盒没排过）与 `false`（真到头）必须分得开。
     *
     * 混同的代价是"首帧前的滚轮"被当成"内层装得下"⇒ 越过内层滚到外层上，
     * 而且**不报错**：那一帧用户看到的是一次莫名其妙的跳跃。
     */
    public function testCanScrollByIsThreeState(): void
    {
        $box = new RenderScrollView(0.0, Color::fromRgb(0xFF, 0x00, 0xFF), true);

        check(
            '滚动链 · 没排过 ⇒ null（"还不知道"，不是"装得下"）',
            $box->canScrollBy(Axis::Vertical, 1.0) === null,
            'got=' . \var_export($box->canScrollBy(Axis::Vertical, 1.0), true),
        );

        $box->setChild(new SolidBox(new Size(100.0, 1000.0), 100.0, 1000.0));
        $box->layout(new BoxConstraints(0.0, 100.0, 0.0, 300.0));

        check(
            '滚动链 · 排过、偏移在 0 ⇒ 向下能滚（true）',
            $box->canScrollBy(Axis::Vertical, 1.0) === true,
            'got=' . \var_export($box->canScrollBy(Axis::Vertical, 1.0), true),
        );
        check(
            '滚动链 · 排过、偏移在 0 ⇒ 向上到头（false）',
            $box->canScrollBy(Axis::Vertical, -1.0) === false,
            'got=' . \var_export($box->canScrollBy(Axis::Vertical, -1.0), true),
        );
        check(
            '滚动链 · 横轴不适用 ⇒ false（单轴视口接不了）',
            $box->canScrollBy(Axis::Horizontal, 1.0) === false,
            'got=' . \var_export($box->canScrollBy(Axis::Horizontal, 1.0), true),
        );

        $box->setScrollOffset(Axis::Vertical, 700.0);
        check(
            '滚动链 · 偏移贴底 ⇒ 向下到头（false）',
            $box->canScrollBy(Axis::Vertical, 1.0) === false,
            'got=' . \var_export($box->canScrollBy(Axis::Vertical, 1.0), true),
        );
        check(
            '滚动链 · 偏移贴底 ⇒ 向上能滚（true）',
            $box->canScrollBy(Axis::Vertical, -1.0) === true,
            'got=' . \var_export($box->canScrollBy(Axis::Vertical, -1.0), true),
        );
    }

    /**
     * ★ 焦点显现也要**逐层**：焦点在折叠线下的列表里，只滚最近一层的话
     *   焦点框画在屏幕外，按 Tab 看起来"焦点消失了"。
     *
     * 判据落在**内层盒的绝对 y**：它从折叠线下（≥ 视口高）走进视口。
     */
    public function testFocusRevealBringsTheOuterAlong(): void
    {
        $app = $this->open();
        $before = self::originY($app->deepBox());
        check(
            '滚动链 · 夹具：④ 在折叠线下（绝对 y ≥ 视口高 ' . self::H . '）',
            $before !== null && $before >= self::H,
            'y=' . ($before ?? -1.0),
        );

        $app->dispatchInput(KeyEvent::down(KeyChord::make('Tab')));
        $this->clock += 16.0;
        $app->frame($this->clock, self::constraints());

        $after = self::originY($app->deepBox());
        check(
            '滚动链 · Tab 进折叠线下的列表 ⇒ 外层把它带进视口（绝对 y < 视口高）',
            $after !== null && $after >= 0.0 && $after < self::H,
            'y=' . ($after ?? -1.0),
        );
        check(
            '滚动链 · 带进视口后外层确实滚了（不是内层自己挪的）',
            self::vertical($app->outerBox()) > 0.0,
            'outer=' . self::vertical($app->outerBox()),
        );
    }
}
