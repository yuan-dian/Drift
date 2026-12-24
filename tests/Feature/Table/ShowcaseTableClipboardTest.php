<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Table;

use App\Showcase\Models\UserDirectory;
use App\Showcase\Pages\TablePage;
use App\Showcase\ShowcaseApplication;
use Drift\Dev\Bench\FrameTaxApp;
use Drift\Dev\Smoke\App\FakeClipboard;
use Drift\Dev\Smoke\App\FakeEnvironment;
use Drift\Dev\Smoke\Frame\SurfaceProbe;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Input\KeyChord;
use Drift\Input\KeyEvent;
use Drift\Platform\Clipboard;
use Drift\State\Cell;
use Drift\Widget\Table\TableSelection;
use Drift\Widget\Table\TableState;
use Drift\Widget\Widget;
use PHPUnit\Framework\Attributes\Test;

/**
 * showcase 表格页的 C/X/V → 剪贴板接线判据。
 *
 * ★ 验证的是**真实消费者**：控件钩子 + `Environment` 门面这两组语义 token，
 *   接起来后由真实键盘事件驱动（不是直接调回调）。
 * ★ C/X 由 `TableState` 算 TSV、页面写门面；V 反过来由桥读剪贴板、控件交回矩形。
 *   两条路径各验一次"数据真的变了"，否则钩子挂上但落点写错也能全绿。
 */
final class ShowcaseTableClipboardTest extends SmokeTestCase
{
    private float $clock = 20.0;

    /**
     * V 的剪贴板文本走**桥**（`scope()->setClipboard()`），C/X 写出的走**门面**（`Environment`）。
     * 测试把两者分开喂，正是真实应用的两条路径。
     *
     * @return array{0: FrameTaxApp, 1: TablePage}
     */
    private function mount(?FakeEnvironment $env, string $clipboard = ''): array
    {
        $page = new TablePage($env);
        $tight = Fixtures::tight();
        $app = new FrameTaxApp(static fn(): Widget => $page->host());
        if ($clipboard !== '') {
            $clip = new FakeClipboard();
            $clip->write([Clipboard::TEXT => $clipboard]);
            $app->scope()->setClipboard($clip);
        }
        $surface = new SurfaceProbe();
        $surface->resize(900, 640, 1.0);
        $app->attach($surface, $tight);
        $app->frame(16.0, $tight);

        return [$app, $page];
    }

    private function focusTable(FrameTaxApp $app): void
    {
        // 标题 / 说明 / 两个工具行在前 ⇒ 要 focusNext 数次才轮到 TableState。
        for ($i = 0; $i < 12; $i++) {
            $app->focus()?->focusNext();
            $this->tick($app);
            if ($app->focus()?->focusedState() instanceof TableState) {
                break;
            }
        }
        self::assertInstanceOf(TableState::class, $app->focus()?->focusedState(), '焦点没落到表格');
    }

    /** @return list<array<string, mixed>> */
    private function rows(TablePage $page): array
    {
        $ref = new \ReflectionProperty(TablePage::class, 'directory');
        $dir = $ref->getValue($page);
        self::assertInstanceOf(UserDirectory::class, $dir);

        return $dir->rows();
    }

    private function tick(FrameTaxApp $app): void
    {
        $this->clock += 1.0;
        $app->frame($this->clock, Fixtures::tight());
    }

    #[Test]
    public function testInjectedClipboardWritesSelectionOnCtrlC(): void
    {
        $env = new FakeEnvironment();
        [$app] = $this->mount($env);
        $this->focusTable($app);

        // Ctrl+A 全选，Ctrl+C 复制。
        $app->dispatchInput(KeyEvent::down(KeyChord::ctrl('A')), 1000.0);
        $this->tick($app);
        $app->dispatchInput(KeyEvent::down(KeyChord::ctrl('C')), 1001.0);
        $this->tick($app);

        $copied = $env->clipboard;
        check(
            'showcase · 表格 Ctrl+C ⇒ 选区 TSV 写进 Environment 剪贴板',
            $copied !== '' && \str_contains($copied, "\t") && \str_contains($copied, "\n"),
            'clipboard=' . \json_encode(\substr($copied, 0, 80)),
        );
        check(
            'showcase · TSV 含 field() 列的真实值（用户 1）',
            \str_contains($copied, '用户 1'),
            'clipboard=' . \json_encode(\substr($copied, 0, 80)),
        );
        check(
            'showcase · 复制经门面而非直连平台（hasText 同步为真）',
            $env->hasClipboardText(),
        );
        $html = $env->clipboardRead(Clipboard::HTML);
        check(
            'showcase · 表格 Ctrl+C 同写 HTML 表（plain + html 双格式）',
            $html !== null && \str_contains($html, '<table>') && \str_contains($html, '<td>用户 1</td>'),
            'html=' . \json_encode(\substr((string) $html, 0, 90), \JSON_UNESCAPED_UNICODE),
        );

        $this->flushChecks();
    }

    #[Test]
    public function testInjectedClipboardCutsOnlyEditableCellsOnCtrlX(): void
    {
        $env = new FakeEnvironment();
        [$app, $page] = $this->mount($env);
        $this->focusTable($app);

        // 受控选区直接给两行的 name：全选会扫一万行，测的是链路不是批量性能。
        $ref = new \ReflectionProperty(TablePage::class, 'selection');
        $selection = $ref->getValue($page);
        self::assertInstanceOf(Cell::class, $selection);
        $selection->set(TableSelection::ofCells([1, 2], ['name']));
        $this->tick($app);

        $before = $this->rows($page);
        $app->dispatchInput(KeyEvent::down(KeyChord::ctrl('X')), 1000.0);
        $this->tick($app);

        $tsv = $env->clipboard;
        check(
            'showcase · 表格 Ctrl+X ⇒ 与 C 同源的 TSV 写进门面剪贴板（只选 name 一列 ⇒ 一行一格）',
            $tsv === "用户 1\n用户 2",
            'clipboard=' . \json_encode(\substr($tsv, 0, 80), \JSON_UNESCAPED_UNICODE),
        );

        $after = $this->rows($page);
        check(
            'showcase · 剪切只清 name：ID / 城市不动（清 ID 会丢行身份）',
            $after[0]['name'] === '' && $after[1]['name'] === ''
                && $after[0]['id'] === $before[0]['id']
                && $after[0]['city'] === $before[0]['city'],
            'after=' . \json_encode(\array_slice($after, 0, 2), \JSON_UNESCAPED_UNICODE),
        );
        check(
            'showcase · 表格 Ctrl+X 同写 HTML 表（与 C 同源）',
            $env->clipboardRead(Clipboard::HTML) === '<table><tr><td>用户 1</td></tr><tr><td>用户 2</td></tr></table>',
            'html=' . \json_encode($env->clipboardRead(Clipboard::HTML), \JSON_UNESCAPED_UNICODE),
        );

        $this->flushChecks();
    }

    #[Test]
    public function testInjectedClipboardPastesByColumnOffsetOnCtrlV(): void
    {
        $env = new FakeEnvironment();
        // 两列块 + 光标在 ID 列 ⇒ 块第 2 格才落到 name（块左上角跟着光标列走）。
        [$app, $page] = $this->mount($env, "甲\t乙\n丙\t丁");
        $this->focusTable($app);

        $before = $this->rows($page);
        $app->dispatchInput(KeyEvent::down(KeyChord::ctrl('V')), 1000.0);
        $this->tick($app);

        $after = $this->rows($page);
        check(
            'showcase · 粘贴：块按光标列（ID）偏移，第 2 格落到 name',
            $after[0]['name'] === '乙' && $after[1]['name'] === '丁',
            'after=' . \json_encode(\array_slice($after, 0, 2), \JSON_UNESCAPED_UNICODE),
        );
        check(
            'showcase · 粘贴不越界改其他列（ID / city 原样）',
            $after[0]['id'] === $before[0]['id'] && $after[0]['city'] === $before[0]['city'],
        );

        $this->flushChecks();
    }

    /** 光标在可编辑列 ⇒ 偏移 0，块第一格就是新名字（最常用的那条路）。 */
    #[Test]
    public function testPasteLandsOnFirstCellWhenCaretInEditableColumn(): void
    {
        $env = new FakeEnvironment();
        [$app, $page] = $this->mount($env, "甲\n乙");
        $this->focusTable($app);

        $app->dispatchInput(KeyEvent::down(KeyChord::right()), 1000.0);
        $this->tick($app);

        $app->dispatchInput(KeyEvent::down(KeyChord::ctrl('V')), 1001.0);
        $this->tick($app);

        $after = $this->rows($page);
        check(
            'showcase · 粘贴：光标在 name ⇒ 偏移 0，块第一格写回',
            $after[0]['name'] === '甲' && $after[1]['name'] === '乙',
            'after=' . \json_encode(\array_slice($after, 0, 2), \JSON_UNESCAPED_UNICODE),
        );

        $this->flushChecks();
    }

    #[Test]
    public function testCompositionRootInjectsClipboardWhileDefaultDoesNot(): void
    {
        $factories = (new ShowcaseApplication())->pageFactories();
        $make = $factories[TablePage::class] ?? null;

        check(
            'showcase 工厂表注册了 TablePage（真机走注入路径）',
            $make !== null,
        );
        if ($make === null) {
            $this->flushChecks();
            return;
        }

        $wired = $make();
        self::assertInstanceOf(TablePage::class, $wired, 'TablePage 工厂应直接返回页面实例');
        $ref = new \ReflectionProperty(TablePage::class, 'clipboard');
        $injected = $ref->getValue($wired);
        check(
            '工厂造出的 TablePage 拿到了 Environment 门面',
            $injected instanceof \Drift\Widget\Environment,
            '实际=' . \get_debug_type($injected),
        );
        $bare = new TablePage();
        check(
            '默认构造（golden / 无头）不注入 ⇒ onCopy 不挂载、像素不变',
            $ref->getValue($bare) === null,
        );

        $this->flushChecks();
    }
}
