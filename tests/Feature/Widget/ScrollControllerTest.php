<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Widget;

use Drift\Dev\Tests\Support\LazyFixtures;
use Drift\Dev\Tests\Support\ScrollFixtures;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\Axis;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Layout\RenderScrollView;
use Drift\Widget\Column;
use Drift\Widget\Element;
use Drift\Widget\ScrollController;
use Drift\Widget\ScrollView;
use Drift\Widget\SizedBox;

/**
 * `ScrollController`：读偏移、命令滚动、位置回调、解绑。
 *
 * 内容与视口取 `ScrollFixtures` 的规格：20 × 40 = 800 高，视口 200 ⇒ 上限 600。
 */
final class ScrollControllerTest extends SmokeTestCase
{
    private const MAX = 600.0;

    /** 挂一棵带控制器的纵向滚动视口，并跑一次布局 */
    private function mount(ScrollController $ctl): Element
    {
        $root = $this->widget($ctl)->createElement();
        $root->mount(null, smokeContext());
        $this->layout($root);

        return $root;
    }

    private function widget(ScrollController $ctl): ScrollView
    {
        $rows = [];
        for ($i = 0; $i < ScrollFixtures::ROWS; $i++) {
            $rows[] = SizedBox::make()->height(ScrollFixtures::ROW_EXTENT);
        }

        return ScrollView::make(Column::make()->children($rows))->controller($ctl);
    }

    private function layout(Element $root): void
    {
        $root->settle();
        $root->effectiveBox()?->layout(BoxConstraints::tight(new Size(320.0, 200.0)));
    }

    public function testReadsAndCommands(): void
    {
        $ctl = ScrollController::make();
        $root = $this->mount($ctl);

        check('ScrollController · 绑定后读得到上限（800 内容 − 200 视口）', $ctl->maxOffset() === self::MAX, (string) $ctl->maxOffset());
        check('ScrollController · 初始偏移为 0', $ctl->offset() === 0.0, (string) $ctl->offset());

        $ctl->jumpToBottom();
        check('ScrollController · jumpToBottom 落到上限', $ctl->offset() === self::MAX, (string) $ctl->offset());

        // 命令要真的作用到盒：只改 State 字段而没推给盒 = 界面不动
        $root->settle();
        $root->effectiveBox()?->layout(BoxConstraints::tight(new Size(320.0, 200.0)));
        check(
            'ScrollController · 盒子真的滚到底（appliedOffset = 上限）',
            $root->effectiveBoxOf(RenderScrollView::class)?->appliedOffset(Axis::Vertical) === self::MAX,
            (string) ($root->effectiveBoxOf(RenderScrollView::class)?->appliedOffset(Axis::Vertical) ?? -1.0),
        );

        $ctl->jumpToTop();
        check('ScrollController · jumpToTop 回到 0', $ctl->offset() === 0.0, (string) $ctl->offset());

        $this->flushChecks();
    }

    public function testJumpIsClampedByBox(): void
    {
        $ctl = ScrollController::make();
        $root = $this->mount($ctl);

        $ctl->jumpTo(1.0e9);
        check('ScrollController · 越界目标被夹到上限（不飞走）', $ctl->offset() === self::MAX, (string) $ctl->offset());

        $ctl->jumpTo(-500.0);
        check('ScrollController · 负目标被夹到 0', $ctl->offset() === 0.0, (string) $ctl->offset());

        $root->settle();

        $this->flushChecks();
    }

    public function testOnChangedDedupes(): void
    {
        $seen = [];
        $ctl = ScrollController::make()->onChanged(static function (float $offset, float $max) use (&$seen): void {
            $seen[] = [$offset, $max];
        });

        $this->mount($ctl);
        check('ScrollController · 绑定时报一次初始位置', $seen === [[0.0, 0.0]], json_encode($seen));

        $ctl->jumpTo(100.0);
        check('ScrollController · 滚动后回调带 (offset, max)', $seen === [[0.0, 0.0], [100.0, self::MAX]], json_encode($seen));

        // ★ 去重：滚动入口会宁可多调 sync()，同值不许重复回调
        $ctl->jumpTo(100.0);
        check('ScrollController · 同值不重复回调', \count($seen) === 2, json_encode($seen));

        $this->flushChecks();
    }

    public function testDetachOnUnmount(): void
    {
        $ctl = ScrollController::make();
        $root = $this->mount($ctl);
        $ctl->jumpTo(300.0);

        $root->unmount();
        check('ScrollController · 容器卸载后解绑（不读死盒）', $ctl->offset() === 0.0, (string) $ctl->offset());

        $this->flushChecks();
    }

    public function testNoControllerIsNoop(): void
    {
        $root = ScrollFixtures::vertical();
        $state = ScrollFixtures::stateOf($root);
        $state?->scrollBy(90.0);
        check('ScrollController · 不传控制器时滚动照旧', $state?->offset() === 90.0, (string) ($state?->offset() ?? -1.0));

        $root->unmount();

        $this->flushChecks();
    }

    /**
     * 换绑：同一个容器（Element / State 都复用）换一个新句柄。
     *
     * ★ 少这一条就是"重建时换句柄静默失效"：新句柄的 `target` 从未登记（读到恒 0、
     *   命令石沉大海），旧句柄还挂在活着的容器上 —— 两头都不报错。
     */
    public function testSwappingControllerRebinds(): void
    {
        $ctlA = ScrollController::make();
        $root = $this->mount($ctlA);
        $ctlA->jumpTo(240.0);
        check('ScrollController · 换绑前旧句柄在工作（判据不是空转）', $ctlA->offset() === 240.0, (string) $ctlA->offset());

        $seenB = [];
        $ctlB = ScrollController::make()->onChanged(static function (float $offset, float $max) use (&$seenB): void {
            $seenB[] = $offset;
        });

        // 同类同 key ⇒ 复用 Element，State 不换，只换描述
        $root->update($this->widget($ctlB));
        $this->layout($root);

        check(
            'ScrollController · 换绑后新句柄读到真值（不是恒 0）',
            $ctlB->offset() === 240.0 && $ctlB->maxOffset() === self::MAX,
            'offset=' . $ctlB->offset() . ' max=' . $ctlB->maxOffset(),
        );
        check('ScrollController · 换绑即报一次当前偏移', $seenB === [240.0], json_encode($seenB));
        check(
            'ScrollController · 换绑后旧句柄已解绑（读 0，不是读活着的容器）',
            $ctlA->offset() === 0.0 && $ctlA->maxOffset() === 0.0,
            'offset=' . $ctlA->offset() . ' max=' . $ctlA->maxOffset(),
        );

        $ctlB->jumpToTop();
        check('ScrollController · 换绑后命令作用到新句柄', $ctlB->offset() === 0.0, (string) $ctlB->offset());

        $this->flushChecks();
    }

    /**
     * 一个句柄只服务一个容器（后者覆盖前者）。
     *
     * ★ 不断言"先绑的那个不再回调"：回调值一律取自 `target`，串台本来就不可能 ——
     *   写成断言只会是一条永远绿的空转判据（变异过，咬不红）。
     */
    public function testOneControllerServesOneContainer(): void
    {
        $ctl = ScrollController::make();

        $first = $this->mount($ctl);
        $this->mount($ctl);   // 后绑 ⇒ 覆盖

        $ctl->jumpTo(120.0);
        check('ScrollController · 命令只到后绑的那个容器', $ctl->offset() === 120.0, (string) $ctl->offset());

        $state = ScrollFixtures::stateOf($first);
        $state?->scrollBy(80.0);
        check(
            'ScrollController · 被覆盖的那个容器自己照样能滚（换绑不误伤它）',
            $state?->offset() === 80.0,
            (string) ($state?->offset() ?? -1.0),
        );

        $this->flushChecks();
    }

    /**
     * 列表的换绑（`LazyListState::didUpdateWidget` 里还有锚点还原，换绑不能把它挤掉）。
     */
    public function testSwappingControllerOnLazyListRebinds(): void
    {
        $ctlA = ScrollController::make();
        $root = LazyFixtures::mount(LazyFixtures::column(20, 40.0)->controller($ctlA));
        $ctlA->jumpTo(200.0);
        check('ScrollController · 列表换绑前旧句柄在工作（判据不是空转）', $ctlA->offset() === 200.0, (string) $ctlA->offset());

        $seenB = [];
        $ctlB = ScrollController::make()->onChanged(static function (float $offset, float $max) use (&$seenB): void {
            $seenB[] = $offset;
        });

        $root->update(LazyFixtures::column(20, 40.0)->controller($ctlB));
        LazyFixtures::settle($root);

        check('ScrollController · 列表换绑后新句柄读到真值（不是恒 0）', $ctlB->offset() === 200.0, (string) $ctlB->offset());
        check('ScrollController · 列表换绑即报一次当前偏移', $seenB === [200.0], json_encode($seenB));
        check('ScrollController · 列表换绑后旧句柄已解绑', $ctlA->offset() === 0.0, (string) $ctlA->offset());

        $this->flushChecks();
    }
}
