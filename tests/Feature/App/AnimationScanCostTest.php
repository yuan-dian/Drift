<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\App;

use Drift\App\Application;
use Drift\Dev\Smoke\Frame\SurfaceProbe;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Routing\PageHost;
use Drift\Routing\RouteTable;
use Drift\State\Cell;
use Drift\Widget\Button;
use Drift\Widget\Column;
use Drift\Widget\Element;
use Drift\Widget\Text;
use Drift\Widget\Widget;

/**
 * 悬停切换的**扫描成本**：一次悬停起手只该访问那个在动的节点，
 * 不该把整棵树走一遍（`AnimatedValue::toward()` 曾经一律 `requestAnimationScan()`）。
 */
final class AnimationScanCostTest extends SmokeTestCase
{
    public function testHoverStartVisitsOnlyTheHoveredNode(): void
    {
        $app = new BigTreeHoverApplication();
        $c = BoxConstraints::loose(new Size(400.0, 20000.0));
        $app->attach(new SurfaceProbe(), $c);

        $btn = findElement($app->root(), static fn (Element $e): bool => $e->widget() instanceof Button);
        $box = $btn?->renderObject();
        check('悬停扫描 · 按钮有接收悬停态的盒', $box !== null && $box->acceptsHover());
        if ($box === null) {
            $this->flushChecks();

            return;
        }

        // 先跑一帧把悬停/按下槽位与活跃表带到稳态
        $app->frame(16.0, $c);
        $before = $app->frameStats()->animationVisits;

        $box->setHovered(true);
        $app->frame(32.0, $c);

        $delta = $app->frameStats()->animationVisits - $before;
        check(
            '悬停扫描 · 一次悬停起手只访问 1 个节点（不做全树扫描）',
            $delta === 1,
            'visits=' . $delta . ' 树节点=' . (1 + self::countLeaves($app->root())),
        );

        $this->flushChecks();
    }

    /** 页面转场同样要绑宿主：不绑就是每次换页起手全树扫一遍。 */
    public function testPageTransitionStartVisitsOnlyThePageHostNode(): void
    {
        $app = new PageTransitionScanApplication();
        $c = BoxConstraints::tight(new Size(400.0, 300.0));
        $app->attach(new SurfaceProbe(), $c);
        $app->frame(16.0, $c);

        // 首次访问 b 会新挂子树（结构变更 ⇒ 下一帧允许一次全树发现），先预热到两页都已挂载；
        // 本判据量的是转场起手本身，不是首次挂载后的那次全树发现。
        $app->switchPage('b');
        $app->frame(32.0, $c);
        $app->frame(48.0, $c);

        $app->switchPage('a');
        $app->frame(64.0, $c);   // 本帧 settle 里起手转场（tick 段在 settle 之前）

        $before = $app->frameStats()->animationVisits;
        $app->frame(80.0, $c);

        $delta = $app->frameStats()->animationVisits - $before;
        check(
            '转场扫描 · 起手只访问 PageHost 节点（不触发全树扫描）',
            $delta === 1,
            'visits=' . $delta . ' 树节点=' . (1 + self::countLeaves($app->root())),
        );

        $this->flushChecks();
    }

    private static function countLeaves(?Element $root): int
    {
        if ($root === null) {
            return 0;
        }
        $n = 0;
        $root->visitChildren(static function (Element $child) use (&$n): void {
            $n += 1 + self::countLeaves($child);
        });

        return $n;
    }
}

final class BigTreeHoverApplication extends Application
{
    public function title(): string
    {
        return '悬停扫描成本';
    }

    public function buildRoot(): Widget
    {
        $children = [];
        for ($i = 0; $i < 300; ++$i) {
            $children[] = Text::make('行 ' . $i);
        }
        $children[] = Button::make('悬停我');

        return Column::make()->children($children);
    }
}

final class PageTransitionScanApplication extends Application
{
    private Cell $page;

    public function __construct()
    {
        parent::__construct();
        $this->page = Cell::of('a')->named('test.scan.transition');
    }

    public function title(): string
    {
        return '转场扫描成本';
    }

    public function switchPage(string $name): void
    {
        $this->page->set($name);
    }

    public function buildRoot(): Widget
    {
        $table = RouteTable::make()
            ->route('a', static function (): Widget {
                $children = [];
                for ($i = 0; $i < 300; ++$i) {
                    $children[] = Text::make('行 ' . $i);
                }

                return Column::make()->children($children);
            })
            ->route('b', static fn (): Widget => Text::make('B'));

        return PageHost::make()->from($this->page)->table($table)->transition(200.0);
    }
}
