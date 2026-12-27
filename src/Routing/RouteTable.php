<?php
declare(strict_types=1);

namespace Drift\Routing;

use Drift\Errors;
use Drift\Widget\Page;
use Drift\Widget\Widget;

/**
 * 路由表：**数据**，不是控件（§12.1 第 7 条）。
 *
 * 两种登记方式，对应两类路由身份：
 *  · `route($routeClass, $factory)` —— 按路由值对象类（带参数，如 `UserDetailRoute`）；
 *    工厂收到该路由对象，参数强类型。
 *  · `named($id, $factory)` —— `NamedRoute` 的便捷入口（顶级页 / 无参数切换）。
 *
 * ★ 值是**闭包工厂**而不是页面实例：路由表是数据，不该绑死在一棵具体树上。
 *   工厂在首次进入时调一次，之后由 `PageHostState` 按 `$route->key()` 缓存实例 ——
 *   切页不再重造，`State` 才保得住；同一路由不同参数 = 不同 key = 不同实例。
 *
 * @api
 */
final class RouteTable
{
    /** @var array<string, \Closure(Route): Widget> 路由类 → 工厂 */
    private array $routes = [];

    /** @var array<string, \Closure(): Widget> NamedRoute id → 工厂 */
    private array $named = [];

    private function __construct()
    {
    }

    /**
     * @api
     */
    public static function make(): self
    {
        return new self();
    }

    /**
     * 按路由值对象类注册（带参数路由）。
     *
     * @param string $routeClass `Route` 实现类名
     * @param callable(Route): Widget $factory 页面工厂（形参可声明具体路由类）
     *
     * @api
     */
    public function route(string $routeClass, callable $factory): self
    {
        if (isset($this->routes[$routeClass])) {
            // 与 CommandRouter 同名重复同一条理由：后注册静默覆盖 ⇒ 上线后
            // "导航到某页却没反应"且查不出为什么（G2）。
            Errors::report(\sprintf('路由 %s 已注册，重复注册会静默覆盖', $routeClass));
        }

        $this->routes[$routeClass] = $factory;

        return $this;
    }

    /**
     * 注册一条无参数页名路由（`NamedRoute` 便捷入口）。
     *
     * @param callable(): Widget $factory 页面工厂
     *
     * @api
     */
    public function named(string $id, callable $factory): self
    {
        if (isset($this->named[$id])) {
            Errors::report(\sprintf('路由 %s 已注册，重复注册会静默覆盖', $id));
        }

        $this->named[$id] = $factory;

        return $this;
    }

    /**
     * 用页面声明的 `NavItem` 清单装配顶级页路由（`NamedRoute`）。
     * 工厂统一做 `Page::host()` 包装；需要注入依赖的页由组合根按页面类覆写工厂。
     *
     * @param list<NavItem> $items 导航条目（id 唯一，否则重复注册报错）
     * @param array<class-string, \Closure(): Widget|Page> $pageFactories 页面类 → 覆写工厂
     *
     * @api
     */
    public function navItems(array $items, array $pageFactories = []): self
    {
        foreach ($items as $item) {
            $build = $pageFactories[$item->pageClass] ?? $item->build;
            if ($build === null) {
                Errors::report(\sprintf('页面 %s 需要依赖注入，必须在 pageFactories 里提供工厂', $item->pageClass));
            }
            $this->named($item->id, static function () use ($build): Widget {
                if ($build === null) {
                    return new NoPage();
                }
                $page = $build();

                return $page instanceof Page ? $page->host() : $page;
            });
        }

        return $this;
    }

    /**
     * 造一页。未命中 ⇒ `null`（开放域 ⇒ 由调用方的 `default` 分支处理）。
     *
     * @api
     */
    public function build(Route|string $route): ?Widget
    {
        $route = $this->asRoute($route);
        if ($route instanceof NamedRoute && isset($this->named[$route->id])) {
            return ($this->named[$route->id])();
        }
        $class = \get_class($route);
        if (isset($this->routes[$class])) {
            return ($this->routes[$class])($route);
        }

        return null;
    }

    /**
     * @api
     */
    public function has(Route|string $route): bool
    {
        $route = $this->asRoute($route);
        if ($route instanceof NamedRoute && isset($this->named[$route->id])) {
            return true;
        }

        return isset($this->routes[\get_class($route)]);
    }

    /**
     * 已注册的具名路由（`NamedRoute` 的 id），按注册顺序。
     *
     * @return list<string>
     * @api
     */
    public function namedIds(): array
    {
        return \array_keys($this->named);
    }

    /**
     * 已注册的参数路由类名，按注册顺序。
     *
     * @return list<string>
     * @api
     */
    public function routeClasses(): array
    {
        return \array_keys($this->routes);
    }

    /**
     * 两张注册表的合集（先具名后路由类）—— devtools 列举 + "死路由"检查的静态输入。
     *
     * @return list<string>
     * @api
     */
    public function names(): array
    {
        return \array_merge($this->namedIds(), $this->routeClasses());
    }

    private function asRoute(Route|string $route): Route
    {
        return \is_string($route) ? new NamedRoute($route) : $route;
    }
}
