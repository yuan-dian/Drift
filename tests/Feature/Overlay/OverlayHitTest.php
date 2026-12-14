<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Overlay;

use Drift\App\Application;
use Drift\App\OverlayEntry;
use Drift\App\OverlayPolicy;
use Drift\Dev\Smoke\App\FilesDropRoutingApplication;
use Drift\Dev\Smoke\App\OverlayLabApplication;
use Drift\Dev\Smoke\App\ScrollApplication;
use Drift\Dev\Smoke\Frame\SurfaceProbe;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Input\FilesDroppedEvent;
use Drift\Input\PointerEvent;
use Drift\Input\ScrollEvent;
use Drift\Layout\RenderBox;
use Drift\Layout\RenderObject;
use Drift\Widget\Text;
use Drift\Widget\TooltipPanel;

/**
 * 浮层栈的**命中规则**：哪一层能被点到、哪一层挡住外面。
 *
 * 三条输入路（指针 / 滚轮 / 文件）都从同一处问"这一点属于谁"。此前各抄一份循环，
 * 而只有指针那份判了 `participatesInHitTest()` —— 于是提示层一出现就吞掉滚轮与拖放：
 * 事件落到提示面板上，那里既没有 `Scrollable` 也没有拖放声明，于是**什么都不发生**。
 *
 * ★ 判据必须落在"底下那层动没动"，不能落在"浮层收到没收到"：吞掉的形态就是
 *   谁都没收到，两边都读不出差异。
 * ★ 拦截区那一条是反向判据 —— 少了它，把规则简化成"永远穿透"也能让前两条绿。
 */
final class OverlayHitTest extends SmokeTestCase
{
    private const TIGHT = [320.0, 240.0];

    private static function constraints(): BoxConstraints
    {
        return BoxConstraints::tight(new Size(self::TIGHT[0], self::TIGHT[1]));
    }

    /**
     * 铺一层提示形态的浮层盖满客户区。
     *
     * 走 `showMenu()` 再换策略与方向，不新增 push API：落位与策略字段本来就公开可配，
     * 而"给夹具开一个 push 口子"等于给未来的控件猜形状。
     */
    private static function coverWithTooltip(Application $app): void
    {
        $app->showMenu(TooltipPanel::make('提示'));
        $e = $app->overlays()->top();
        if ($e === null) {
            return;
        }

        $e->policy = OverlayPolicy::tooltip();
        $e->prefer = OverlayEntry::CENTER;   // 紧约束盖满 + 原点归零
    }

    private static function childOffset(?RenderBox $box): ?float
    {
        if ($box === null) {
            return null;
        }

        $found = null;
        $box->visitChildren(function (RenderObject $child) use (&$found): void {
            $found = $child;
        });

        return $found instanceof RenderBox ? $found->offsetY() : null;
    }

    /**
     * 提示层不参与命中 ⇒ 滚轮穿到主树的视口。
     *
     * ★ 提示面板盖满客户区、滚点落在**面板正中**：只要这一层被算作命中，
     *   事件就一定落到它身上（面板里没有 `ScrollView`）⇒ 偏移纹丝不动。
     */
    public function testWheelPassesThroughTooltipLayer(): void
    {
        $c = self::constraints();
        $app = new ScrollApplication();
        $app->attach(new SurfaceProbe(), $c);
        $app->frame(16.0, $c);

        self::coverWithTooltip($app);
        $app->frame(17.0, $c);
        check(
            '浮层命中 · 提示层已铺开且盖满客户区（前置）',
            $app->overlays()->count() === 1,
            'count=' . $app->overlays()->count(),
        );

        $ts = 17.0;
        $app->dispatchInput(ScrollEvent::make(self::TIGHT[0] / 2.0, self::TIGHT[1] / 2.0, 1.0));
        pumpScroll($app, $c, $ts);

        $offset = self::childOffset($app->scrollBox());
        check(
            '浮层命中 · 提示层盖住视口时滚轮仍滚主树（`participatesInHitTest()` 不参与命中）',
            $offset === -48.0,
            'offsetY=' . \sprintf('%.6g', $offset ?? 0.0),
        );
    }

    /** 提示层不参与命中 ⇒ 文件落到主树最近的声明者 */
    public function testFileDropPassesThroughTooltipLayer(): void
    {
        $c = self::constraints();
        $app = new FilesDropRoutingApplication();
        $app->attach(new SurfaceProbe(), $c);
        $app->frame(16.0, $c);

        self::coverWithTooltip($app);
        $app->frame(17.0, $c);

        $app->dispatchInput(new FilesDroppedEvent('C:\\a.txt', self::TIGHT[0] - 40.0, self::TIGHT[1] - 40.0));
        check(
            '浮层命中 · 文件落在提示面板上 ⇒ 仍投给主树的声明者（不吞拖放）',
            $app->calls === ['root'],
            'calls=[' . \implode(',', $app->calls) . ']',
        );
    }

    /**
     * 反向判据：拦层外的层仍然拦得住。
     *
     * ★ 少了这条，"把规则简化成永远穿透"也能让上面两条绿 —— 而那会让菜单开着时
     *   滚轮/拖放打到下面的内容，比吞掉更糟。
     */
    public function testPopupBarrierStillBlocksOutside(): void
    {
        $c = self::constraints();
        $app = new FilesDropRoutingApplication();
        $app->attach(new SurfaceProbe(), $c);
        $app->frame(16.0, $c);

        // 小面板钉在左上角（点锚落位）⇒ 右下角那一点在面板外
        $app->showMenu(Text::make('面板'), null, 8.0, 8.0);
        $app->frame(17.0, $c);
        check(
            '浮层命中 · 弹层已铺开（前置）',
            $app->overlays()->count() === 1,
            'count=' . $app->overlays()->count(),
        );

        $app->dispatchInput(new FilesDroppedEvent('C:\\a.txt', self::TIGHT[0] - 40.0, self::TIGHT[1] - 40.0));
        check(
            '浮层命中 · 文件落在**拦层外**的弹层外面 ⇒ 不穿透（主树收不到）',
            $app->calls === [],
            'calls=[' . \implode(',', $app->calls) . ']',
        );
    }

    /** 指针点弹层外面：关层 + 吞掉这次按下（不顺手激活下面的控件） */
    public function testPrimaryPressOutsidePopupClosesAndSwallows(): void
    {
        $c = self::constraints();
        $app = new OverlayLabApplication();
        $app->attach(new SurfaceProbe(), $c);
        $app->frame(16.0, $c);

        $app->showMenu(Text::make('面板'), null, 8.0, 8.0);
        $app->frame(17.0, $c);

        $app->dispatchInput(PointerEvent::down(self::TIGHT[0] - 40.0, self::TIGHT[1] - 40.0));
        check(
            '浮层命中 · 左键点弹层外 ⇒ 关层且**吞掉**按下（不穿透到下面的控件）',
            $app->overlays()->count() === 0 && $app->seen === [],
            'count=' . $app->overlays()->count() . ' seen=[' . \implode(',', $app->seen) . ']',
        );
    }
}
