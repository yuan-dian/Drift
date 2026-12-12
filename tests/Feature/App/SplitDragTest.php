<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\App;

use Drift\Dev\Smoke\App\SplitDragApplication;
use Drift\Dev\Smoke\Frame\SurfaceProbe;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Input\PointerEvent;
use Drift\Layout\RenderSplitView;
use Drift\Widget\Element;
use Drift\Widget\SplitHandle;

/**
 * 拖分隔条：**受控写回链路在真帧上闭环**。
 *
 * unit 的 `SplitViewTest` 已钉住盒层（比例→像素、下限、`setFraction` 复用盒）；
 * 这里只守 unit 到不了的一段：`onChanged → Cell → Bind 重建 → setFraction →
 * 松手交回受控值`。直接在盒上调 `nudge()` 是测不到这条链的。
 *
 * ★ 为什么没有"跨帧捕获"判据：捕获钉在 **Element**（`InputRouter::$captureNode`），
 *   `StatefulElement` 更新时只 `adoptWidget()`、不重建 State —— 造新盒不会断捕获。
 *   曾按"fraction 进 matchesConfiguration ⇒ 捕获断"写了一条，变异（配置恒不等）
 *   全绿，证明那条失效路径在本框架不存在；连判据带理由一起删，不留装饰。
 *
 * ★ 期望值按 `splitMain()` 口径算，不写死像素数（换窗口宽度仍成立）。
 */
final class SplitDragTest extends SmokeTestCase
{
    private const W = 1000.0;

    private const H = 400.0;

    private const DIVIDER = 6.0;

    private const DELTA = 100.0;

    private static function constraints(): BoxConstraints
    {
        return BoxConstraints::tight(new Size(self::W, self::H));
    }

    private static function open(): SplitDragApplication
    {
        $app = new SplitDragApplication();
        $app->attach(new SurfaceProbe(), self::constraints());
        $app->frame(16.0, self::constraints());

        return $app;
    }

    /** 分隔条中心的绝对坐标（从真实挂上的盒读，不算"预期位置"） */
    private static function handleCenter(SplitDragApplication $app): array
    {
        $el = findElement(
            $app->root(),
            static fn(Element $e): bool => $e->widget() instanceof SplitHandle,
        );
        $box = $el?->effectiveBox();
        if ($box === null || $box->size() === null) {
            return [0.0, 0.0];
        }
        [$x, $y] = boxOrigin($box);

        return [$x + $box->size()->width / 2.0, $y + $box->size()->height / 2.0];
    }

    private static function splitBox(SplitDragApplication $app): ?RenderSplitView
    {
        $el = findElement(
            $app->root(),
            static fn(Element $e): bool => $e->effectiveBox() instanceof RenderSplitView,
        );
        $box = $el?->effectiveBox();

        return $box instanceof RenderSplitView ? $box : null;
    }

    public function testDragWritesBackAndHoldsAfterRelease(): void
    {
        $app = self::open();
        [$cx, $cy] = self::handleCenter($app);
        $before = (float) $app->fraction->get();
        $available = self::W - self::DIVIDER;

        check('SplitDrag · 初始比例 = 夹具声明', \abs($before - 0.3) < 1e-9, 'f=' . $before);
        check('SplitDrag · 分隔条被真实挂进树', $cx > 0.0 && $cy > 0.0, "center=($cx,$cy)");

        // down + move ⇒ 盒改比例、回调写 Cell；推一帧让 Bind 重建落进盒
        $app->dispatchInput(PointerEvent::down($cx, $cy));
        $app->dispatchInput(PointerEvent::move($cx + self::DELTA, $cy));
        $app->frame(17.0, self::constraints());

        $written = (float) $app->fraction->get();
        $expect = $before + self::DELTA / $available;
        check(
            'SplitDrag · 写回链路通：onChanged ⇒ Cell 拿到新比例',
            \abs($written - $expect) < 1e-6,
            \sprintf('written=%.6f expect=%.6f', $written, $expect),
        );

        $held = self::splitBox($app)?->effectiveFraction() ?? -1.0;
        check(
            'SplitDrag · 帧落定后渲染盒跟到写回值（不是只改了 Cell）',
            \abs($held - $written) < 1e-6,
            \sprintf('held=%.6f written=%.6f', $held, $written),
        );

        // 松手：清临时值，有效比例应停在写回值，不弹回 0.3
        $app->dispatchInput(PointerEvent::up($cx + self::DELTA, $cy));
        $app->frame(18.0, self::constraints());

        $effective = self::splitBox($app)?->effectiveFraction() ?? -1.0;
        check(
            'SplitDrag · 松手后停在写回值（不回弹）',
            \abs($effective - $written) < 1e-6 && \abs($effective - 0.3) > 1e-3,
            \sprintf('effective=%.6f written=%.6f', $effective, $written),
        );

        $this->flushChecks();
    }
}
