<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Table;

use Drift\Dev\Bench\FrameTaxApp;
use Drift\Dev\Smoke\Frame\SurfaceProbe;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Input\KeyChord;
use Drift\Input\KeyEvent;
use Drift\Widget\Table\TableState;
use Drift\Widget\Widget;

/**
 * `Ctrl+X` 的非编辑态落点（A103）：与 C 同源的 TSV，另交一份待清格身份。
 *
 * ★ 对照组（不声明 `onCut()`）必需：没有它，"控件偷偷吞键"也能让第一条绿。
 * ★ 编辑态那条也是必需的：编辑中 `handleFocusKey()` 整个转 `editKey()`，
 *   块剪切绝不能越过编辑会话把选区清掉。
 */
final class CutTest extends SmokeTestCase
{
    private float $clock = 40.0;

    /** @return array{0: FrameTaxApp, 1: CutPage, 2: TableState} */
    private function mount(bool $withCut = true): array
    {
        $page = new CutPage($withCut);
        $tight = BoxConstraints::tight(new Size(Fixtures::VIEW_W, Fixtures::VIEW_H));
        $app = new FrameTaxApp(static fn(): Widget => $page->host());

        $surface = new SurfaceProbe();
        $surface->resize((int) Fixtures::VIEW_W, (int) Fixtures::VIEW_H, 1.0);
        $app->attach($surface, $tight);
        $app->frame(16.0, $tight);

        $app->focus()?->focusNext();
        $this->tick($app);

        $state = $app->focus()?->focusedState();
        self::assertInstanceOf(TableState::class, $state, '焦点没落到表格');

        return [$app, $page, $state];
    }

    private function tick(FrameTaxApp $app): void
    {
        $this->clock += 1.0;
        $app->frame($this->clock, Fixtures::tight());
    }

    public function testCutReportsTsvAndCellKeys(): void
    {
        [$app, $page] = $this->mount();

        $app->dispatchInput(KeyEvent::down(KeyChord::ctrl('X')), 1000.0);
        $this->tick($app);

        $sink = $page->sink;
        check('剪切：控件吃了 Ctrl+X 并上报一次', $sink->count === 1, 'count=' . $sink->count);
        check(
            '剪切：TSV 是选区包围盒（id..name 两列，未选中的 city 不占位）',
            $sink->tsv === "0\t用户 0\n1\t用户 1",
            'tsv=' . \json_encode($sink->tsv, \JSON_UNESCAPED_UNICODE),
        );
        check(
            '剪切：待清格只列真正选中的列（与 TSV 的"包围盒"仍有意不对称：TSV 要保列位，清格只要真选中的）',
            $sink->cells === [0 => ['id', 'name'], 1 => ['id', 'name']],
            'cells=' . \json_encode($sink->cells, \JSON_UNESCAPED_UNICODE),
        );

        $this->flushChecks();
    }

    public function testCutWithoutHandlerFallsThrough(): void
    {
        [$app, $page] = $this->mount(false);

        $app->dispatchInput(KeyEvent::down(KeyChord::ctrl('X')), 1000.0);
        $this->tick($app);

        check(
            '剪切 · 对照：没声明 onCut() ⇒ 一个字节都不上报（键原样放行）',
            $page->sink->count === 0,
            'count=' . $page->sink->count,
        );

        $this->flushChecks();
    }

    public function testEditingCellStillTakesCut(): void
    {
        [$app, $page, $state] = $this->mount();

        // 光标移到「姓名」列（可编辑）再进编辑：F2 是进出编辑的开关键。
        $app->dispatchInput(KeyEvent::down(KeyChord::right()), 1000.0);
        $app->dispatchInput(KeyEvent::down(KeyChord::f(2)), 1001.0);
        $this->tick($app);

        check('剪切 · 编辑态：F2 真的进了编辑会话', $state->isEditing(), 'editing=' . ($state->isEditing() ? 'y' : 'n'));

        $app->dispatchInput(KeyEvent::down(KeyChord::ctrl('X')), 1002.0);
        $this->tick($app);

        check(
            '剪切 · 编辑态：键归草稿，**不走**表格块剪切（两条路互斥）',
            $page->sink->count === 0,
            'count=' . $page->sink->count,
        );

        $this->flushChecks();
    }
}
