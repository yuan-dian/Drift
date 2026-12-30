<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\App;

use Drift\Dev\Smoke\ErrorBoundary\ConstructBoom;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Routing\PageHost;
use Drift\Routing\RouteTable;
use Drift\Widget\BuildContext;
use Drift\Widget\Element;
use Drift\Widget\ErrorBoundary;
use Drift\Widget\ErrorBoundaryElement;
use Drift\Widget\ErrorPlaceholder;
use Drift\Widget\Page;
use Drift\Widget\Text;
use Drift\Widget\Widget;

/**
 * A45 判据：错误边界默认接在路由容器，页面级隔离而不是整窗红屏。
 *
 * 四条判据互相补位：
 * ① 默认开：坏页 build 抛 ⇒ 就地换占位，兄弟页照常；
 * ② 切到构造期抛的坏页也不能带走窗口；
 * ③ 边界必须在 Expanded 内层，不能切断 Flex 约束链；
 * ④ `guard(false)` 恢复严格模式：同样的异常必须照旧冒出 —— 否则默认开只是
 *    "把异常吞了"，而不是"边界接住了"。
 */
final class PageErrorBoundaryTest extends SmokeTestCase
{
    public function testDefaultGuardReplacesBadPageAndKeepsSiblingAlive(): void
    {
        $bad = new GuardBoomPage();
        $ok = new GuardOkPage();
        $table = RouteTable::make()
            ->named('bad', static fn (): Widget => $bad->host())
            ->named('ok', static fn (): Widget => $ok->host());

        // 挂载不能抛：坏页的 build 异常在边界内就被换成了占位。
        $host = PageHost::make()->current('bad')->table($table)->createElement();
        $host->mount(null, \smokeContext());

        $caught = $host->findElement(static fn (Element $e): bool =>
            $e instanceof ErrorBoundaryElement && $e->hasCaught());
        check('页面边界 · 默认开，坏页 build 异常被本页边界捕获', $caught instanceof ErrorBoundaryElement, \get_debug_type($caught));
        check(
            '页面边界 · 捕获文案保留原文（不吞不改写）',
            \str_contains((string) $caught?->caughtMessage(), 'page boom'),
            (string) $caught?->caughtMessage(),
        );
        check('页面边界 · 坏页子树换成占位', $caught?->childAt(0)?->widget() instanceof ErrorPlaceholder);
        check(
            '页面边界 · 占位上下文带页面 id',
            $caught?->caughtLabel() === 'bad'
                && $caught?->childAt(0)?->widget() instanceof ErrorPlaceholder
                && $caught?->childAt(0)?->widget()->label() === 'bad',
        );
        check('页面边界 · 未访问的兄弟页首帧不构建（懒挂载）', $ok->builds === 0, 'builds=' . $ok->builds);

        // 切到兄弟页：窗口还活着，且兄弟页只构建一次（不被坏页牵连重建）。
        $host->update(PageHost::make()->current('ok')->table($table));
        $host->settle();
        check('页面边界 · 切到兄弟页仍可用（只构建一次）', $ok->builds === 1, 'builds=' . $ok->builds);
        $this->flushChecks();
    }

    public function testSwitchingToBadPageDoesNotTakeDownWindow(): void
    {
        $ok = new GuardOkPage();
        $table = RouteTable::make()
            ->named('ok', static fn (): Widget => $ok->host())
            ->named('bad', static fn (): Widget => ConstructBoom::make());

        $host = PageHost::make()->current('ok')->table($table)->createElement();
        $host->mount(null, \smokeContext());
        check('页面边界 · 前提：当前页首帧构建一次', $ok->builds === 1, 'builds=' . $ok->builds);
        $caughtBefore = $host->findElement(static fn (Element $e): bool =>
            $e instanceof ErrorBoundaryElement && $e->hasCaught());
        check('页面边界 · 前提：未访问的坏页首帧不挂载（懒挂载）', $caughtBefore === null, \get_debug_type($caughtBefore));

        // 未访问页在切过去时才挂载；其构造期异常仍归该页的边界，不冒到窗口。
        $host->update(PageHost::make()->current('bad')->table($table));
        $host->settle();

        // 切走后旧页进 Offstage 不再参与可见遍历，所以这里只看当前页的边界。
        $caught = $host->findElement(static fn (Element $e): bool =>
            $e instanceof ErrorBoundaryElement && $e->hasCaught());
        check('页面边界 · 切到的坏页在构造期被本页边界捕获', $caught instanceof ErrorBoundaryElement, \get_debug_type($caught));
        check(
            '页面边界 · 捕获的是构造期原文',
            \str_contains((string) $caught?->caughtMessage(), 'construct boom'),
            (string) $caught?->caughtMessage(),
        );
        check('页面边界 · 兄弟页没有因此重建', $ok->builds === 1, 'builds=' . $ok->builds);
        $this->flushChecks();
    }

    public function testGuardSitsBetweenOffstageAndPage(): void
    {
        $table = RouteTable::make()->named('a', static fn (): Widget => Text::make('A'));
        $host = PageHost::make()->current('a')->table($table)->expanded()->createElement();
        $host->mount(null, \smokeContext());

        // expanded() ⇒ Column > Expanded > Stack > Offstage > [边界 > 页]
        $stack = $host->childAt(0)?->childAt(0)?->childAt(0);
        $offstage = $stack?->childAt(0);
        check(
            '页面边界 · 边界包在页外层、Offstage 内层（页面生命周期的唯一漏斗）',
            $offstage?->childAt(0)?->widget() instanceof ErrorBoundary,
            \get_debug_type($offstage?->childAt(0)?->widget()),
        );
        $this->flushChecks();
    }

    public function testGuardFalseRestoresStrictMode(): void
    {
        $table = RouteTable::make()->named('bad', static fn (): Widget => ConstructBoom::make());
        $host = PageHost::make()->guard(false)->current('bad')->table($table);

        $message = '';
        $threw = false;
        try {
            $host->createElement()->mount(null, \smokeContext());
        } catch (\Throwable $e) {
            $threw = true;
            $message = $e->getMessage();
        }

        check('页面边界 · guard(false) 让异常照旧冒出（严格模式）', $threw, $message);
        check('页面边界 · 严格模式没把异常改写成占位', \str_contains($message, 'construct boom'), $message);
        $this->flushChecks();
    }
}

/** @internal 判据夹具：首帧 build 就抛 */
final class GuardBoomPage extends Page
{
    public function build(BuildContext $context): Widget
    {
        throw new \RuntimeException('page boom');
    }
}

/** @internal 判据夹具：健康兄弟页 */
final class GuardOkPage extends Page
{
    public int $builds = 0;

    public function build(BuildContext $context): Widget
    {
        ++$this->builds;

        return Text::make('ok');
    }
}
