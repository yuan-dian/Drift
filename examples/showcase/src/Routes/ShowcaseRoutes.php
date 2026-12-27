<?php
declare(strict_types=1);

namespace App\Showcase\Routes;

use Drift\Routing\NavItem;
use Drift\Routing\RouteTable;
use Drift\Widget\Page;
use Drift\Widget\Widget;

/**
 * 示例台导航入口：读构建期生成的 `RouteManifest::entries()`，运行期零反射。
 *
 * 新增页写 `public static function route(): NavItem` 后跑
 * `php tools/gen-route-manifest.php`，`verify` 的 sceneset step 盯清单漂移。
 * 清单直接调每页的静态 `route()`，tree shaking 静态可见、运行期零反射。
 *
 * @api
 */
final class ShowcaseRoutes
{
    /**
     * @return list<NavItem>
     */
    public static function entries(): array
    {
        return RouteManifest::entries();
    }

    /**
     * @return list<class-string>
     */
    public static function classes(): array
    {
        $out = [];
        foreach (self::entries() as $item) {
            $out[] = $item->pageClass;
        }

        return $out;
    }

    /**
     * 装配顶级路由表：默认用生成清单里的静态工厂；需要领域依赖的页由组合根覆写。
     *
     * @param array<class-string, \Closure(): Widget|Page> $pageFactories
     */
    public static function table(array $pageFactories): RouteTable
    {
        return RouteTable::make()->navItems(self::entries(), $pageFactories);
    }
}
