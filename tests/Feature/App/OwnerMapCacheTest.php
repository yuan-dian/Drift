<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\App;

use Drift\Core\Pipeline;
use Drift\Dev\Smoke\App\ScrollApplication;
use Drift\Dev\Smoke\Frame\SurfaceProbe;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Widget\Text;

/**
 * `elementAt()` 的 `盒 → Element` 映射缓存。
 *
 * 这条链是 move 分支每帧都走的（悬停），而全树重建映射实测 0.4ms / 2000 元素。
 * 悬停态**不住 Element**（推给盒的 `hoverProgress`）⇒ 整段悬停里内容版本号不动，
 * 缓存必然命中；一旦树重建就必须作废，否则会指向已卸载的根。
 *
 * ★ 判据只能落在**重建次数**上：落在"耗时变短"上是噪声判据，落在"结果一样"上恒真。
 */
final class OwnerMapCacheTest extends SmokeTestCase
{
    private static function boot(): ScrollApplication
    {
        $c = BoxConstraints::tight(new Size(320.0, 240.0));
        $app = new ScrollApplication();
        $app->attach(new SurfaceProbe(), $c);
        $app->frame(16.0, $c);

        return $app;
    }

    public function testSameVersionBuildsOnce(): void
    {
        $app = self::boot();
        $focus = $app->focus();
        $root = $app->root();
        $hit = $focus === null || $root === null ? null : $focus->hitTest(20.0, 20.0, $root);
        check('Element 映射 · 命中一个盒（前置）', $hit !== null);
        if ($focus === null || $root === null || $hit === null) {
            return;
        }

        $before = $focus->ownerMapBuilds();
        for ($i = 0; $i < 100; $i++) {
            $focus->elementAt($root, $hit);
        }
        check(
            'Element 映射 · 同一版本连调 100 次 ⇒ 只建 1 次（悬停稳态）',
            $focus->ownerMapBuilds() === $before + 1,
            'builds=' . ($focus->ownerMapBuilds() - $before),
        );

        // 内容版本变了 = 树重建过 ⇒ 必须作废，否则映射指向已卸载的根
        Pipeline::current()->bumpContent();
        $focus->elementAt($root, $hit);
        check(
            'Element 映射 · 内容版本变 ⇒ 重建一次（不作废会指向死根）',
            $focus->ownerMapBuilds() === $before + 2,
            'builds=' . ($focus->ownerMapBuilds() - $before),
        );
    }

    /** 主树与浮层是各自的树：合成一张表会互相覆盖 */
    public function testEachRootHasItsOwnMap(): void
    {
        $app = self::boot();
        $focus = $app->focus();
        if ($focus === null) {
            return;
        }

        $app->showMenu(Text::make('面板'));
        $app->frame(17.0, BoxConstraints::tight(new Size(320.0, 240.0)));
        $entry = $app->overlays()->top();
        $box = $entry?->element?->effectiveBox();
        check('Element 映射 · 浮层已挂载（前置）', $entry !== null && $box !== null);
        if ($entry === null || $entry->element === null || $box === null) {
            return;
        }

        $before = $focus->ownerMapBuilds();
        $focus->elementAt($entry->element, $box);
        $focus->elementAt($entry->element, $box);
        check(
            'Element 映射 · 浮层根单独建一次，两次查询只建一次（按根分开缓存）',
            $focus->ownerMapBuilds() === $before + 1,
            'builds=' . ($focus->ownerMapBuilds() - $before),
        );
    }
}
