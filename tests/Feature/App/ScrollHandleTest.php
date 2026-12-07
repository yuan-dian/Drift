<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\App;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\Axis;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Layout\RenderTable;
use Drift\Widget\Element;
use Drift\Widget\ScrollController;
use Drift\Widget\Table\Table;
use Drift\Widget\Table\TableColumn;
use Drift\Widget\Table\TableColumnWidth;
use Drift\Widget\TextArea;
use Drift\Widget\Widget;

/**
 * `ScrollController` 挂到**表格**与**多行框**上（A155）。
 *
 * 句柄是 `@api`，但一直只服务 `ScrollView` / `LazyList`：那两个实现了
 * `ScrollMetrics`（"有绝对位置"），`Table` / `TextArea` 只实现 `Scrollable`
 * （"收到 Δ 怎么办"）⇒ 应用要"日志表格自动滚到底"只能伸手进 State。
 *
 * 三条判据：① 挂上之后 `maxOffset()` 读得到真值；② `jumpToBottom()` 真的把
 * 偏移推到上限（落在**盒**上，不只是 State 字段）；③ `onChanged` 收到新偏移 ——
 * 缺 ③ 的话，"滚了但没人知道"照样绿。
 */
final class ScrollHandleTest extends SmokeTestCase
{
    private static function constraints(): BoxConstraints
    {
        return BoxConstraints::tight(new Size(320.0, 240.0));
    }

    private static function mount(Widget $widget): Element
    {
        $el = $widget->createElement();
        $el->mount(null, smokeContext());
        $el->settle();
        $el->effectiveBox()?->layout(self::constraints());

        return $el;
    }

    /** 换描述之后重排一次（新盒还没有几何） */
    private static function relayout(Element $el): void
    {
        $el->settle();
        $el->effectiveBox()?->layout(self::constraints());
    }

    private static function table(ScrollController $ctl): Table
    {
        $rows = [];
        for ($i = 1; $i <= 100; ++$i) {
            $rows[] = ['id' => $i, 'name' => '用户 ' . $i];
        }

        return Table::make([
            TableColumn::make('id', 'ID')->field('id')->width(TableColumnWidth::fixed(300.0)),
            TableColumn::make('name', '姓名')->field('name')->width(TableColumnWidth::fixed(300.0)),
        ], $rows)
            ->keyOf(static fn(array $row): int => (int) $row['id'])
            ->rowHeight(40.0)
            ->headerHeight(32.0)
            ->controller($ctl);
    }

    private static function area(ScrollController $ctl): TextArea
    {
        $lines = [];
        for ($i = 0; $i < 40; ++$i) {
            $lines[] = 'line ' . $i;
        }

        return TextArea::make()->value(implode("\n", $lines))->lines(5)->controller($ctl);
    }

    public function testTableControllerJumpsToBottom(): void
    {
        $ctl = ScrollController::make();
        $seen = [];
        $ctl->onChanged(static function (float $offset, float $max) use (&$seen): void {
            $seen[] = $offset;
        });

        $el = self::mount(self::table($ctl));
        $max = $ctl->maxOffset();

        check(
            '句柄 · 表格：挂上之后 maxOffset 是真值（100 行 × 40 − 行区 208）',
            abs($max - 3792.0) < 1.0 && $ctl->offset() === 0.0,
            'max=' . $max . ' offset=' . $ctl->offset()
        );

        $ctl->jumpToBottom();
        $box = $el->effectiveBoxOf(RenderTable::class);
        $applied = $box instanceof RenderTable ? $box->appliedOffset(Axis::Vertical) : -1.0;
        check(
            '句柄 · 表格：jumpToBottom ⇒ 偏移落到上限，且落在盒上（不只是 State 字段）',
            abs($ctl->offset() - $max) < 0.51 && abs($applied - $max) < 0.51,
            'offset=' . $ctl->offset() . ' applied=' . $applied . ' max=' . $max
        );

        $last = $seen === [] ? -1.0 : $seen[\count($seen) - 1];
        check(
            '句柄 · 表格：onChanged 收到新偏移（滚了但没人知道不算通）',
            abs($last - $max) < 0.51,
            'last=' . $last . ' max=' . $max
        );

        // 反方向：句柄不是单向棘轮，回顶要真的回到 0
        $ctl->jumpToTop();
        check(
            '句柄 · 表格：jumpToTop ⇒ 回到 0（不是只朝一个方向生效）',
            $ctl->offset() === 0.0,
            'offset=' . $ctl->offset()
        );
    }

    public function testTextAreaControllerJumpsToBottom(): void
    {
        $ctl = ScrollController::make();
        self::mount(self::area($ctl));
        $max = $ctl->maxOffset();

        check(
            '句柄 · 多行框：挂上之后 maxOffset > 0（内容比 5 行长）',
            $max > 0.0,
            'max=' . $max
        );

        $ctl->jumpToBottom();
        check(
            '句柄 · 多行框：jumpToBottom ⇒ 偏移落到上限',
            abs($ctl->offset() - $max) < 0.51,
            'offset=' . $ctl->offset() . ' max=' . $max
        );
    }

    /**
     * 换绑（表格走的是与 `ScrollView` 同一份 `ScrollControllerHost`，但挂载点是本类）。
     * 少 `didUpdateWidget` 那一处：新句柄读到恒 0，旧句柄继续收通知。
     */
    public function testSwappingControllerOnTableRebinds(): void
    {
        $ctlA = ScrollController::make();

        $el = self::mount(self::table($ctlA));
        $ctlA->jumpToBottom();
        $bottom = $ctlA->offset();
        check('句柄 · 表格换绑前旧句柄在工作（判据不是空转）', $bottom > 0.0, 'offset=' . $bottom);

        $seenB = [];
        $ctlB = ScrollController::make();
        $ctlB->onChanged(static function (float $offset, float $max) use (&$seenB): void {
            $seenB[] = $offset;
        });

        $el->update(self::table($ctlB));   // 同类同 key ⇒ 复用 Element，State 不换
        self::relayout($el);

        check(
            '句柄 · 表格换绑后新句柄读到真值（不是恒 0）',
            abs($ctlB->offset() - $bottom) < 0.51 && abs($ctlB->maxOffset() - $bottom) < 1.0,
            'offset=' . $ctlB->offset() . ' max=' . $ctlB->maxOffset() . ' bottom=' . $bottom
        );
        check('句柄 · 表格换绑即报一次当前偏移', $seenB === [$bottom], json_encode($seenB));
        check(
            '句柄 · 表格换绑后旧句柄已解绑（读 0，不是读活着的容器）',
            $ctlA->offset() === 0.0 && $ctlA->maxOffset() === 0.0,
            'offset=' . $ctlA->offset() . ' max=' . $ctlA->maxOffset()
        );

        $ctlB->jumpToTop();
        check('句柄 · 表格换绑后命令作用到新句柄', $ctlB->offset() === 0.0, 'offset=' . $ctlB->offset());
    }

    /** 多行框的换绑：`didUpdateWidget` 必须链到 `EditableTextState`（否则受控值不再跟新描述） */
    public function testSwappingControllerOnTextAreaRebinds(): void
    {
        $ctlA = ScrollController::make();
        $el = self::mount(self::area($ctlA));
        $ctlA->jumpTo(100.0);
        check('句柄 · 多行框换绑前旧句柄在工作（判据不是空转）', abs($ctlA->offset() - 100.0) < 0.51, 'offset=' . $ctlA->offset());

        $seenB = [];
        $ctlB = ScrollController::make();
        $ctlB->onChanged(static function (float $offset, float $max) use (&$seenB): void {
            $seenB[] = $offset;
        });

        $el->update(self::area($ctlB));
        self::relayout($el);

        check(
            '句柄 · 多行框换绑后新句柄读到真值（不是恒 0）',
            abs($ctlB->offset() - 100.0) < 0.51,
            'offset=' . $ctlB->offset()
        );
        check('句柄 · 多行框换绑即报一次当前偏移', \count($seenB) === 1, json_encode($seenB));
        check(
            '句柄 · 多行框换绑后旧句柄已解绑（读 0，不是读活着的容器）',
            $ctlA->offset() === 0.0,
            'offset=' . $ctlA->offset()
        );

        $ctlB->jumpToTop();
        check('句柄 · 多行框换绑后命令作用到新句柄', $ctlB->offset() === 0.0, 'offset=' . $ctlB->offset());
    }
}
