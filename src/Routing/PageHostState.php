<?php
declare(strict_types=1);

namespace Drift\Routing;

use Drift\Widget\Animation\AnimationController;
use Drift\Widget\BuildContext;
use Drift\Widget\Column;
use Drift\Widget\Animation\Curve;
use Drift\Widget\ErrorBoundary;
use Drift\Widget\Expanded;
use Drift\Widget\Offstage;
use Drift\Widget\Opacity;
use Drift\Widget\Stack;
use Drift\Widget\State;
use Drift\Widget\Widget;

/**
 * `PageHost` 的 State：路由身份 + 页面实例缓存（§12.1 第 4/7 条）。
 *
 * 两件事必须由它（而不是控件）持有：
 * ① **页面 Widget 缓存** —— 控件每次重建都可能是新实例描述，缓存放控件上会在
 *    重建时被重新填；放 State 上才跨重建活着。
 * ② **路由表** —— 首次挂载时冻结。表是数据、一次给定；跟着重建换表会让已缓存的
 *    页面与表不同源（旧表造的页留在缓存里，新表却以为自己是权威）。
 *
 * **缓存键统一是 `Route::key()`**（含参数）：同一路由不同参数 = 不同页面实例。
 *   Offstage 的 widget key 仍按旧锚点写（`NamedRoute` 用 `page:<id>`，参数路由用
 *   `page:route:<key>`），与缓存键解耦 ⇒ 既有页面探针锚点不变、自定义路由也不与具名页撞槽。
 * **懒挂载与留存**：未访问的路由不构造、不挂载；访问过的槽留在 `Stack` 里 `Offstage` 保活。
 *   源是 `Router` 时，带参数路由只保留仍在导航栈里的页——被弹出 / 替换掉的页在下次
 *   重建时移出缓存（Element 随之卸载 dispose），避免参数域名缓存无界增长；
 *   `NamedRoute`（顶级页 / tab）仍全量保活。转场中的退场页保留到淡出结束。
 *
 * **页名不是字段状态**：`build()` 里读一次源（`Readable::get()`）就是订阅，
 *   源变 ⇒ 本 State 标脏 ⇒ 重建时重新读。
 *
 * **容器恒为 `Stack`，不是"平时 `Column`、转场期 `Stack`"**：换容器类型会让
 *   整棵子树换 Element，页面的 `State` 全部 dispose —— 保活（本类的核心价值）
 *   当场失效。同形是硬约束，转场只改"哪几页可见、各自多透明"。
 *
 * @internal
 */
final class PageHostState extends State
{
    private ?RouteTable $table = null;

    /** 最近一次 build 用的页面名（`NamedRoute` 的 id，否则为路由 key） */
    private string $page = '';

    /** 最近一次 build 的路由 key（缓存 / 转场身份） */
    private string $pageKey = '';

    /** @var array<string, Route> 路由 key → 路由对象（页面工厂按它 build） */
    private array $routes = [];

    /** @var array<string, Widget> 路由 key → 页面 Widget。**只造一次** */
    private array $pages = [];

    /** @var array<string, true> 已访问路由 key 集合（首次成为当前页时登记） */
    private array $visited = [];

    /** @var array<string, AnimationController> 路由 key → 出场进度（仅转场模式，懒建） */
    private array $fades = [];

    /** @var array<string, int> 路由 key → slide 方向（±1）；收口清空，打断保留已入场页方向 */
    private array $slideDirs = [];

    public function initState(): void
    {
        /** @var PageHost $widget */
        $widget = $this->widget();
        $this->table = $widget->routeTable();
    }

    public function page(): string
    {
        return $this->page;
    }

    /** @internal 冒烟夹具读它：已访问（已构造）页面实例数，证明缓存只造一次 */
    public function cachedCount(): int
    {
        return \count($this->pages);
    }

    public function build(BuildContext $ctx): Widget
    {
        /** @var PageHost $widget */
        $widget = $this->widget();

        $route = $widget->currentRoute();
        $source = $widget->source();
        if ($route === null) {
            // 读 = 订阅：源（格子 / 派生值）变化会让本 State 重建，重新读一次。
            $value = $source?->get();
            if ($value instanceof Route) {
                $route = $value;
            } elseif (\is_string($value) && $value !== '') {
                $route = new NamedRoute($value);
            }
        }

        $key = $route?->key() ?? '';
        $name = $route instanceof NamedRoute ? $route->id : $key;
        if ($key !== $this->pageKey) {
            $this->beginTransition($this->pageKey, $key);
            $this->pageKey = $key;
        }
        $this->page = $name;

        $table = $this->table;
        if ($table === null || $route === null || $key === '') {
            return Offstage::make(new NoPage(), true);
        }

        $inTable = $table->has($route);
        if ($inTable) {
            $this->visited[$key] = true;
            $this->routes[$key] = $route;
        }

        $this->pruneStackPages($source, $key);

        $hosted = [];
        foreach (\array_keys($this->visited) as $visitedKey) {
            // 未访问的路由不建槽：构造工厂与子树挂载都推迟到首次进入。
            // Key 是刚需：所有 Offstage 同类，无 Key 时 diff 退化为按位置配对。
            $hosted[] = $this->slot($visitedKey, $visitedKey === $key, $ctx->width);
        }

        // 当前路由不在表里 ⇒ 什么都不显示（开放域，§12.1 第 2 条）
        if (!$inTable) {
            $hosted[] = Offstage::make(new NoPage(), true);
        }

        return $this->stack($hosted);
    }

    /**
     * 源是 `Router` 时：带参数路由只保留仍在导航栈里的页（`NamedRoute` 保活不变，
     * 转场中的退场页保留到淡出结束）。
     */
    private function pruneStackPages(?object $source, string $currentKey): void
    {
        if (!$source instanceof Router || $this->visited === []) {
            return;
        }
        $keep = [];
        foreach ($source->stack() as $route) {
            $keep[$route->key()] = true;
        }
        foreach (\array_keys($this->visited) as $visitedKey) {
            if (isset($keep[$visitedKey]) || $visitedKey === $currentKey) {
                continue;
            }
            $route = $this->routes[$visitedKey] ?? null;
            if ($route instanceof NamedRoute) {
                continue;
            }
            $fade = $this->fades[$visitedKey] ?? null;
            if ($fade !== null && $fade->value() > 0.0) {
                continue;
            }
            unset(
                $this->visited[$visitedKey],
                $this->pages[$visitedKey],
                $this->routes[$visitedKey],
                $this->fades[$visitedKey],
                $this->slideDirs[$visitedKey],
            );
        }
    }

    /**
     * 转场期每帧推进进度。
     *
     * **`markDirty()` 而不是 `setCompose()` 直写盒**：alpha 是 `build()` 里的
     *   **声明值**，不重建就画不出新值。
     * **收口那帧也要重建**：可见性由 alpha 决定，alpha 落到 0 却不重建，退场页
     *   会永远留在 `Stack` 里参与排版（且 `Stack` 取 max 尺寸会被它撑歪）。
     */
    public function tickFrame(float $timestampMs): bool
    {
        if ($this->fades === []) {
            return false;
        }

        $busy = false;
        foreach ($this->fades as $fade) {
            if ($fade->tick($timestampMs)) {
                $busy = true;
            }
        }

        if ($busy) {
            $this->markDirty();
        } elseif ($this->slideDirs !== []) {
            $this->slideDirs = [];
        }

        return $busy;
    }

    private function slot(string $key, bool $isCurrent, float $width): Widget
    {
        $page = $this->pageFor($key);

        if ($this->transitionMs() > 0.0) {
            // `??` 先收成局部：缺失键用 `?->` 会先报 "Undefined array key"。
            $fade = $this->fades[$key] ?? null;
            $alpha = $fade !== null ? $fade->value() : ($isCurrent ? 1.0 : 0.0);
            // `inert` 而不是 `disabled`：退场页还画着，但对交互已经不存在。
            $page = Opacity::make($alpha, $page)->inert(!$isCurrent);
            $effect = $this->transitionEffect();
            if ($effect !== null) {
                if ($effect->isScale()) {
                    $from = $effect->scaleFrom();
                    $page = $page->scale($from + (1.0 - $from) * $alpha);
                } elseif ($effect->isSlide()) {
                    $dir = $this->slideDirs[$key] ?? 0;
                    if ($dir !== 0) {
                        $offset = $width * $effect->slideFraction() * (1.0 - $alpha);
                        $page = $page->translate($dir * $offset, 0.0);
                    }
                }
            }
            $visible = $isCurrent || $alpha > 0.0;
        } else {
            $visible = $isCurrent;
        }

        $route = $this->routes[$key] ?? null;
        // 具名页保留旧锚点 `page:<id>`；参数路由加 `route:` 前缀避免与具名 id 撞槽。
        $slot = $route instanceof NamedRoute ? $route->id : 'route:' . $key;

        return Offstage::make($page, $visible)->key('page:' . $slot);
    }

    /** @param list<Widget> $hosted */
    private function stack(array $hosted): Widget
    {
        $stack = Stack::make($hosted);

        $widget = $this->widget();
        if ($widget instanceof PageHost && $widget->isExpanded()) {
            return Column::make([Expanded::make($stack)]);
        }

        return $stack;
    }

    private function transitionMs(): float
    {
        $widget = $this->widget();

        return $widget instanceof PageHost ? $widget->transitionMs() : 0.0;
    }

    private function transitionEffect(): ?PageTransition
    {
        $widget = $this->widget();

        return $widget instanceof PageHost ? $widget->transitionEffectValue() : null;
    }

    /**
     * 起一段转场：新页入场、旧页出场。
     *
     * **只动这两页**。被打断时上一轮那个退场页自己会跑完（它的终点本来就是 0）。
     */
    private function beginTransition(string $from, string $to): void
    {
        $duration = $this->transitionMs();

        if ($duration <= 0.0 || $to === '') {
            return;
        }

        $dir = 0;
        $widget = $this->widget();
        $effect = $widget instanceof PageHost ? $widget->transitionEffectValue() : null;
        if ($from !== '' && $widget instanceof PageHost && $effect !== null && $effect->isSlide()) {
            $source = $widget->source();
            $action = $source instanceof Router ? $source->lastAction() : null;
            if ($action === NavigationAction::Push || $action === NavigationAction::Forward) {
                $dir = 1;
            } elseif ($action === NavigationAction::Pop) {
                $dir = -1;
            }
        }
        if ($dir === 0) {
            $this->slideDirs = [];
        } else {
            // 已在本轮转场里的页保留方向（打断时从当前位移继续），新页按动作方向入场。
            if (!isset($this->slideDirs[$to])) {
                $this->slideDirs[$to] = $dir;
            }
            if (!isset($this->slideDirs[$from])) {
                $this->slideDirs[$from] = -$dir;
            }
        }

        // 首帧（`$from` 是空串）不转场：首页直接到位。
        if ($from === '') {
            $this->fadeFor($to, $duration)->jumpTo(1.0);

            return;
        }

        $this->fadeFor($to, $duration)->forward();

        $leave = $this->fades[$from] ?? null;
        if ($leave === null) {
            $leave = $this->fadeFor($from, $duration);
            $leave->jumpTo(1.0);
        }
        $leave->reverse();
    }

    private function fadeFor(string $key, float $durationMs): AnimationController
    {
        $fade = $this->fades[$key] ?? null;
        if ($fade === null) {
            $fade = AnimationController::make($durationMs)->curve(Curve::easeInOutCubic());
            // 起手直接登记宿主（A251）：不绑就是每次转场全树扫一遍发现动画。
            $owner = $this->element();
            if ($owner !== null) {
                $fade->bindOwner($owner);
            }
            $this->fades[$key] = $fade;
        } else {
            $fade->duration($durationMs);
        }

        return $fade;
    }

    private function pageFor(string $key): Widget
    {
        if (!isset($this->pages[$key])) {
            /** @var PageHost $widget */
            $widget = $this->widget();
            $route = $this->routes[$key] ?? null;
            $page = ($route !== null ? $this->table?->build($route) : null) ?? new NoPage();
            // 默认给每个路由页面套一层边界（A45）：这里而非 Page::host() 才是
            // 页面生命周期的唯一漏斗 —— 缓存与 Offstage 保活都在这里。
            if ($widget instanceof PageHost && $widget->guardsPages()) {
                $label = $route instanceof NamedRoute ? $route->id : $key;
                $page = ErrorBoundary::make($page, $label);
            }
            $this->pages[$key] = $page;
        }

        return $this->pages[$key];
    }
}
