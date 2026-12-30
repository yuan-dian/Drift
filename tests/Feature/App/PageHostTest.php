<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\App;

use Drift\Dev\Smoke\Routing\ActivationState;
use Drift\Dev\Smoke\Routing\ActivationWidget;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Routing\NamedRoute;
use Drift\Routing\NoPage;
use Drift\Routing\PageHost;
use Drift\Routing\PageTransition;
use Drift\Routing\Route;
use Drift\Routing\RouteTable;
use Drift\Routing\Router;
use Drift\State\Cell;
use Drift\Widget\Column;
use Drift\Widget\Expanded;
use Drift\Widget\OffstageElement;
use Drift\Widget\Opacity;
use Drift\Widget\Stack;
use Drift\Widget\Text;
use Drift\Widget\Widget;

/**
 * PageHost：懒挂载 + 换页 = 旧页 Offstage 化（§12.1 第 4/7 条）。
 *
 * ## 四条判据互相补位，缺一条就留一个静默失效点
 *
 * 1. **未访问页不构造不挂载** —— 懒挂载的全部意义：首帧只付当前页成本，工厂首次进入才调。
 * 2. **旧页进 Offstage、新页可见** —— 换页的最小可见事实。
 * 3. **切回来是同一个实例** —— `State` 留住的充要条件；工厂被调第二次就说明缓存没生效
 *    （判据同时读 `cachedCount()`，从两头发力）。
 * 4. **未命中的页名 ⇒ 末槽是可见的 NoPage** —— 开放域不许崩、也不许静默什么都不显示。
 *
 * ## 门控那两条必须成对
 *
 * "同值写入被挡住" 与 "换值立刻标脏" 只验一条都读不出结论：前者单独成立
 * 可能是"订阅根本没联上"（症状完全一样）。旧版是 `Subject` + 手写同值门控，
 * 2026-11-22 起页名是一个 `Cell`，两条判据原样保留 —— 换成 `from(Readable)`
 * 之后，这两条同时也在守"State 的依赖采集真的接上了"。
 */
final class PageHostTest extends SmokeTestCase
{
    public function testPageSwitchLifecycle(): void
    {
        $context = smokeContext();

        $page = Cell::of('users')->named('test.page');
        $navTable = RouteTable::make()
            ->named('users', static fn (): Widget => Text::make('用户列表'))
            ->named('signup', static fn (): Widget => Text::make('注册'));
        $host = PageHost::make()->from($page)->table($navTable);
        $hostElement = $host->createElement();
        $hostElement->mount(null, $context);

        /** @var \Drift\Routing\PageHostState $hostState */
        $hostState = $hostElement->state();
        check('PageHost · 首帧选出当前页', $hostState !== null && $hostState->page() === 'users');
        $stack = $hostElement->childAt(0);
        check('PageHost · 首帧只挂当前页（未访问页无槽位）', $stack?->childCount() === 1);
        check('PageHost · 首帧只缓存当前页', $hostState !== null && $hostState->cachedCount() === 1);
        $usersOffstage = $stack?->childAt(0);
        check(
            'PageHost · 当前页可见',
            $usersOffstage instanceof OffstageElement && $usersOffstage->childCount() === 1
        );

        // 换页：旧页隐藏但**不卸载**（State 留着），新页可见
        $page->set('signup');
        $hostElement->settle();
        check('PageHost · 源换值 ⇒ 选中新页', $hostState !== null && $hostState->page() === 'signup');
        check(
            'PageHost · 换页 ⇒ 旧页进 Offstage、新页可见',
            $hostElement->childAt(0)?->childAt(0)?->childCount() === 0
                && $hostElement->childAt(0)?->childAt(1)?->childCount() === 1
        );

        // ★ 每页只造一次：切回来是同一个 Widget 实例（否则"保留状态"是空话）
        $firstUsers = $hostElement->childAt(0)?->childAt(0);
        $page->set('users');
        $hostElement->settle();
        $backUsers = $hostElement->childAt(0)?->childAt(0);
        check(
            'PageHost · 切回来 ⇒ 页面是同一个实例（工厂没有二次调用）',
            $firstUsers !== null && $firstUsers === $backUsers && $hostState !== null && $hostState->cachedCount() === 2,
            '缓存 ' . (string) ($hostState?->cachedCount() ?? -1) . ' 页'
        );

        // 同值写入被格子的相等门控挡住（§11.3.3）⇒ 不重建
        $page->set('users');
        check('PageHost · 同值 set 不惊动容器', $hostState !== null && !$hostState->needsBuild());
        // 反证：不同值一定标脏 —— 否则"门控挡住"与"订阅根本没联上"长得一样
        $page->set('signup');
        check('PageHost · 换值 ⇒ 立刻标脏（订阅真的联上了）', $hostState !== null && $hostState->needsBuild());
        $hostElement->settle();

        // 未命中：开放域 ⇒ 什么都不显示，不崩（§12.1 第 2 条）
        $page->set('ghost');
        $hostElement->settle();
        $ghostSlot = $hostElement->childAt(0)?->childAt(2);
        check(
            'PageHost · 未命中的页名 ⇒ 末槽是可见的 NoPage（不崩、不静默错误）',
            $ghostSlot instanceof OffstageElement
                && $ghostSlot->childCount() === 1
                // 未命中页走 NoPage 直挂，不过 pageFor() 的默认边界
                && $ghostSlot->childAt(0)?->widget() instanceof NoPage
        );

        $this->flushChecks();
    }

    public function testUnvisitedPagesStayUnbuiltUntilFirstVisit(): void
    {
        $context = smokeContext();
        $calls = new \stdClass();
        $calls->a = 0;
        $calls->b = 0;
        $table = RouteTable::make()
            ->named('a', static function () use ($calls): Widget {
                ++$calls->a;

                return Text::make('A');
            })
            ->named('b', static function () use ($calls): Widget {
                ++$calls->b;

                return Text::make('B');
            });

        $element = PageHost::make()->current('a')->table($table)->createElement();
        $element->mount(null, $context);
        $state = $element->state();
        check(
            'PageHost · 首帧只调当前页工厂、只缓存 1 页',
            $calls->a === 1 && $calls->b === 0
                && $state instanceof \Drift\Routing\PageHostState && $state->cachedCount() === 1,
            \sprintf('a=%d b=%d', $calls->a, $calls->b),
        );
        check('PageHost · 未访问页不占槽位', $element->childAt(0)?->childCount() === 1);

        $element->update(PageHost::make()->current('b')->table($table));
        $element->settle();
        check(
            'PageHost · 首次进入才调工厂、槽位按路由表顺序补上',
            $calls->a === 1 && $calls->b === 1
                && $element->childAt(0)?->childAt(0)?->widget()->identity()?->value === 'page:a'
                && $element->childAt(0)?->childAt(1)?->widget()->identity()?->value === 'page:b'
                && $state?->cachedCount() === 2,
            \sprintf('a=%d b=%d', $calls->a, $calls->b),
        );

        $element->update(PageHost::make()->current('a')->table($table));
        $element->settle();
        check(
            'PageHost · 切回已访问页不再调工厂',
            $calls->a === 1 && $calls->b === 1,
            \sprintf('a=%d b=%d', $calls->a, $calls->b),
        );

        $this->flushChecks();
    }

    public function testDirectCurrentModeKeepsPagesAlive(): void
    {
        $context = smokeContext();
        $table = RouteTable::make()
            ->named('a', static fn (): Widget => Text::make('A'))
            ->named('b', static fn (): Widget => Text::make('B'));

        $host = PageHost::make()->current('a')->table($table);
        $element = $host->createElement();
        $element->mount(null, $context);
        $first = $element->childAt(0)?->childAt(0);

        check('PageHost · current() 无需 Subject 也能选出当前页', $element->childAt(0)?->childCount() === 1);
        check('PageHost · 每个 Offstage 带稳定 Key', $first?->widget()->identity()?->value === 'page:a');

        $element->update(PageHost::make()->current('b')->table($table));
        $element->settle();
        $b = $element->childAt(0)?->childAt(1);
        check(
            'PageHost · 直接模式换页 ⇒ 旧页隐藏、新页可见',
            $element->childAt(0)?->childAt(0)?->childCount() === 0 && $b?->childCount() === 1
        );

        $element->update(PageHost::make()->current('a')->table($table));
        $element->settle();
        check('PageHost · 直接模式切回 ⇒ 同一 Element（State 没丢）', $element->childAt(0)?->childAt(0) === $first);

        $this->flushChecks();
    }

    public function testActivationFiresOnceOnFirstVisible(): void
    {
        $context = smokeContext();
        $table = RouteTable::make()
            ->named('a', static fn (): Widget => new ActivationWidget())
            ->named('b', static fn (): Widget => new ActivationWidget());

        $element = PageHost::make()->current('a')->table($table)->createElement();
        $element->mount(null, $context);
        // 默认错误边界包在页槽内，activation 控件在边界的下一层
        $a = $element->childAt(0)?->childAt(0)?->childAt(0)?->childAt(0)?->state();
        check('PageHost · 首帧可见页激活一次', $a instanceof ActivationState && $a->activations === 1);
        check('PageHost · 首帧隐藏页没有槽位（懒挂载不建）', $element->childAt(0)?->childCount() === 1);

        $element->update(PageHost::make()->current('b')->table($table));
        $element->settle();
        $b = $element->childAt(0)?->childAt(1)?->childAt(0)?->childAt(0)?->state();
        check('PageHost · 首次切到隐藏页 ⇒ 激活一次', $b instanceof ActivationState && $b->activations === 1);
        check('PageHost · 切走的页不重复激活', $a instanceof ActivationState && $a->activations === 1);

        $element->update(PageHost::make()->current('a')->table($table));
        $element->settle();
        check('PageHost · 切回 ⇒ 激活钩子幂等', $a instanceof ActivationState && $a->activations === 1 && $b->activations === 1);

        $this->flushChecks();
    }

    public function testExpandedModeStretchesPages(): void
    {
        $context = smokeContext();
        $table = RouteTable::make()->named('a', static fn (): Widget => Text::make('A'));

        $element = PageHost::make()->current('a')->table($table)->expanded()->createElement();
        $element->mount(null, $context);
        // expanded() ⇒ Column > Expanded > Stack：靠 `Expanded` 拿紧的主轴约束
        $column = $element->childAt(0);
        $expanded = $column?->childAt(0);
        $stack = $expanded?->childAt(0);
        check(
            'PageHost · expanded() ⇒ Column > Expanded > Stack（页拿紧的主轴约束）',
            $column?->widget() instanceof Column
                && $expanded?->widget() instanceof Expanded
                && $stack?->widget() instanceof Stack,
            \get_debug_type($column?->widget()) . ' > ' . \get_debug_type($expanded?->widget())
                . ' > ' . \get_debug_type($stack?->widget()),
        );

        // 反证：不写 expanded() 就没有那一层，否则"按内容高"的用法会被悄悄改成撑满
        $plain = PageHost::make()->current('a')->table($table)->createElement();
        $plain->mount(null, smokeContext());
        check(
            'PageHost · 未声明 expanded() ⇒ 容器直接是 Stack（不擅自撑满）',
            $plain->childAt(0)?->widget() instanceof Stack,
            \get_debug_type($plain->childAt(0)?->widget()),
        );

        $this->flushChecks();
    }

    /**
     * 转场：两页共存、旧页惰性、收口隐藏、打断不泄漏。
     *
     * 全部用**注入时间戳**驱动（`tickFrame($ms)`），不等真时间 —— 等真时间的判据
     * 在 CI 上必飘，且"跑得快"与"没跑"长得一样。
     */
    public function testTransitionFadesBothPagesAndRetiresOldOne(): void
    {
        $context = smokeContext();
        $page = Cell::of('a')->named('test.page.transition');
        $table = RouteTable::make()
            ->named('a', static fn (): Widget => Text::make('A'))
            ->named('b', static fn (): Widget => Text::make('B'))
            ->named('c', static fn (): Widget => Text::make('C'));

        $host = PageHost::make()->from($page)->table($table)->transition(200.0);
        $element = $host->createElement();
        $element->mount(null, $context);
        $state = $element->state();
        check('转场 · 前提：拿到 PageHostState', $state instanceof \Drift\Routing\PageHostState);

        // 首帧不转场：首页直接到位（没有"从 0 淡入"的入场效果）
        $first = $element->childAt(0)?->childAt(0);
        check(
            '转场 · 首帧不播：首页 alpha 就是 1',
            $first?->childAt(0)?->widget() instanceof Opacity
                && $first->childAt(0)->widget()->mods()->composeOpacity() === 1.0,
        );

        $page->set('b');
        $element->settle();
        $stack = $element->childAt(0);
        $slotA = $stack?->childAt(0);
        $slotB = $stack?->childAt(1);
        check(
            '转场 · 旧页仍可见（正在淡出，不是立刻消失）',
            $slotA instanceof OffstageElement && $slotA->childCount() === 1,
        );
        check(
            '转场 · 新页已可见',
            $slotB instanceof OffstageElement && $slotB->childCount() === 1,
        );

        // 旧页惰性：画着，但点不动、念不到、Tab 不进去
        $old = $slotA?->childAt(0)?->widget();
        $new = $slotB?->childAt(0)?->widget();
        check(
            '转场 · 旧页 inert、新页不 inert',
            $old instanceof Opacity && $old->mods()->inert()
                && $new instanceof Opacity && !$new->mods()->inert(),
        );

        // 推进到中点：两页各 0.5，和恒为 1（`easeInOutCubic` 中心对称）
        $state?->tickFrame(1000.0);          // 钉起点帧
        $element->settle();
        $state?->tickFrame(1100.0);          // 半程
        $element->settle();
        $midA = $element->childAt(0)?->childAt(0)?->childAt(0)?->widget();
        $midB = $element->childAt(0)?->childAt(1)?->childAt(0)?->widget();
        $alphaA = $midA instanceof Opacity ? $midA->mods()->composeOpacity() : -1.0;
        $alphaB = $midB instanceof Opacity ? $midB->mods()->composeOpacity() : -1.0;
        check(
            '转场 · 半程两页 alpha 各 0.5、和恒为 1（曲线中心对称）',
            $alphaA > 0.49 && $alphaA < 0.51 && \abs($alphaA + $alphaB - 1.0) < 1e-9,
            \sprintf('a=%.4f b=%.4f', $alphaA, $alphaB),
        );

        // 跑到终点：旧页收口隐藏，新页满
        $state?->tickFrame(1200.0);
        $element->settle();
        $state?->tickFrame(1300.0);
        $element->settle();
        $doneA = $element->childAt(0)?->childAt(0);
        $doneB = $element->childAt(0)?->childAt(1);
        check(
            '转场 · 收口后旧页隐藏、新页 alpha 到 1',
            $doneA instanceof OffstageElement && $doneA->childCount() === 0
                && $doneB instanceof OffstageElement && $doneB->childCount() === 1,
        );

        // 打断：b→c 转场到半程再切回 a，三条线都要收口，不许有页卡在中间
        $page->set('c');
        $element->settle();
        $state?->tickFrame(2000.0);
        $element->settle();
        $state?->tickFrame(2100.0);
        $element->settle();
        $page->set('a');
        $element->settle();
        for ($t = 2200.0; $t <= 2800.0; $t += 100.0) {
            $state?->tickFrame($t);
            $element->settle();
        }
        $stack = $element->childAt(0);
        $liveA = $stack?->childAt(0);
        $liveB = $stack?->childAt(1);
        $liveC = $stack?->childAt(2);
        check(
            '转场 · 打断后只有当前页留在场上（旧的两页都收口）',
            $liveA instanceof OffstageElement && $liveA->childCount() === 1
                && $liveB instanceof OffstageElement && $liveB->childCount() === 0
                && $liveC instanceof OffstageElement && $liveC->childCount() === 0,
        );
        check('转场 · 当前页仍是同一批缓存实例（State 没被重建掉）', $state?->cachedCount() === 3);

        $this->flushChecks();
    }

    public function testTransitionScaleEffectScalesBothPages(): void
    {
        $context = smokeContext();
        $page = Cell::of('a')->named('test.page.transition.scale');
        $table = RouteTable::make()
            ->named('a', static fn (): Widget => Text::make('A'))
            ->named('b', static fn (): Widget => Text::make('B'));

        $host = PageHost::make()->from($page)->table($table)
            ->transition(200.0)
            ->transitionEffect(PageTransition::scale(0.9));
        $element = $host->createElement();
        $element->mount(null, $context);
        $state = $element->state();
        check('缩放转场 · 前提：拿到 PageHostState', $state instanceof \Drift\Routing\PageHostState);

        // 首帧不播：alpha 1、缩放 1（不缩放）
        $first = $element->childAt(0)?->childAt(0)?->childAt(0)?->widget();
        $firstTransform = $first instanceof Opacity ? $first->mods()->transform() : null;
        $firstScale = $firstTransform === null ? 1.0 : $firstTransform->scaleX();
        check(
            '缩放转场 · 首帧不播：alpha=1 且缩放=1',
            $first instanceof Opacity
                && $first->mods()->composeOpacity() === 1.0
                && \abs($firstScale - 1.0) < 1e-9,
            'scale=' . \var_export($firstScale, true),
        );

        $page->set('b');
        $element->settle();
        $state?->tickFrame(1000.0);
        $element->settle();
        $state?->tickFrame(1100.0);  // 半程 alpha 0.5
        $element->settle();
        $midA = $element->childAt(0)?->childAt(0)?->childAt(0)?->widget();
        $midB = $element->childAt(0)?->childAt(1)?->childAt(0)?->widget();
        $scaleA = $midA instanceof Opacity ? $midA->mods()->transform()?->scaleX() : null;
        $scaleB = $midB instanceof Opacity ? $midB->mods()->transform()?->scaleX() : null;
        check(
            '缩放转场 · 半程两页缩放 = from + (1-from)*alpha（0.9 → 0.95）',
            $scaleA !== null && $scaleB !== null
                && \abs($scaleA - 0.95) < 1e-6 && \abs($scaleB - 0.95) < 1e-6,
            \sprintf('a=%s b=%s', \var_export($scaleA, true), \var_export($scaleB, true)),
        );

        // 未设效果 ⇒ 保持默认 fade（不写 transform）
        $plain = PageHost::make()->from(Cell::of('a'))->table($table)->transition(200.0);
        $plainEl = $plain->createElement();
        $plainEl->mount(null, $context);
        $plainW = $plainEl->childAt(0)?->childAt(0)?->childAt(0)?->widget();
        check(
            '缩放转场 · 未设效果时保持 fade（不写 transform）',
            $plainW instanceof Opacity && $plainW->mods()->transform() === null,
        );

        $this->flushChecks();
    }

    public function testTransitionSlideFollowsNavigationDirection(): void
    {
        $context = smokeContext();   // width = 320.0
        $router = new Router(new NamedRoute('a'));
        $table = RouteTable::make()
            ->named('a', static fn (): Widget => Text::make('A'))
            ->named('b', static fn (): Widget => Text::make('B'));

        $host = PageHost::make()->from($router)->table($table)
            ->transition(200.0)
            ->transitionEffect(PageTransition::slide(0.5));
        $element = $host->createElement();
        $element->mount(null, $context);
        $state = $element->state();
        check('滑动转场 · 前提：拿到 PageHostState', $state instanceof \Drift\Routing\PageHostState);

        // 首帧不播：无位移
        $first = $element->childAt(0)?->childAt(0)?->childAt(0)?->widget();
        check(
            '滑动转场 · 首帧不播：无位移',
            $first instanceof Opacity && $first->mods()->composeDx() === 0.0,
        );

        // push：新页从右进（+）、旧页向左出（-）；半程 alpha 0.5 ⇒ 位移 320*0.5*0.5 = 80
        $router->push(new NamedRoute('b'));
        $element->settle();
        $state?->tickFrame(1000.0);
        $element->settle();
        $state?->tickFrame(1100.0);
        $element->settle();
        $old = $element->childAt(0)?->childAt(0)?->childAt(0)?->widget();
        $new = $element->childAt(0)?->childAt(1)?->childAt(0)?->widget();
        $oldDx = $old instanceof Opacity ? $old->mods()->composeDx() : null;
        $newDx = $new instanceof Opacity ? $new->mods()->composeDx() : null;
        check(
            '滑动转场 · push：旧页左移 -80、新页右移 +80（半程）',
            $oldDx !== null && $newDx !== null
                && \abs($oldDx + 80.0) < 1e-6 && \abs($newDx - 80.0) < 1e-6,
            \sprintf('old=%s new=%s', \var_export($oldDx, true), \var_export($newDx, true)),
        );

        $state?->tickFrame(1200.0);
        $element->settle();
        $state?->tickFrame(1300.0);
        $element->settle();

        // pop：新页（a）从左进（-）、旧页（b）向右出（+）
        $router->pop();
        $element->settle();
        $state?->tickFrame(2000.0);
        $element->settle();
        $state?->tickFrame(2100.0);
        $element->settle();
        $popNew = $element->childAt(0)?->childAt(0)?->childAt(0)?->widget();
        $popOld = $element->childAt(0)?->childAt(1)?->childAt(0)?->widget();
        $newDx2 = $popNew instanceof Opacity ? $popNew->mods()->composeDx() : null;
        $oldDx2 = $popOld instanceof Opacity ? $popOld->mods()->composeDx() : null;
        check(
            '滑动转场 · pop：新页左进 -80、旧页右出 +80（半程）',
            $newDx2 !== null && $oldDx2 !== null
                && \abs($newDx2 + 80.0) < 1e-6 && \abs($oldDx2 - 80.0) < 1e-6,
            \sprintf('new=%s old=%s', \var_export($newDx2, true), \var_export($oldDx2, true)),
        );

        // 非 Router 源（Cell）无方向来源 ⇒ 退化为 fade（不写位移）
        $plainHost = PageHost::make()->from(Cell::of('a'))->table($table)
            ->transition(200.0)
            ->transitionEffect(PageTransition::slide(0.5));
        $plainEl = $plainHost->createElement();
        $plainEl->mount(null, $context);
        $plainW = $plainEl->childAt(0)?->childAt(0)?->childAt(0)?->widget();
        check(
            '滑动转场 · 无方向来源时退化为 fade（不写位移）',
            $plainW instanceof Opacity && $plainW->mods()->composeDx() === 0.0,
        );

        $this->flushChecks();
    }

    public function testTransitionSlideInterruptKeepsDirectionContinuous(): void
    {
        $context = smokeContext();   // width = 320.0
        $router = new Router(new NamedRoute('a'));
        $table = RouteTable::make()
            ->named('a', static fn (): Widget => Text::make('A'))
            ->named('b', static fn (): Widget => Text::make('B'))
            ->named('c', static fn (): Widget => Text::make('C'));

        $host = PageHost::make()->from($router)->table($table)
            ->transition(200.0)
            ->transitionEffect(PageTransition::slide(0.5));
        $element = $host->createElement();
        $element->mount(null, $context);
        $state = $element->state();
        check('滑动打断 · 前提：拿到 PageHostState', $state instanceof \Drift\Routing\PageHostState);

        // a → b 到半程：a=-80、b=+80
        $router->push(new NamedRoute('b'));
        $element->settle();
        $state?->tickFrame(1000.0);
        $element->settle();
        $state?->tickFrame(1100.0);
        $element->settle();
        $b = $element->childAt(0)?->childAt(1)?->childAt(0)?->widget();
        $bDx = $b instanceof Opacity ? $b->mods()->composeDx() : null;
        check(
            '滑动打断 · 前提：半程 b 在 +80',
            $bDx !== null && \abs($bDx - 80.0) < 1e-6,
            'b=' . \var_export($bDx, true),
        );

        // 半程再 push c：b 变旧页但保留原方向（继续向右出 +80），c 从右侧整段进入（+160）
        $router->push(new NamedRoute('c'));
        $element->settle();
        $b2 = $element->childAt(0)?->childAt(1)?->childAt(0)?->widget();
        $c = $element->childAt(0)?->childAt(2)?->childAt(0)?->widget();
        $bDx2 = $b2 instanceof Opacity ? $b2->mods()->composeDx() : null;
        $cDx = $c instanceof Opacity ? $c->mods()->composeDx() : null;
        check(
            '滑动打断 · b 保留原方向（+80，不翻转），c 从右侧进入（+160）',
            $bDx2 !== null && $cDx !== null
                && \abs($bDx2 - 80.0) < 1e-6 && \abs($cDx - 160.0) < 1e-6,
            \sprintf('b=%s c=%s', \var_export($bDx2, true), \var_export($cDx, true)),
        );

        // 收口后当前页位移归零
        for ($t = 1200.0; $t <= 1800.0; $t += 100.0) {
            $state?->tickFrame($t);
            $element->settle();
        }
        $doneC = $element->childAt(0)?->childAt(2)?->childAt(0)?->widget();
        check(
            '滑动打断 · 收口后当前页位移归零',
            $doneC instanceof Opacity && $doneC->mods()->composeDx() === 0.0,
        );

        // Replace 无方向 ⇒ 退化为 fade（两页无位移）
        $router->replace(new NamedRoute('a'));
        $element->settle();
        $state?->tickFrame(2000.0);
        $element->settle();
        $state?->tickFrame(2100.0);
        $element->settle();
        $rOld = $element->childAt(0)?->childAt(2)?->childAt(0)?->widget();
        $rNew = $element->childAt(0)?->childAt(0)?->childAt(0)?->widget();
        $rOldDx = $rOld instanceof Opacity ? $rOld->mods()->composeDx() : null;
        $rNewDx = $rNew instanceof Opacity ? $rNew->mods()->composeDx() : null;
        check(
            '滑动打断 · Replace 无方向退化为 fade（两页无位移）',
            $rOldDx === 0.0 && $rNewDx === 0.0,
            \sprintf('old=%s new=%s', \var_export($rOldDx, true), \var_export($rNewDx, true)),
        );

        $this->flushChecks();
    }

    /**
     * 空页名中转（`a → '' → a`）后，回到的那一页必须**可见**。
     *
     * ★ 这条判据守的是一个只有转场模式才存在的静默失效：`beginTransition()`
     *   在 `$from === ''` 时提前返回（首帧不播入场），但那一页的控制器可能
     *   上次是被淡出的、停在 0 ⇒ `slot()` 读到 alpha 0 ⇒ 整屏空白。
     *   非转场模式不包 `Opacity`，同样的路径毫无症状 —— 所以必须单独立一条。
     */
    public function testEmptyDetourKeepsReturningPageVisible(): void
    {
        $context = smokeContext();
        $page = Cell::of('a')->named('test.page.detour');
        $table = RouteTable::make()
            ->named('a', static fn (): Widget => Text::make('A'))
            ->named('b', static fn (): Widget => Text::make('B'));

        $host = PageHost::make()->from($page)->table($table)->transition(200.0);
        $element = $host->createElement();
        $element->mount(null, $context);
        $state = $element->state();

        // 先把 a→b 跑完：a 落到 0、b 落到 1
        $page->set('b');
        $element->settle();
        $state?->tickFrame(1000.0);
        $element->settle();
        $state?->tickFrame(1300.0);
        $element->settle();

        $page->set('');
        $element->settle();
        $page->set('a');
        $element->settle();

        $opacity = $element->childAt(0)?->childAt(0)?->childAt(0)?->widget();
        $alpha = $opacity instanceof Opacity ? $opacity->mods()->composeOpacity() : -1.0;
        check(
            '转场 · 空页名中转回到原页 ⇒ 该页 alpha 回到 1',
            $alpha > 0.99,
            \sprintf('alpha=%.4f', $alpha),
        );

        $this->flushChecks();
    }

    public function testTransitionOffKeepsInstantSwitch(): void
    {
        $context = smokeContext();
        $page = Cell::of('a')->named('test.page.instant');
        $table = RouteTable::make()
            ->named('a', static fn (): Widget => Text::make('A'))
            ->named('b', static fn (): Widget => Text::make('B'));

        $element = PageHost::make()->from($page)->table($table)->createElement();
        $element->mount(null, $context);

        // 默认关 ⇒ 结构里没有 Opacity（不用的应用一分钱不付）
        $slot = $element->childAt(0)?->childAt(0);
        check('转场 · 默认关闭 ⇒ 不包 Opacity', !$slot?->childAt(0)?->widget() instanceof Opacity);

        $page->set('b');
        $element->settle();
        check(
            '转场 · 关闭时换页是瞬时的（旧页立刻隐藏）',
            $element->childAt(0)?->childAt(0)?->childCount() === 0
                && $element->childAt(0)?->childAt(1)?->childCount() === 1,
        );

        $this->flushChecks();
    }

    public function testRouterSourceKeepsNamedPagesCached(): void
    {
        $context = smokeContext();
        $router = new Router(new NamedRoute('a'));
        $table = RouteTable::make()
            ->named('a', static fn (): Widget => Text::make('A'))
            ->named('b', static fn (): Widget => Text::make('B'));
        $element = PageHost::make()->from($router)->table($table)->createElement();
        $element->mount(null, $context);
        /** @var \Drift\Routing\PageHostState $state */
        $state = $element->state();

        $router->push(new NamedRoute('b'));
        $element->settle();
        $router->pop();
        $element->settle();
        check(
            'Router 源 · 具名页离开栈后仍保活（tab 语义）',
            $state?->cachedCount() === 2,
            (string) $state?->cachedCount(),
        );

        $this->flushChecks();
    }

    public function testRouterSourcePrunesPoppedParameterizedPages(): void
    {
        $context = smokeContext();
        $built = [];
        $router = new Router(new NamedRoute('home'));
        $table = RouteTable::make()
            ->named('home', static fn (): Widget => Text::make('Home'))
            ->route(HostParamRoute::class, static function (HostParamRoute $r) use (&$built): Widget {
                $built[] = $r->id;

                return Text::make('Detail ' . $r->id);
            });
        $element = PageHost::make()->from($router)->table($table)->createElement();
        $element->mount(null, $context);
        /** @var \Drift\Routing\PageHostState $state */
        $state = $element->state();
        check('Router 源 · 首帧只缓存具名页', $state?->cachedCount() === 1, (string) $state?->cachedCount());

        $router->push(new HostParamRoute(1));
        $element->settle();
        check(
            'Router 源 · 参数页首次进入才缓存',
            $state?->cachedCount() === 2 && $built === [1],
            'cached=' . $state?->cachedCount() . ' built=' . \implode(',', $built),
        );

        $router->push(new HostParamRoute(2));
        $element->settle();
        check('Router 源 · 栈内两张参数页都保留', $state?->cachedCount() === 3, (string) $state?->cachedCount());

        $router->pop();
        $element->settle();
        check(
            'Router 源 · pop 保留前进历史里的参数页（仍可 forward，状态还在）',
            $state?->cachedCount() === 3 && $built === [1, 2],
            'cached=' . $state?->cachedCount() . ' built=' . \implode(',', $built),
        );

        $router->forward();
        $element->settle();
        check(
            'Router 源 · forward 回前进历史不重建页面',
            $state?->cachedCount() === 3 && $built === [1, 2],
            'cached=' . $state?->cachedCount() . ' built=' . \implode(',', $built),
        );

        $router->pop();
        $element->settle();
        $router->push(new HostParamRoute(3));
        $element->settle();
        check(
            'Router 源 · push 截断前进历史 ⇒ 被截断的参数页移出缓存',
            $state?->cachedCount() === 3 && $built === [1, 2, 3],
            'cached=' . $state?->cachedCount() . ' built=' . \implode(',', $built),
        );

        $router->replace(new HostParamRoute(4));
        $element->settle();
        check(
            'Router 源 · replace 换掉的参数页移出缓存',
            $state?->cachedCount() === 3 && $built === [1, 2, 3, 4],
            'cached=' . $state?->cachedCount() . ' built=' . \implode(',', $built),
        );

        $router->reset(new NamedRoute('home'));
        $element->settle();
        check(
            'Router 源 · reset 清栈后参数页全清（具名页保活）',
            $state?->cachedCount() === 1,
            (string) $state?->cachedCount(),
        );

        $this->flushChecks();
    }
}

/** @internal 带参数路由：验证 PageHost 按路由栈裁剪参数页缓存 */
final readonly class HostParamRoute implements Route
{
    public function __construct(public int $id)
    {
    }

    public static function kind(): string
    {
        return 'host-param';
    }

    public function key(): string
    {
        return 'host-param:' . $this->id;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['kind' => self::kind(), 'id' => $this->id];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): static
    {
        return new self((int) ($data['id'] ?? 0));
    }
}
