<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Table;

use Drift\Dev\Bench\FrameTaxApp;
use Drift\Dev\Smoke\App\FakeClipboard;
use Drift\Dev\Smoke\Frame\SurfaceProbe;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Input\KeyChord;
use Drift\Input\KeyEvent;
use Drift\Platform\Clipboard;
use Drift\Widget\Table\TableState;
use Drift\Widget\Widget;

/**
 * `Ctrl+V` 的第二个落点：**有选区但没在编辑单元格**时，剪贴板文本归表格（A102）。
 *
 * ★ 为什么需要这条判据：编辑命令环原先唯一门控是 `editingText()`（`isEditing()`），
 *   网格大多数时候没在编辑任何单元格 ⇒ `Ctrl+V` 环放行、键表里没有 V、落到加速键，
 *   **什么都不会发生且没有任何东西变红**。这里从真实键盘事件取证。
 * ★ 对照组（不声明 `onPaste()`）是必需的一半：没有它，"控件偷偷吞键"这种坏实现
 *   也能让第一条绿。
 */
final class PasteTest extends SmokeTestCase
{
    private float $clock = 40.0;

    /** @return array{0: FrameTaxApp, 1: PastePage, 2: TableState} */
    private function mount(
        string $clipboard = '',
        bool $withPaste = true,
        bool $rowBehavior = false,
        bool $sortable = false,
    ): array {
        $page = new PastePage($withPaste, $rowBehavior, $sortable);
        $tight = BoxConstraints::tight(new Size(Fixtures::VIEW_W, Fixtures::VIEW_H));
        $app = new FrameTaxApp(static fn(): Widget => $page->host());

        $clip = new FakeClipboard();
        $clip->write([Clipboard::TEXT => $clipboard]);
        $app->scope()->setClipboard($clip);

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

    public function testPasteBlockLandsOnFocusedCell(): void
    {
        [$app, $page] = $this->mount("新A\t新B\n新C\t新D");

        $app->dispatchInput(KeyEvent::down(KeyChord::ctrl('V')), 1000.0);
        $this->tick($app);

        $sink = $page->sink;
        check('粘贴：控件吃了 Ctrl+V 并上报一次', $sink->count === 1, 'count=' . $sink->count);
        check(
            '粘贴：TSV 拆成矩形（2 行 × 2 格，按 \\n / \\t）',
            $sink->block === [['新A', '新B'], ['新C', '新D']],
            'block=' . \json_encode($sink->block, \JSON_UNESCAPED_UNICODE),
        );
        check(
            '粘贴：左上角落在光标格（行 key 0 / 列 key id）',
            $sink->row === 0 && $sink->col === 'id',
            'row=' . \json_encode($sink->row) . ' col=' . \json_encode($sink->col),
        );

        $this->flushChecks();
    }

    /**
     * 落点跟着**光标**走，不跟扩选锚点走。
     *
     * ★ 这条专打"半条路径对"的 bug：鼠标点过就刷新锚点 ⇒ 手感上看不出来；
     *   纯键盘 Shift 扩选后再移光标，旧实现会粘在扩选起点。
     */
    public function testPasteFollowsCursorNotStaleAnchor(): void
    {
        [$app, $page] = $this->mount("甲\t乙");

        // Shift+Right 落锚 (0, id) 并把光标带到 name；再按一次 Right 到 city，锚点不动。
        $app->dispatchInput(KeyEvent::down(KeyChord::shift('Right')), 1000.0);
        $app->dispatchInput(KeyEvent::down(KeyChord::right()), 1001.0);
        $this->tick($app);

        $app->dispatchInput(KeyEvent::down(KeyChord::ctrl('V')), 1002.0);
        $this->tick($app);

        check(
            '粘贴：落点是移动后的光标格（city），不是扩选锚点（id）',
            $page->sink->row === 0 && $page->sink->col === 'city',
            'row=' . \json_encode($page->sink->row) . ' col=' . \json_encode($page->sink->col),
        );

        $this->flushChecks();
    }

    /**
     * 整行行为下粘贴仍要报列 key。
     *
     * ★ 旧实现借锚点算列，而锚点在 `Rows` 行为下**恒为 `null`** ⇒ 最常用的表格模式里
     *   应用永远不知道"从哪一列开始"，只能猜第一列。
     */
    public function testPasteReportsColumnUnderRowBehavior(): void
    {
        [$app, $page] = $this->mount('甲', rowBehavior: true);

        $app->dispatchInput(KeyEvent::down(KeyChord::right()), 1000.0);
        $app->dispatchInput(KeyEvent::down(KeyChord::right()), 1001.0);
        $this->tick($app);

        $app->dispatchInput(KeyEvent::down(KeyChord::ctrl('V')), 1002.0);
        $this->tick($app);

        check(
            '粘贴 · 整行行为：列 key 照报（city）',
            $page->sink->count === 1 && $page->sink->col === 'city',
            'count=' . $page->sink->count . ' col=' . \json_encode($page->sink->col),
        );

        $this->flushChecks();
    }

    /** 光标在表头 ⇒ 没有数据落点，键原样放行（否则"按了没反应"且无从察觉）。 */
    public function testPasteInHeaderFallsThrough(): void
    {
        [$app, $page, $state] = $this->mount('甲', sortable: true);

        $app->dispatchInput(KeyEvent::down(KeyChord::up()), 1000.0);
        $this->tick($app);
        check('粘贴 · 表头：Up 真进了表头', $state->headerFocusedColumn() !== null, 'headerCol 为空');

        $app->dispatchInput(KeyEvent::down(KeyChord::ctrl('V')), 1002.0);
        $this->tick($app);

        check(
            '粘贴 · 表头：一个字节都不上报（键放行）',
            $page->sink->count === 0,
            'count=' . $page->sink->count,
        );

        $this->flushChecks();
    }

    public function testPasteNormalizesCrlfAndTrailingNewline(): void
    {
        [$app, $page] = $this->mount("甲\t乙\r\n丙\t丁\r\n");

        $app->dispatchInput(KeyEvent::down(KeyChord::ctrl('V')), 1000.0);
        $this->tick($app);

        check(
            '粘贴：CRLF 归一、末尾换行不产生空行',
            $page->sink->block === [['甲', '乙'], ['丙', '丁']],
            'block=' . \json_encode($page->sink->block, \JSON_UNESCAPED_UNICODE),
        );

        $this->flushChecks();
    }

    public function testPasteWithoutHandlerFallsThrough(): void
    {
        [$app, $page] = $this->mount("新A\t新B", false);

        $app->dispatchInput(KeyEvent::down(KeyChord::ctrl('V')), 1000.0);
        $this->tick($app);

        check(
            '粘贴 · 对照：没声明 onPaste() ⇒ 一个字节都不上报（键原样放行）',
            $page->sink->count === 0,
            'count=' . $page->sink->count,
        );

        $this->flushChecks();
    }

    public function testEditingCellStillTakesPaste(): void
    {
        [$app, $page, $state] = $this->mount('粘进单元格');

        // 光标移到「姓名」列（可编辑）再进编辑：F2 是"进出编辑"的开关键。
        $app->dispatchInput(KeyEvent::down(KeyChord::right()), 1000.0);
        $app->dispatchInput(KeyEvent::down(KeyChord::f(2)), 1001.0);
        $this->tick($app);

        check('粘贴 · 编辑态：F2 真的进了编辑会话', $state->isEditing(), 'editing=' . ($state->isEditing() ? 'y' : 'n'));

        $app->dispatchInput(KeyEvent::down(KeyChord::ctrl('V')), 1002.0);
        $this->tick($app);

        check(
            '粘贴 · 编辑态：文本进草稿，**不走**表格块粘贴（两条路互斥）',
            $page->sink->count === 0 && $state->isEditing(),
            'count=' . $page->sink->count . ' editing=' . ($state->isEditing() ? 'y' : 'n'),
        );

        $this->flushChecks();
    }
}
