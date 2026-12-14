<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Layout;

use Drift\Dev\Smoke\Layout\SolidBox;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Layout\RenderProxy;
use Drift\Layout\RenderStack;
use Drift\Rendering\Modifier;

/**
 * `inert()` 的命中语义：**穿透**，不是吸收。
 *
 * 这是它与 `disabled()` 唯一但决定性的差别 —— 转场退场的旧页要画着，点击却必须
 * 落到它下面的新页上。把两者写成同一个"都不接"的早退，画面上完全看不出来，
 * 只有用户点了一下没反应。
 *
 * ★ 纯布局，不依赖帧驱动 ⇒ Unit 层。
 */
final class InertTest extends SmokeTestCase
{
    public function testInertPassesThroughWhileDisabledSwallows(): void
    {
        $below = new SolidBox(new Size(50.0, 50.0), 50.0, 50.0);
        $covered = new SolidBox(new Size(50.0, 50.0), 50.0, 50.0);

        $inert = new RenderProxy();
        $inert->setMods((new Modifier())->withInert(true));
        $inert->setChild($covered);

        $stack = new RenderStack();
        $stack->addChild($below);
        $stack->addChild($inert);
        $stack->layout(BoxConstraints::loose(new Size(100.0, 100.0)));

        $hit = $stack->hitTest(10.0, 10.0);
        check(
            'Layout · inert 穿透：上层惰性 ⇒ 命中落到下层兄弟（不是上层、也不是 null）',
            $hit === $below,
            '实际命中 ' . ($hit === $below ? '下层' : ($hit === $inert ? '惰性层自己' : \get_debug_type($hit))),
        );

        // 反证：同样位置换成 disabled ⇒ 上层自己接住。两条判据必须成对，
        // 否则"实现成直接返回 null"与"实现成两者同路"都能让单条判据通过。
        $swallow = new RenderProxy();
        $swallow->setMods((new Modifier())->withDisabled(true));
        $swallow->setChild(new SolidBox(new Size(50.0, 50.0), 50.0, 50.0));

        $other = new SolidBox(new Size(50.0, 50.0), 50.0, 50.0);
        $stack2 = new RenderStack();
        $stack2->addChild($other);
        $stack2->addChild($swallow);
        $stack2->layout(BoxConstraints::loose(new Size(100.0, 100.0)));

        check(
            'Layout · disabled 吸收：禁用层自己接住，下层接不到',
            $stack2->hitTest(10.0, 10.0) === $swallow,
            '实际命中 ' . \get_debug_type($stack2->hitTest(10.0, 10.0)),
        );

        $this->flushChecks();
    }

    public function testInertIsSubtreeWide(): void
    {
        $leaf = new SolidBox(new Size(40.0, 40.0), 40.0, 40.0);

        $outer = new RenderProxy();
        $outer->setMods((new Modifier())->withInert(true));
        $outer->setChild($leaf);
        $outer->layout(BoxConstraints::loose(new Size(100.0, 100.0)));

        // 盒外一律 null；盒内也不能命中叶子 —— 父层早退，子树根本没被问
        check(
            'Layout · inert 是子树级：盒内命中也是 null（父层早退，叶子不被问）',
            $outer->hitTest(10.0, 10.0) === null && $outer->hitTest(-1.0, -1.0) === null,
            '盒内 ' . \get_debug_type($outer->hitTest(10.0, 10.0)),
        );

        $this->flushChecks();
    }
}
