<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Rendering;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\Alignment;
use Drift\Rendering\BoxShadow;
use Drift\Rendering\BoxStyle;
use Drift\Rendering\Color;
use Drift\Rendering\Modifier;

/**
 * `Modifier::lerp()` —— 隐式动画的唯一算式（`RenderAnimatedProxy` 每帧调）。
 *
 * ## 判据只钉三件，不逐字段抄一遍
 *
 * | 判据 | 挡的退化 |
 * |---|---|
 * | 数值通道在 t=0.5 取中点，且整份结果 `equals()` 期望值 | 漏插某一维（漏了不报错，只是那个字段"不跟着动"） |
 * | 不可插值的字段**取目标**，不是取起点 | 让 `disabled` / `inset` 慢慢生效 —— 那是错的行为 |
 * | `NAN` 与 `null` 的边界 | `NAN` 当 0 插 ⇒ 尺寸从 0 长出来；`null` 底不透明 ⇒ 底色"跳"出来 |
 *
 * ★ 第二条用"t=0 就该是目标"来判，比 t=0.5 更好：t=0.5 时"取目标"与"取中点"
 *   在某些值上会巧合相等，而 t=0 是分水岭。
 * ★ 第三条必须两端都试：`null → 色` 要淡入，`色 → null` 要淡出。
 */
final class ModifierLerpTest extends SmokeTestCase
{
    private static function from(): Modifier
    {
        return Modifier::empty()
            ->withPadding(0.0, 0.0, 0.0, 0.0)
            ->withSize(100.0, 50.0)
            ->withRadius(0.0)
            ->withCompose(1.0, 0.0, 0.0);
    }

    private static function to(): Modifier
    {
        return Modifier::empty()
            ->withPadding(16.0, 16.0, 16.0, 16.0)
            ->withSize(200.0, 100.0)
            ->withRadius(8.0)
            ->withCompose(0.0, 10.0, 20.0);
    }

    /**
     * 数值通道取中点，且**整份**结果与手搭的期望值相等（漏一维就红）。
     *
     * 取 8 / 150 / 4 / 0.5 / 5 / 10 这些在二进制里精确的值：`===` 比得住，
     * 不必上容差（容差会把"少插了一维"也放过去）。
     */
    public function testNumericChannelsTakeTheMidpoint(): void
    {
        $mid = Modifier::lerp(self::from(), self::to(), 0.5);

        check(
            'lerp · t=0.5 四边内距 0→16 取 8',
            $mid->padLeft() === 8.0 && $mid->padTop() === 8.0
                && $mid->padRight() === 8.0 && $mid->padBottom() === 8.0,
            \sprintf('实际 %.3f / %.3f', $mid->padLeft(), $mid->padTop()),
        );
        check(
            'lerp · t=0.5 尺寸 100×50 → 200×100 取 150×75',
            $mid->boxWidth() === 150.0 && $mid->boxHeight() === 75.0,
            \sprintf('实际 %.3f × %.3f', $mid->boxWidth(), $mid->boxHeight()),
        );
        check(
            'lerp · t=0.5 圆角 0→8 取 4、不透明度 1→0 取 0.5、位移 0→(10,20) 取 (5,10)',
            $mid->boxStyle()->radius === 4.0
                && $mid->composeOpacity() === 0.5
                && $mid->composeDx() === 5.0
                && $mid->composeDy() === 10.0,
            \sprintf(
                'radius=%.3f opacity=%.3f dx=%.3f dy=%.3f',
                $mid->boxStyle()->radius,
                $mid->composeOpacity(),
                $mid->composeDx(),
                $mid->composeDy(),
            ),
        );

        $expected = Modifier::empty()
            ->withPadding(8.0, 8.0, 8.0, 8.0)
            ->withSize(150.0, 75.0)
            ->withRadius(4.0)
            ->withCompose(0.5, 5.0, 10.0);
        check(
            'lerp · 整份结果等于期望值（漏插某一维在这里红，不必逐字段列举）',
            $mid->equals($expected),
            'diff=' . $mid->diff($expected),
        );

        $this->flushChecks();
    }

    /**
     * 不可插值的字段在 **t=0** 就取目标 —— 意图不该"慢慢生效"。
     *
     * `disabled` / `clip` / 弹性份额 / `inset` / `transform` 都属于这类：
     * 让禁用态在 400ms 后才真正禁用是错的行为，不是"少的动画"。
     */
    public function testIntentFieldsSnapAtTimeZero(): void
    {
        $from = Modifier::empty()->withSize(100.0, 50.0);
        $to = Modifier::empty()->withSize(100.0, 50.0)->withDisabled(true);

        $start = Modifier::lerp($from, $to, 0.0);

        check(
            'lerp · t=0 时 disabled 已经是 true（意图字段不插值）',
            $start->disabled() === true,
            'disabled=' . ($start->disabled() ? 'true' : 'false'),
        );
        check(
            'lerp · 但尺寸仍在起点（可插值字段 t=0 留在原地）',
            $start->boxWidth() === 100.0,
            'w=' . $start->boxWidth(),
        );

        $this->flushChecks();
    }

    /**
     * `NAN`（未设尺寸）没有数值可插 ⇒ 取目标：从"自然尺寸"到"定值"是**跳**不是长。
     *
     * ★ 这条要钉死是因为反过来做（把 `NAN` 当 0）**看起来也能跑**：宽度从 0 长到
     *   200，画面只是"从左边冒出来"，不报错、也没人会去查为什么。
     */
    public function testUnsetSizeSnapsInsteadOfGrowingFromZero(): void
    {
        $from = Modifier::empty();
        $to = Modifier::empty()->withSize(200.0, 100.0);

        $mid = Modifier::lerp($from, $to, 0.5);

        check(
            'lerp · NAN → 定值：直接取目标（不是从 0 长到 100）',
            $mid->hasBoxWidth() && $mid->boxWidth() === 200.0
                && $mid->hasBoxHeight() && $mid->boxHeight() === 100.0,
            \sprintf('w=%.3f h=%.3f', $mid->boxWidth(), $mid->boxHeight()),
        );

        $this->flushChecks();
    }

    /**
     * `null` 底色按**全透明**插值 ⇒ 能淡入淡出；两端都空仍是空（不白造透明色）。
     *
     * ★ 两个方向都要试：只试"淡入"的话，"淡出时 alpha 直接归 0"的实现也能过。
     */
    public function testNullBackgroundFadesThroughTransparent(): void
    {
        $red = Color::fromRgb(255, 0, 0);

        $fadeIn = BoxStyle::lerp(BoxStyle::none(), BoxStyle::none()->withBackground($red), 0.5);
        $fadeOut = BoxStyle::lerp(BoxStyle::none()->withBackground($red), BoxStyle::none(), 0.5);

        $in = $fadeIn->background;
        $out = $fadeOut->background;

        check(
            'lerp · null → 红：t=0.5 是半透明红（淡入，不是跳出来）',
            $in !== null && $in->a === 128 && $in->r === 128 && $in->g === 0,
            $in === null ? '底色为 null（没插值）' : \sprintf('rgba(%d,%d,%d,%d)', $in->r, $in->g, $in->b, $in->a),
        );
        check(
            'lerp · 红 → null：t=0.5 也是半透明红（淡出，不是一帧消失）',
            $out !== null && $out->a === 128,
            $out === null ? '底色为 null（没插值）' : \sprintf('a=%d', $out->a),
        );
        check(
            'lerp · 两端都没有底 ⇒ 仍是 null（不白造一个透明色对象）',
            BoxStyle::lerp(BoxStyle::none(), BoxStyle::none(), 0.5)->background === null,
        );

        $this->flushChecks();
    }

    /**
     * 多层阴影逐层插值 —— 不是"整组取一端"。
     *
     * ★ 整组取一端（`$m->shadows = $to->shadows`）在单层时**完全正确**，
     *   所以这条必须用两层且两层参数不同，否则判据与实现同源、测不出东西。
     */
    public function testShadowLayersInterpolateOneByOne(): void
    {
        $from = Modifier::empty()->withShadows([
            new BoxShadow(Color::fromRgba(0, 0, 0, 100), 0.0, 2.0, 4.0),
            new BoxShadow(Color::fromRgba(0, 0, 0, 40), 0.0, 8.0, 16.0),
        ]);
        $to = Modifier::empty()->withShadows([
            new BoxShadow(Color::fromRgba(0, 0, 0, 200), 0.0, 6.0, 12.0),
            new BoxShadow(Color::fromRgba(0, 0, 0, 80), 0.0, 16.0, 32.0),
        ]);

        $mid = Modifier::lerp($from, $to, 0.5)->shadows();

        check(
            'lerp · 两层阴影各自插值（浓度 100→200 取 150、40→80 取 60；blur 4→12 取 8）',
            \count($mid) === 2
                && $mid[0]->color->a === 150
                && $mid[1]->color->a === 60
                && $mid[0]->blur === 8.0
                && $mid[1]->blur === 24.0,
            \count($mid) !== 2
                ? '层数=' . \count($mid)
                : \sprintf('a=%.0f/%.0f blur=%.1f/%.1f',
                    $mid[0]->color->a, $mid[1]->color->a, $mid[0]->blur, $mid[1]->blur),
        );

        $this->flushChecks();
    }

    /**
     * 层数不同时取 `max`，缺的一侧用**最淡**补齐（淡入而不是"整层凭空出现"）。
     *
     * ★ 取 `min` 的实现在这里红在 `count === 2` 上；取"缺层直接用目标值"的实现
     *   红在 `t=0 时第二层 a=1` 上（那会让影子在动画一开始就完整出现）。
     */
    public function testShadowLayerCountTakesTheLongerSide(): void
    {
        $one = Modifier::empty()->withShadows([
            new BoxShadow(Color::fromRgba(0, 0, 0, 120), 0.0, 4.0, 8.0),
        ]);
        $two = Modifier::empty()->withShadows([
            new BoxShadow(Color::fromRgba(0, 0, 0, 120), 0.0, 4.0, 8.0),
            new BoxShadow(Color::fromRgba(0, 0, 0, 200), 0.0, 12.0, 24.0),
        ]);

        $start = Modifier::lerp($one, $two, 0.0)->shadows();
        $mid = Modifier::lerp($one, $two, 0.5)->shadows();

        check(
            'lerp · 1 层 → 2 层：t=0 第二层已存在但最淡（a=1，不整层跳出来）',
            \count($start) === 2 && $start[0]->color->a === 120 && $start[1]->color->a === 1,
            \count($start) !== 2 ? '层数=' . \count($start) : \sprintf('a=%.0f/%.0f', $start[0]->color->a, $start[1]->color->a),
        );
        check(
            'lerp · 1 层 → 2 层：t=0.5 第二层走到半程（a=101），几何用目标值',
            \count($mid) === 2 && $mid[1]->color->a === 101 && $mid[1]->blur === 24.0,
            \count($mid) !== 2 ? '层数=' . \count($mid) : \sprintf('a=%.0f blur=%.1f', $mid[1]->color->a, $mid[1]->blur),
        );

        $this->flushChecks();
    }

    /** 收口帧必须**精确**落在目标：`t=1` 返回目标实例，不留浮点尾巴 */
    public function testSettledFrameLandsExactlyOnTheTarget(): void
    {
        $to = self::to();
        $done = Modifier::lerp(self::from(), $to, 1.0);

        check(
            'lerp · t=1 直接返回目标（同一个实例，值不可能差一点）',
            $done === $to,
            'identical=' . ($done === $to ? 'yes' : 'no'),
        );

        $this->flushChecks();
    }

    /**
     * 对齐锚点也插值（两个角之间的滑动是合法状态，不是"换锚点"）。
     *
     * ★ 锚点归一化到 `-1..1`（`topLeft` 是 `(-1,-1)`），所以这里取一对**不对称**的：
     *   `(-1, 0)` → `(1, 1)` 的中点 `(0, 0.5)`。用 `topLeft → bottomRight` 的话中点
     *   恰好是 `(0, 0)`，与"压根没插值、取默认锚点"撞值 ⇒ 判据会假绿。
     */
    public function testAlignmentInterpolatesBetweenAnchors(): void
    {
        $from = Modifier::empty()->withContentAlign(Alignment::centerLeft());
        $to = Modifier::empty()->withContentAlign(Alignment::bottomRight());

        $mid = Modifier::lerp($from, $to, 0.5)->alignment();

        check(
            'lerp · 对齐锚点 (-1,0) → (1,1) 取 (0, 0.5)',
            $mid !== null && $mid->x === 0.0 && $mid->y === 0.5,
            $mid === null ? '锚点为 null（没插值）' : \sprintf('(%.3f, %.3f)', $mid->x, $mid->y),
        );

        $this->flushChecks();
    }
}
