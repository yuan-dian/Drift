<?php
declare(strict_types=1);

namespace App\Users\Store;

use Drift\App\Restoration\RestorableValue;
use Drift\Core\Readable;
use Drift\Routing\NamedRoute;
use Drift\Routing\Route;
use Drift\Routing\Router;
use Drift\State\Cell;
use Drift\Theme\SystemTheme;

/**
 * 跨页共享态：导航 + 状态栏 + 主题。
 *
 * ★ **三个独立格子，不冲突**（2026-11-22 从 `extends Subject` 迁来）：它们
 *   变化频率差得远（页名一次点击一个、状态栏每次命令一句、主题几乎不变），
 *   合成一次广播就是让"切页"顺带重建状态栏。
 * ★ **导航存档只在 `changed()` 一处发生**：漏一处冷启动就回首页。
 * ★ 导航身份是 `Router` 里的 `Route` 值对象，它本身实现 `Readable` ⇒
 *   `PageHost::from($this->nav)` 读一次就是订阅，同时支持带参数的用户详情路由。
 */
final class AppStore
{
    private Cell $statusLine;

    /** 主题：`app.theme` 命令写入；Root 目前跟随系统主题（见 `UsersRoot::build()`） */
    private Cell $systemTheme;

    private Router $nav;

    private ?RestorableValue $navState;

    public function __construct(?Router $nav = null, ?RestorableValue $navState = null)
    {
        $this->nav = $nav ?? new Router(new NamedRoute('users'));
        $this->navState = $navState;

        $this->statusLine = Cell::of('就绪')->named('users.statusLine');
        $this->systemTheme = Cell::of(SystemTheme::Light)->named('users.systemTheme');
    }

    public function currentPage(): string
    {
        $route = $this->nav->current();

        return $route instanceof NamedRoute ? $route->id : ($route?->key() ?? '');
    }

    /** 路由通道（`PageHost::from()` 用：读它 = 订它，值对象含参数） */
    public function pageSource(): Readable
    {
        return $this->nav;
    }

    public function nav(): Router
    {
        return $this->nav;
    }

    public function statusLine(): string
    {
        $line = $this->statusLine->get();

        return \is_string($line) ? $line : '';
    }

    public function systemTheme(): SystemTheme
    {
        $theme = $this->systemTheme->get();

        return $theme instanceof SystemTheme ? $theme : SystemTheme::Light;
    }

    /** 字符串用于 `nav.<page>` 命令；带参数路由传 `Route` 值对象。 */
    public function navigate(string|Route $route): void
    {
        $route = \is_string($route) ? new NamedRoute($route) : $route;
        if ($this->nav->current()?->key() === $route->key()) {
            return;
        }
        if ($this->nav->push($route)) {
            $this->changed();
        }
    }

    /** 提交表单后回列表：换栈顶而不是再压一层（否则按返回又回到注册页）。 */
    public function replace(string|Route $route): void
    {
        $route = \is_string($route) ? new NamedRoute($route) : $route;
        if ($this->nav->replace($route)) {
            $this->changed();
        }
    }

    public function back(): bool
    {
        if (!$this->nav->pop()) {
            return false;
        }
        $this->changed();

        return true;
    }

    public function forward(): bool
    {
        if (!$this->nav->forward()) {
            return false;
        }
        $this->changed();

        return true;
    }

    /** 导航变更的唯一写者：存档 + 路由格子一起做。 */
    private function changed(): void
    {
        $this->navState?->set($this->nav->toArray());
    }

    public function say(string $line): void
    {
        $this->statusLine->set($line);
    }

    public function setSystemTheme(SystemTheme $t): void
    {
        $this->systemTheme->set($t);
    }
}
