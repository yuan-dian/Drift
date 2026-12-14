<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Layout;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\Axis;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Input\CursorShape;
use Drift\Layout\RenderBox;
use Drift\Widget\Element;
use Drift\Widget\SizedBox;
use Drift\Widget\SplitHandle;
use Drift\Widget\SplitView;

/**
 * `SplitView`：比例 → 像素、下限夹取、拖动改比例。
 *
 * ★ 判据全部读**真实排出来的子盒尺寸**，不调 `splitMain()` 反推 —— 调它等于
 *   拿实现验实现（同源判据只会一起错）。
 * ★ 用固定尺寸的 `SizedBox` 做子，自然尺寸已知 ⇒ 无界主轴那条也能给绝对判据。
 */
final class SplitViewTest extends SmokeTestCase
{
    private static function laidOut(SplitView $view, BoxConstraints $c): RenderBox
    {
        $el = $view->createElement();
        $el->mount(null, smokeContext());
        $box = $el->effectiveBox();
        $box->layout($c);

        return $box;
    }

    /** @return array{float, float, float} first / divider / second 的主轴尺寸 */
    private static function mains(RenderBox $box, bool $horizontal = true): array
    {
        $children = $box->children();

        $of = static fn (RenderBox $child): float => $horizontal
            ? $child->size()->width
            : $child->size()->height;

        return [$of($children[0]), $of($children[1]), $of($children[2])];
    }

    private static function tight(float $w, float $h): BoxConstraints
    {
        return BoxConstraints::tight(new Size($w, $h));
    }

    /** 子树里有没有声明这根光标 */
    private static function declaresCursor(Element $el, CursorShape $shape): bool
    {
        if ($el->widget()->cursorShape() === $shape) {
            return true;
        }

        for ($i = 0, $n = $el->childCount(); $i < $n; ++$i) {
            $child = $el->childAt($i);
            if ($child !== null && self::declaresCursor($child, $shape)) {
                return true;
            }
        }

        return false;
    }

    /** 比例 0.3、总宽 1000、分隔条 6 ⇒ 可用 994 ⇒ 第一块 298.2、第二块 695.8 */
    public function testFractionSplitsAvailableMainAxis(): void
    {
        $box = self::laidOut(
            SplitView::make(SizedBox::make()->size(10.0, 10.0), SizedBox::make()->size(10.0, 10.0))
                ->fraction(0.3)
                ->dividerWidth(6.0),
            self::tight(1000.0, 400.0),
        );

        [$first, $divider, $second] = self::mains($box);

        check('SplitView · 第一块 = 0.3 × (1000 − 6)', \abs($first - 298.2) < 0.01, 'first=' . $first);
        check('SplitView · 分隔条 = 声明值', $divider === 6.0, 'divider=' . $divider);
        check('SplitView · 第二块吃剩余', \abs($second - 695.8) < 0.01, 'second=' . $second);
        check('SplitView · 三块相加 = 盒宽', \abs($box->size()->width - 1000.0) < 0.01, 'w=' . $box->size()->width);

        $this->flushChecks();
    }

    /** 比例想给 99.4，下限要 200 ⇒ 听下限（比例是意愿，下限是约束） */
    public function testMinFirstBeatsFraction(): void
    {
        $box = self::laidOut(
            SplitView::make(SizedBox::make()->size(10.0, 10.0), SizedBox::make()->size(10.0, 10.0))
                ->fraction(0.1)
                ->minFirst(200.0),
            self::tight(1000.0, 400.0),
        );

        [$first] = self::mains($box);

        check('SplitView · minFirst 抬到下限', \abs($first - 200.0) < 0.01, 'first=' . $first);

        $this->flushChecks();
    }

    /** 比例想给 894.6，第二块下限 300 ⇒ 第一块被压到 694 */
    public function testMinSecondCapsFirst(): void
    {
        $box = self::laidOut(
            SplitView::make(SizedBox::make()->size(10.0, 10.0), SizedBox::make()->size(10.0, 10.0))
                ->fraction(0.9)
                ->minSecond(300.0),
            self::tight(1000.0, 400.0),
        );

        [$first, , $second] = self::mains($box);

        check('SplitView · minSecond 倒推第一块上限', \abs($first - 694.0) < 0.01, 'first=' . $first);
        check('SplitView · 第二块拿满下限', \abs($second - 300.0) < 0.01, 'second=' . $second);

        $this->flushChecks();
    }

    /**
     * 窗口比两个下限之和还小：比例让位，第一块保住下限、第二块被压到 0，不报溢出。
     *
     * ★ 用**宽松**约束：紧约束会把盒宽 clamp 回授予值，于是"分配之和算错了"
     *   这条永远绿（`constrain()` 兜住了）。宽松约束下盒宽就是分配的结果。
     */
    public function testTooNarrowWindowDegradesWithoutOverflow(): void
    {
        $box = self::laidOut(
            SplitView::make(SizedBox::make()->size(10.0, 10.0), SizedBox::make()->size(10.0, 10.0))
                ->minFirst(200.0)
                ->minSecond(300.0),
            new BoxConstraints(0.0, 100.0, 0.0, 400.0),
        );

        [$first, $divider, $second] = self::mains($box);

        check('SplitView · 极窄时第一块吃满可用', \abs($first - 94.0) < 0.01, 'first=' . $first);
        check('SplitView · 极窄时第二块为 0', $second === 0.0, 'second=' . $second);
        check('SplitView · 宽松约束下盒宽 = 三块之和', \abs($box->size()->width - 100.0) < 0.01, 'w=' . $box->size()->width);
        check('SplitView · 分隔条仍占位', $divider === 6.0, 'divider=' . $divider);

        $this->flushChecks();
    }

    /** 主轴无界（放进 ScrollView）：比例没有分母，两块按自然尺寸排 */
    public function testUnboundedMainAxisFallsBackToNaturalSizes(): void
    {
        $box = self::laidOut(
            SplitView::make(SizedBox::make()->size(120.0, 10.0), SizedBox::make()->size(80.0, 10.0))
                ->dividerWidth(6.0),
            new BoxConstraints(0.0, \INF, 0.0, 400.0),
        );

        [$first, $divider, $second] = self::mains($box);

        check('SplitView · 无界时第一块取自然宽', $first === 120.0, 'first=' . $first);
        check('SplitView · 无界时第二块取自然宽', $second === 80.0, 'second=' . $second);
        check('SplitView · 无界时总宽 = 自然之和 + 条', \abs($box->size()->width - 206.0) < 0.01, 'w=' . $box->size()->width);
        check('SplitView · 无界时条仍是声明值', $divider === 6.0, 'divider=' . $divider);

        $this->flushChecks();
    }

    /** 拖动 100px ⇒ 比例 +100/994，且重排后第一块真变宽 */
    public function testNudgeConvertsPixelsToFraction(): void
    {
        $view = SplitView::make(SizedBox::make()->size(10.0, 10.0), SizedBox::make()->size(10.0, 10.0))
            ->fraction(0.3)
            ->dividerWidth(6.0);

        $box = self::laidOut($view, self::tight(1000.0, 400.0));

        $next = $box->nudge(100.0);
        $expect = 0.3 + 100.0 / 994.0;
        check('SplitView · nudge 按可用量换算比例', \abs($next - $expect) < 0.0001, 'next=' . $next);

        $box->layout(self::tight(1000.0, 400.0));
        [$first] = self::mains($box);
        check('SplitView · nudge 后重排真变宽', \abs($first - $expect * 994.0) < 0.01, 'first=' . $first);

        $box->endDrag();
        check('SplitView · 松手回到受控值', \abs($box->effectiveFraction() - 0.3) < 0.0001, 'f=' . $box->effectiveFraction());

        $this->flushChecks();
    }

    /** 下限夹住时 nudge 不越界 */
    public function testNudgeRespectsMinimums(): void
    {
        $box = self::laidOut(
            SplitView::make(SizedBox::make()->size(10.0, 10.0), SizedBox::make()->size(10.0, 10.0))
                ->fraction(0.5)
                ->minFirst(200.0)
                ->minSecond(300.0)
                ->dividerWidth(6.0),
            self::tight(1000.0, 400.0),
        );

        $box->nudge(-5000.0);
        $box->layout(self::tight(1000.0, 400.0));
        [$first] = self::mains($box);
        check('SplitView · 向左拖到底停在下限', \abs($first - 200.0) < 0.01, 'first=' . $first);

        $box->nudge(5000.0);
        $box->layout(self::tight(1000.0, 400.0));
        [$first] = self::mains($box);
        check('SplitView · 向右拖到底停在上限', \abs($first - 694.0) < 0.01, 'first=' . $first);

        $this->flushChecks();
    }

    /** 纵向：分配走高度，宽度铺满 */
    public function testVerticalAxisSplitsHeight(): void
    {
        $box = self::laidOut(
            SplitView::make(SizedBox::make()->size(10.0, 10.0), SizedBox::make()->size(10.0, 10.0))
                ->axis(Axis::Vertical)
                ->fraction(0.25)
                ->dividerWidth(6.0),
            self::tight(500.0, 800.0),
        );

        [$first, $divider, $second] = self::mains($box, false);

        check('SplitView · 纵向按高度分配', \abs($first - 198.5) < 0.01, 'first=' . $first);
        check('SplitView · 纵向分隔条高 = 声明值', $divider === 6.0, 'divider=' . $divider);
        check('SplitView · 纵向第二块吃剩余', \abs($second - 595.5) < 0.01, 'second=' . $second);
        check('SplitView · 纵向盒高 = 授予', \abs($box->size()->height - 800.0) < 0.01, 'h=' . $box->size()->height);

        $this->flushChecks();
    }

    /** 三块交叉轴同高（分隔条贯通的前提） */
    public function testCrossAxisIsFilled(): void
    {
        $box = self::laidOut(
            SplitView::make(SizedBox::make()->size(10.0, 10.0), SizedBox::make()->size(10.0, 10.0)),
            self::tight(1000.0, 400.0),
        );

        $heights = [];
        foreach ($box->children() as $child) {
            $heights[] = $child->size()->height;
        }

        check('SplitView · 三块同高', $heights === [400.0, 400.0, 400.0], 'heights=' . \implode(',', $heights));

        $this->flushChecks();
    }

    /**
     * 只改比例 ⇒ **必须复用同一个盒**。
     *
     * ★ 这条守的是"拖动不中断"：`ownsPress` 建立的指针捕获挂在盒上，比例若进了
     *   `matchesConfiguration()`，拖动期每帧造新盒 ⇒ 捕获留在旧盒 ⇒ 拖一下就停。
     */
    public function testFractionChangeReusesBox(): void
    {
        $view = SplitView::make(SizedBox::make()->size(10.0, 10.0), SizedBox::make()->size(10.0, 10.0))
            ->fraction(0.3);
        $ctx = smokeContext();
        $box = $view->createRenderObject($ctx);

        $view->fraction(0.5);
        $reused = $view->updateRenderObject($box, $ctx);

        check('SplitView · 只改比例 ⇒ 复用盒', $reused === true);
        check(
            'SplitView · 新比例已写进盒',
            \abs($box->effectiveFraction() - 0.5) < 0.0001,
            'f=' . $box->effectiveFraction(),
        );

        $this->flushChecks();
    }

    /** 配置（下限 / 轴 / 分隔条宽）变了 ⇒ 必须交回造新盒，否则新参数静默不生效 */
    public function testConfigChangeRebuildsBox(): void
    {
        $view = SplitView::make(SizedBox::make()->size(10.0, 10.0), SizedBox::make()->size(10.0, 10.0))
            ->minFirst(100.0);
        $ctx = smokeContext();
        $box = $view->createRenderObject($ctx);

        $view->minFirst(200.0);
        check('SplitView · 下限变了 ⇒ 造新盒', $view->updateRenderObject($box, $ctx) === false);

        $view2 = SplitView::make(SizedBox::make()->size(10.0, 10.0), SizedBox::make()->size(10.0, 10.0));
        $box2 = $view2->createRenderObject($ctx);
        $view2->axis(Axis::Vertical);
        check('SplitView · 轴变了 ⇒ 造新盒', $view2->updateRenderObject($box2, $ctx) === false);

        $this->flushChecks();
    }

    /**
     * 没有 `onChanged` ⇒ 分隔条整条交互链都不挂（不接拖动、不亮光标）。
     *
     * ★ 为什么不是"能拖但不写回"：`$dragFraction` 让拖动期跟手，松手却要交回
     *   `fraction` —— 没人接收就成了"拖得动、松手回弹"，比不能拖更像 bug。
     *   光标是"这里能拖"的承诺，不能空许。
     */
    public function testHandleIsInertWithoutHandler(): void
    {
        $bare = SplitView::make(SizedBox::make()->size(10.0, 10.0), SizedBox::make()->size(10.0, 10.0));
        $bareEl = $bare->createElement();
        $bareEl->mount(null, smokeContext());

        $handle = $bare->buildChildren(smokeContext())[1];
        check(
            'SplitView · 无 onChanged ⇒ 分隔条不接拖动',
            $handle instanceof SplitHandle && $handle->dragHandler() === null,
        );
        check(
            'SplitView · 无 onChanged ⇒ 子树里没有分隔条光标',
            !self::declaresCursor($bareEl, CursorShape::SizeWE),
        );

        $wired = SplitView::make(SizedBox::make()->size(10.0, 10.0), SizedBox::make()->size(10.0, 10.0))
            ->onChanged(static function (float $fraction): void {});
        $wiredEl = $wired->createElement();
        $wiredEl->mount(null, smokeContext());

        $handle2 = $wired->buildChildren(smokeContext())[1];
        check(
            'SplitView · 有 onChanged ⇒ 分隔条接拖动',
            $handle2 instanceof SplitHandle && $handle2->dragHandler() !== null,
        );
        check(
            'SplitView · 有 onChanged ⇒ 子树里有分隔条光标',
            self::declaresCursor($wiredEl, CursorShape::SizeWE),
        );

        $this->flushChecks();
    }
}
