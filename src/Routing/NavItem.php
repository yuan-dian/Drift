<?php
declare(strict_types=1);

namespace Drift\Routing;

use Drift\Widget\IconName;
use Drift\Widget\Page;
use Drift\Widget\Widget;

/**
 * 顶级导航条目：导航身份（id / title / icon）+ 可选默认页面工厂。
 *
 * 与路由身份分开：侧栏 / 抽屉的导航条目只有顶级页才有；带参数的详情页
 * 只有 `Route`，不产生导航条目。
 * 页面构造器需要注入依赖时 `$build` 可传 `null`，由组合根的 `pageFactories`
 * 按 `pageClass` 提供工厂（漏提供由 `RouteTable::navItems()` 报错，而不是留一个
 * 调不通的 `new self()` 死闭包）。
 *
 * @api
 */
final readonly class NavItem
{
    /**
     * @param null|\Closure(): Widget|Page $build
     */
    public function __construct(
        public string $id,
        public string $title,
        public IconName $icon,
        public string $pageClass,
        public ?\Closure $build = null,
    ) {
    }

    /**
     * 对应的顶级路由身份。
     *
     * @api
     */
    public function route(): NamedRoute
    {
        return new NamedRoute($this->id);
    }
}
