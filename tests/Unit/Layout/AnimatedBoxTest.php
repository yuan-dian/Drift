<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Layout;

use Drift\Dev\Smoke\Layout\LayoutCountBox;
use Drift\Dev\Smoke\Layout\LayoutCountWidget;
use Drift\Core\Pipeline;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Layout\RenderAnimatedProxy;
use Drift\Widget\Animation\AnimatedBox;
use Drift\Widget\Element;
use Drift\Widget\SizedBox;
use Drift\Widget\Widget;

/**
 * 隐式动画（`AnimatedBox`）：只写目标值，修饰变了它自己滑过去。
 *
 * ## 判据必须落在"省了什么 / 什么时候不动"上
 *
 * 画面在"每帧全量重建"的实现下**逐像素一样** ⇒ 只有计数器与"tick 返回什么"分得出来。
 *
 * | 判据 | 挡的退化 |
 * |---|---|
 * | 首次挂载 `tickAnimations()` 立刻 false | 初值起一条 0→目标的斜坡 ⇒ 每次进页面都"长出来" |
 * | 改目标后**首帧 tick 必须 true** | 用"值变了没有"当判据 ⇒ 首帧 false ⇒ 帧时钟落闸 ⇒ 停在起点（不报错） |
 * | 只改 `disabled` 一类意图字段 ⇒ 不起斜坡 | 每次切换白转一秒、帧时钟空转 |
 * | 透明度动画 `layoutCalls` 不涨（而改内距会涨） | 把合成当布局输入；同时证明计数器真的接上了 |
 * | 中途改目标从**当前值**起 | 从上一个目标起 ⇒ 画面先跳到旧目标再往回走 |
 *
 * ★ 时间由 `tickAnimations(ms)` 手动推进，不需要 `Application::frame()` ⇒ Unit 层。
 */
final class AnimatedBoxTest extends SmokeTestCase
{
    /** @return array{0: Element, 1: RenderAnimatedProxy} */
    private static function mount(Widget $widget): array
    {
        $element = $widget->createElement();
        $element->mount(null, smokeContext());
        $box = $element->findBoxOf(RenderAnimatedProxy::class);
        if ($box === null) {
            throw new \RuntimeException('AnimatedBox 没挂出 RenderAnimatedProxy');
        }
        $box->layout(BoxConstraints::loose(new Size(200.0, 200.0)));

        return [$element, $box];
    }

    private static function pad(RenderAnimatedProxy $box): float
    {
        $mods = $box->mods();

        return $mods === null ? -1.0 : $mods->padLeft();
    }

    /**
     * 首次挂载**不播**：初值就是目标值，也不留一条 0→目标的斜坡。
     *
     * ★ 反过来（挂载就播）的现象是"每次进页面控件都长出来一次"，不报错。
     */
    public function testFirstMountLandsWithoutARamp(): void
    {
        [, $box] = self::mount(
            AnimatedBox::make(SizedBox::make()->size(10.0, 10.0))->paddingAll(8.0),
        );

        check(
            'AnimatedBox · 首次挂载直接落在目标（内距 8，不是 0）',
            self::pad($box) === 8.0,
            \sprintf('实际 %.3f', self::pad($box)),
        );
        check(
            'AnimatedBox · 首次挂载没有斜坡 ⇒ tick 立刻 false（帧时钟能落闸）',
            $box->tickAnimations(1000.0) === false,
        );

        $this->flushChecks();
    }

    /**
     * 改目标 ⇒ 单调逼近、**收口帧精确落在目标**、收口后自己停下。
     *
     * ★ 三条缺一不可：只判"最后接近 24"会让"停在 23.99"过关；只判单调会让
     *   "永远到不了"过关；不判收口后 false 会让帧时钟永远转。
     */
    public function testTargetChangeRampsAndSettlesExactly(): void
    {
        [$element, $box] = self::mount(
            AnimatedBox::make(SizedBox::make()->size(10.0, 10.0))->paddingAll(8.0),
        );

        $requestsBefore = Pipeline::current()->frameRequestCount();
        $element->update(AnimatedBox::make(SizedBox::make()->size(10.0, 10.0))->paddingAll(24.0));

        check(
            'AnimatedBox · 改目标的那一帧当前值不动（t=0 就是原地，不跳）',
            self::pad($box) === 8.0,
            \sprintf('实际 %.3f', self::pad($box)),
        );
        check(
            'AnimatedBox · 改目标时**排了下一帧**（本方法在 settle 期间跑，`tickAnimations()` 已经过了）',
            Pipeline::current()->frameRequestCount() > $requestsBefore,
            \sprintf('排帧计数 %d → %d', $requestsBefore, Pipeline::current()->frameRequestCount()),
        );
        check(
            'AnimatedBox · 改目标后首帧 tick 必须自报在跑（报 false ⇒ 帧时钟停摆）',
            $box->tickAnimations(1000.0) === true,
        );
        $samples = [];
        for ($i = 1; $i <= 120; ++$i) {
            $box->tickAnimations(1000.0 + $i * 16.0);
            $samples[] = self::pad($box);
        }

        $monotonic = true;
        for ($i = 1; $i < \count($samples); ++$i) {
            if ($samples[$i] < $samples[$i - 1]) {
                $monotonic = false;
            }
        }

        check(
            'AnimatedBox · 内距单调逼近 24（指数逼近不回头）',
            $monotonic && self::pad($box) === 24.0,
            \sprintf('末值 %.3f monotonic=%s', self::pad($box), $monotonic ? 'yes' : 'no'),
        );
        check(
            'AnimatedBox · 收口后 tick 自己停（不留 23.99，也不空转）',
            $box->tickAnimations(1000.0 + 121 * 16.0) === false,
        );

        $this->flushChecks();
    }

    /**
     * 中途改目标：从**当前值**起新斜坡，不先跳到旧目标。
     *
     * ★ 从"上一个目标"起的实现，现象是画面先冲到 24 再往回滑到 4 —— 一次可见的过冲，
     *   而"最终值对不对"的判据抓不到它（末值一样）。
     */
    public function testRetargetMidFlightStartsFromTheCurrentValue(): void
    {
        [$element, $box] = self::mount(
            AnimatedBox::make(SizedBox::make()->size(10.0, 10.0))->paddingAll(8.0),
        );

        $element->update(AnimatedBox::make(SizedBox::make()->size(10.0, 10.0))->paddingAll(24.0));
        $box->tickAnimations(1000.0);
        for ($i = 1; $i <= 6; ++$i) {
            $box->tickAnimations(1000.0 + $i * 16.0);
        }
        $mid = self::pad($box);

        $element->update(AnimatedBox::make(SizedBox::make()->size(10.0, 10.0))->paddingAll(4.0));

        check(
            'AnimatedBox · 中途改目标的那一帧当前值不动',
            self::pad($box) === $mid,
            \sprintf('改目标前 %.3f，改完 %.3f', $mid, self::pad($box)),
        );

        $box->tickAnimations(1100.0);   // 新斜坡首帧只记起点
        $box->tickAnimations(1116.0);
        $after = self::pad($box);

        check(
            'AnimatedBox · 新斜坡从当前值往回走（不冲 24，也不回 8）',
            $after < $mid && $after > 4.0,
            \sprintf('mid=%.3f after=%.3f', $mid, $after),
        );

        $this->flushChecks();
    }

    /**
     * 斜坡跑到一半被**同值重建**（父控件改了别处的状态）⇒ 斜坡必须续上，不重起。
     *
     * ★ 失效形态不是"跳"，是"永远走不完"：悬停驱动的隐式动画本来就会在 `hover()` 里
     *   `markDirty()`，同值重建若把斜坡打回起点，每次重建都白跑 0..1 的前几帧。
     * ★ 判据取"重建后**紧接着**那一帧必须前进"：重起的斜坡首帧只记起点（`AnimatedValue`
     *   的时间基准要一帧才建立）⇒ 值停在中途不动，与"续上"分得开。
     */
    public function testRebuildMidRampKeepsTheRamp(): void
    {
        [$element, $box] = self::mount(
            AnimatedBox::make(SizedBox::make()->size(10.0, 10.0))->paddingAll(8.0),
        );

        $element->update(AnimatedBox::make(SizedBox::make()->size(10.0, 10.0))->paddingAll(24.0));
        for ($i = 0; $i <= 6; ++$i) {
            $box->tickAnimations(1000.0 + $i * 16.0);
        }
        $mid = self::pad($box);

        // 新控件、**同一个目标**（父控件因别的事重建）
        $element->update(AnimatedBox::make(SizedBox::make()->size(10.0, 10.0))->paddingAll(24.0));

        check(
            'AnimatedBox · 同值重建的那一帧当前值不动',
            self::pad($box) === $mid,
            \sprintf('重建前 %.3f，重建后 %.3f', $mid, self::pad($box)),
        );

        $box->tickAnimations(1112.0);

        check(
            'AnimatedBox · 同值重建后斜坡续上（重起则首帧停在中途）',
            self::pad($box) > $mid,
            \sprintf('mid=%.3f 重建后一帧=%.3f', $mid, self::pad($box)),
        );

        $this->flushChecks();
    }

    /**
     * 只改**意图**字段（`disabled`）⇒ 立刻生效、**不起斜坡**。
     *
     * ★ 起斜坡的后果不是"多一段动画"，是"每次切换白转一秒 + 帧时钟跟着空转"，
     *   而画面看起来完全正常。
     */
    public function testIntentOnlyChangeDoesNotStartARamp(): void
    {
        [$element, $box] = self::mount(
            AnimatedBox::make(SizedBox::make()->size(10.0, 10.0))->paddingAll(8.0),
        );

        $element->update(
            AnimatedBox::make(SizedBox::make()->size(10.0, 10.0))->paddingAll(8.0)->disabled(),
        );

        $mods = $box->mods();
        check(
            'AnimatedBox · 只改 disabled：立刻生效（不让禁用态慢慢生效）',
            $mods !== null && $mods->disabled() === true,
            'disabled=' . ($mods !== null && $mods->disabled() ? 'true' : 'false'),
        );
        check(
            'AnimatedBox · 只改 disabled：不起斜坡 ⇒ tick 立刻 false',
            $box->tickAnimations(1000.0) === false,
        );

        $this->flushChecks();
    }

    /**
     * 合成通道不重排，几何通道才重排 —— 两条一起判，同时证明计数器真的接上了。
     *
     * ★ 只判"透明度动画不重排"的话，计数器没接上（恒 0）也能过；补一条"改内距
     *   会让它涨"才是量具自证。
     */
    public function testComposeAnimatesWithoutRelayout(): void
    {
        $child = new LayoutCountWidget(new Size(20.0, 20.0));

        [$element, $box] = self::mount(AnimatedBox::make($child)->opacity(1.0));
        $counter = $element->findBoxOf(LayoutCountBox::class);
        if ($counter === null) {
            self::fail('没挂出 LayoutCountBox（夹具坏了）');
        }

        $base = $counter->layoutCalls;

        // —— ① 透明度 1 → 0.5：每帧只改合成槽，布局一次都不该重跑 ——
        $element->update(AnimatedBox::make($child)->opacity(0.5));
        for ($i = 0; $i <= 40; ++$i) {
            $box->tickAnimations(1000.0 + $i * 16.0);
            $box->layout(BoxConstraints::loose(new Size(200.0, 200.0)));
        }

        $mods = $box->mods();
        check(
            'AnimatedBox · 透明度真的在动（不是只改了声明）',
            $mods !== null && $mods->composeOpacity() < 1.0,
            'opacity=' . ($mods === null ? 'null' : (string) $mods->composeOpacity()),
        );
        check(
            'AnimatedBox · 透明度动画全程不重排',
            $counter->layoutCalls === $base,
            \sprintf('布局次数 %d → %d（应为不变）', $base, $counter->layoutCalls),
        );

        // —— ② 内距 0 → 12：几何维变了，必须重排（量具自证） ——
        $beforeGeometry = $counter->layoutCalls;
        $element->update(AnimatedBox::make($child)->paddingAll(12.0));
        for ($i = 0; $i <= 10; ++$i) {
            $box->tickAnimations(2000.0 + $i * 16.0);
            $box->layout(BoxConstraints::loose(new Size(200.0, 200.0)));
        }

        check(
            'AnimatedBox · 内距动画会重排（计数器接上了，上一条不是恒真）',
            $counter->layoutCalls > $beforeGeometry,
            \sprintf('布局次数 %d → %d（应增加）', $beforeGeometry, $counter->layoutCalls),
        );

        $this->flushChecks();
    }
}
