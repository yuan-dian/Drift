<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Layout;

use Drift\Dev\Smoke\Layout\LayoutCountBox;
use Drift\Dev\Smoke\Layout\LayoutCountWidget;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Rendering\Color;
use Drift\Rendering\DisplayList;
use Drift\Rendering\Modifier;
use Drift\Rendering\RecordingCanvas;

/**
 * `Modifier::diff()` 分出合成维之后，`setMods()` 的**失效范围**必须跟着收窄。
 *
 * ## 判据是"本盒命令流被重录了几次"，不是"画面变了没有"
 *
 * 改透明度的两种实现画出来**逐像素相同**：一种只失效外层边界（`pushLayer(alpha)`
 * 在 `paintOrReplay()` **之外**现算，本盒缓存里没有它），另一种顺手把本盒也失效
 * （重录一遍一模一样的命令）。差别只有 `paintCalls` 能看见 —— 而它正是逐帧改
 * opacity 那条路上最贵的一笔。
 *
 * | 步骤 | `paintCalls` | 挡的退化 |
 * |---|---|---|
 * | 连画两次 | 1 → 1 | 量具自检：缓存真的命中了，否则后面全是假绿 |
 * | 只改 opacity | 仍 1 | 合成维被算成绘制维（每帧重录整棵子树） |
 * | 再改底色 | 2 | 对照：绘制维变化**必须**重录（证明量具不是恒真） |
 */
final class SetModsPaintScopeTest extends SmokeTestCase
{
    public function testComposeOnlyChangeKeepsOwnLayerCache(): void
    {
        $element = (new LayoutCountWidget(new Size(80.0, 40.0)))->createElement();
        $element->mount(null, smokeContext());
        $box = $element->effectiveBox();
        if (!$box instanceof LayoutCountBox) {
            self::fail('LayoutCountWidget 没造出 LayoutCountBox（夹具坏了）');
        }

        // ★ 边界声明必须**走修饰符**：`setMods()` 会无条件 `setRepaintBoundary(声明值)`，
        //   直接调 `setRepaintBoundary(true)` 会被下一次 `setMods()` 打回 false。
        $base = Modifier::empty()->withRepaintBoundary(true);
        $box->setMods($base);
        $box->layout(BoxConstraints::tight(new Size(80.0, 40.0)));

        $canvas = new RecordingCanvas(new DisplayList());

        $box->paintComposed($canvas);
        $box->paintComposed($canvas);
        check(
            '合成维 · 量具自检：同尺寸连画两次，第二次命中缓存',
            $box->paintCalls === 1,
            'paint=' . $box->paintCalls
        );

        $box->setMods($base->withOpacity(0.5));
        $box->paintComposed($canvas);
        check(
            '合成维 · 只改 opacity ⇒ 本盒命令流不重录（只失效外层）',
            $box->paintCalls === 1 && $box->composeOpacity() === 0.5,
            \sprintf('paint=%d opacity=%.2f', $box->paintCalls, $box->composeOpacity())
        );

        $box->setMods($base->withOpacity(0.5)->withFill(Color::fromRgb(1, 2, 3)));
        $box->paintComposed($canvas);
        check(
            '合成维 · 对照：改底色 ⇒ 绘制维必须重录',
            $box->paintCalls === 2,
            'paint=' . $box->paintCalls
        );
    }
}
