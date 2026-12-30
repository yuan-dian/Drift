<?php
declare(strict_types=1);

namespace Drift\Routing;

use Drift\Core\Readable;
use Drift\Diagnostics;
use Drift\State\Cell;

/**
 * 路由栈：导航状态的唯一持有者（当前路由 + 历史 + 守卫）。
 *
 * 与 `RouteTable` 分工：表是静态声明（路由类 → 工厂），本类管「现在在哪、
 * 怎么返回、参数是什么」。实现 `Readable`：`get()` 在 build 期读 = 订阅；
 * `current()` 用 `peek()` 不订阅。
 *
 * 栈项是 `Route` 值对象（含参数）——`toArray()` / `fromArray()` 负责窗口存档
 * 与冷启动恢复；`fromArray()` 按 `Route::kind()` 查调用方给的解码器表（默认只认
 * `NamedRoute`），不做动态类名反射，保持可达性分析静态可见。解码失败写一条
 * degraded 诊断并回落 `$home`。
 *
 * 当前路由的格子按 `key()` 判等：`replace()` 成同一路由不通知订阅者。
 *
 * @api
 */
final class Router implements Readable
{
    /** @var list<Route> */
    private array $stack = [];

    private int $index = 0;

    /** 最近一次成功导航动作（转场方向等）；冷启动恢复 / 初始为 null */
    private ?NavigationAction $lastAction = null;

    /** 当前路由（`Route|null`）；格子按路由 key 门控通知 */
    private Cell $current;

    /** @var list<\Closure(Route, ?Route, NavigationAction): ?Route> */
    private array $guards = [];

    /** @var null|\Closure(array<string, mixed>): void */
    private $onChange;

    /** @var array<string, \Closure(array<string, mixed>): ?Route> */
    private array $codecs;

    /**
     * @param null|\Closure(array<string, mixed>): void $onChange
     * @param null|array<string, \Closure(array<string, mixed>): ?Route> $codecs kind → 解码器（覆盖默认的 named）
     */
    public function __construct(
        ?Route $home = null,
        ?\Closure $onChange = null,
        ?array $codecs = null,
    ) {
        if ($home !== null) {
            $this->stack = [$home];
        }
        $this->index = $this->stack === [] ? -1 : 0;
        $this->onChange = $onChange;
        $this->codecs = [
            NamedRoute::kind() => static fn (array $data): ?Route => NamedRoute::fromArray($data),
        ];
        if ($codecs !== null) {
            foreach ($codecs as $kind => $codec) {
                $this->codecs[(string) $kind] = $codec;
            }
        }
        $this->current = Cell::of($this->stack[0] ?? null)
            ->equalsBy(static function (mixed $a, mixed $b): bool {
                if ($a instanceof Route && $b instanceof Route) {
                    return $a->key() === $b->key();
                }

                return $a === $b;
            })
            ->named('router.current');
    }

    /**
     * 从存档恢复。非法存档一律回到 `$home`（外部文件不应让启动失败）；
     * 遇未知 `kind` 或解码失败写 degraded 诊断，方便定位应用漏注册的解码器。
     *
     * @param array<string, mixed> $state
     * @param null|\Closure(array<string, mixed>): void $onChange
     * @param null|array<string, \Closure(array<string, mixed>): ?Route> $codecs
     */
    public static function fromArray(
        array $state,
        ?Route $home = null,
        ?\Closure $onChange = null,
        ?array $codecs = null,
    ): self {
        $router = new self($home, $onChange, $codecs);
        $entries = $state['stack'] ?? null;
        $index = $state['index'] ?? null;
        if (!\is_array($entries) || $entries === [] || !\is_int($index)) {
            return $router;
        }

        $stack = [];
        foreach ($entries as $entry) {
            if (!\is_array($entry)) {
                return $router;
            }
            $kind = $entry['kind'] ?? null;
            $codec = \is_string($kind) ? ($router->codecs[$kind] ?? null) : null;
            if ($codec === null) {
                Diagnostics::degraded(
                    'routing/decode',
                    '导航存档含未注册的路由类型：' . (\is_string($kind) ? $kind : '（缺 kind）'),
                );

                return $router;
            }
            $route = $codec($entry);
            if (!$route instanceof Route) {
                Diagnostics::degraded('routing/decode', '导航存档路由解码失败：' . $kind);

                return $router;
            }
            $stack[] = $route;
        }
        if ($stack === []) {
            return $router;
        }

        $router->stack = $stack;
        $router->index = \max(0, \min($index, \count($stack) - 1));
        $router->current->set($stack[$router->index]);

        return $router;
    }

    /**
     * 当前路由（不订阅）。
     *
     * @api
     */
    public function current(): ?Route
    {
        $route = $this->current->peek();

        return $route instanceof Route ? $route : null;
    }

    /**
     * `Readable`：build 期读 = 订阅；帧外读只是取值。
     *
     * @api
     */
    public function get(): ?Route
    {
        $value = $this->current->get();

        return $value instanceof Route ? $value : null;
    }

    /**
     * @api
     * @return list<Route>
     */
    public function stack(): array
    {
        return $this->stack;
    }

    /** @api */
    public function index(): int
    {
        return $this->index;
    }

    /** @api */
    public function canPop(): bool
    {
        return $this->index > 0;
    }

    /** @api */
    public function canGoForward(): bool
    {
        return $this->index < \count($this->stack) - 1;
    }

    /**
     * 最近一次成功导航的动作（转场方向等用途）；冷启动恢复 / 初始为 null。
     *
     * @api
     */
    public function lastAction(): ?NavigationAction
    {
        return $this->lastAction;
    }

    /**
     * 入栈：新路由截断前进历史（浏览器语义）。重复入栈同一路由不拦截（应用层决定是否短路）。
     *
     * @api
     */
    public function push(Route $route): bool
    {
        $before = $this->toArray();
        $from = $this->stack[$this->index] ?? null;
        $target = $this->applyGuards($route, $from, NavigationAction::Push);
        if ($target === null) {
            return false;
        }
        $this->stack = \array_slice($this->stack, 0, $this->index + 1);
        $this->stack[] = $target;
        $this->index = \count($this->stack) - 1;
        $this->lastAction = NavigationAction::Push;
        $this->sync($before);

        return true;
    }

    /**
     * 返回上一页。守卫拒绝 / 已在栈底 ⇒ false；守卫可把落点重定向为别的路由。
     *
     * @api
     */
    public function pop(): bool
    {
        if ($this->index <= 0) {
            return false;
        }
        $before = $this->toArray();
        $from = $this->stack[$this->index];
        $target = $this->applyGuards($this->stack[$this->index - 1], $from, NavigationAction::Pop);
        if ($target === null) {
            return false;
        }
        $this->stack[$this->index - 1] = $target;
        $this->index--;
        $this->lastAction = NavigationAction::Pop;
        $this->sync($before);

        return true;
    }

    /**
     * 前进（浏览器语义）。
     *
     * @api
     */
    public function forward(): bool
    {
        if (!$this->canGoForward()) {
            return false;
        }
        $before = $this->toArray();
        $from = $this->stack[$this->index];
        $target = $this->applyGuards($this->stack[$this->index + 1], $from, NavigationAction::Forward);
        if ($target === null) {
            return false;
        }
        $this->stack[$this->index + 1] = $target;
        $this->index++;
        $this->lastAction = NavigationAction::Forward;
        $this->sync($before);

        return true;
    }

    /**
     * 替换栈顶并截断前进历史（顶级导航切换）。空栈上调用等价于 `reset()`。
     *
     * @api
     */
    public function replace(Route $route): bool
    {
        $before = $this->toArray();
        $from = $this->stack[$this->index] ?? null;
        $target = $this->applyGuards($route, $from, NavigationAction::Replace);
        if ($target === null) {
            return false;
        }
        if ($this->index < 0) {
            $this->stack = [$target];
            $this->index = 0;
        } else {
            $this->stack = \array_slice($this->stack, 0, $this->index + 1);
            $this->stack[$this->index] = $target;
        }
        $this->lastAction = NavigationAction::Replace;
        $this->sync($before);

        return true;
    }

    /**
     * 清栈并以给定路由作为新栈底（登录后回首页等）。
     *
     * @api
     */
    public function reset(Route $route): bool
    {
        $before = $this->toArray();
        $from = $this->stack[$this->index] ?? null;
        $target = $this->applyGuards($route, $from, NavigationAction::Reset);
        if ($target === null) {
            return false;
        }
        $this->stack = [$target];
        $this->index = 0;
        $this->lastAction = NavigationAction::Reset;
        $this->sync($before);

        return true;
    }

    /**
     * 加一个守卫：收到目标路由、来源路由（栈空为 null）与动作类型；
     * 返回放行的路由（可重定向）或 `null` 拦下。
     *
     * @param \Closure(Route, ?Route, NavigationAction): ?Route $guard
     * @api
     */
    public function guard(\Closure $guard): self
    {
        $this->guards[] = $guard;

        return $this;
    }

    /**
     * @api
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $stack = [];
        foreach ($this->stack as $route) {
            $stack[] = $route->toArray();
        }

        return ['stack' => $stack, 'index' => $this->index];
    }

    private function applyGuards(Route $route, ?Route $from, NavigationAction $action): ?Route
    {
        foreach ($this->guards as $guard) {
            $next = $guard($route, $from, $action);
            if (!$next instanceof Route) {
                return null;
            }
            $route = $next;
        }

        return $route;
    }

    /** @param array<string, mixed> $before 变更前快照：只有真变更才通知 onChange */
    private function sync(array $before): void
    {
        $this->current->set($this->stack[$this->index] ?? null);
        if ($this->onChange === null) {
            return;
        }
        $after = $this->toArray();
        if ($after !== $before) {
            ($this->onChange)($after);
        }
    }
}
