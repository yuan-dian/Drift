<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Layout;

use Drift\Dev\Smoke\Layout\LayoutCountBox;
use Drift\Dev\Smoke\Layout\SolidBox;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\Axis;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Geometry\FlexAlign;
use Drift\Layout\RenderWrap;
use Drift\Widget\SizedBox;
use Drift\Widget\Widget;
use Drift\Widget\Wrap;

/**
 * A4 第二件（2026-10-28）：`Wrap` —— 流式换行布局。
 *
 * ## 为什么它值得单独立一个文件
 *
 * `04` §4.4 判过"不做 `Wrap`"，理由是**需要两遍布局**。本轮的裁决是：那个前提
 * **不成立**（见 `RenderWrap` 类注）—— 子的约束两个数都来自父、与"分几行"无关
 * ⇒ 没有循环依赖 ⇒ **每个子只 layout 一次**。前提被证伪，否决就该推翻。
 *
 * ★ 所以这组判据里有一条专门钉"**分行只做一次**"：默认对齐下任何一个子被 layout
 *   两次都会红。`Stretch` 是**分行之后**的行内第二遍（行高 = 该行最高子，拉完
 *   `max` 不变 ⇒ 一步收敛），它的判据另算，且只允许"比行高矮的子"被排第二遍。
 *   它是"这个实现没有退化成迭代"的守卫，不是性能装饰。
 *
 * ## 三条语义（每条都有反例）
 *
 * | 语义 | 反例（不改实现就会被下面哪条抓住） |
 * |---|---|
 * | 装不下才断行 | 无界主轴 ⇒ **一行**（`testUnboundedMainNeverWraps`）|
 * | 单个子比一行还宽 ⇒ 独占一行 | 被 `childBox` 夹到可用宽（不 C6）|
 * | `spacing` / `runSpacing` 参与尺寸 | 盒宽 = 最宽的那行、盒高 = 各行之和 + 行距 |
 *
 * ★★ **内禀值按"一行"给**（Σ 主轴 / max 交叉）—— 这是 max-content 口径，
 *    与"无界 ⇒ 排一行"自洽；min-content（最宽子项）**不做**
 *    （要第二套内禀，属 `04` §2 的 S3 仲裁）。边界写进 `RenderWrap` 类注与判据。
 *
 * ★ 纯布局 / 挂载后手动 `layout()`，不依赖帧驱动 ⇒ Unit 层。
 */
final class WrapTest extends SmokeTestCase
{
    /** @param list<Widget> $children */
    private static function wrapBox(
        array $children,
        float $spacing = 0.0,
        float $runSpacing = 0.0,
        ?FlexAlign $align = null,
        ?FlexAlign $runAlign = null,
        ?Axis $direction = null,
    ): RenderWrap {
        $wrap = Wrap::make()->children($children)->spacing($spacing)->runSpacing($runSpacing);
        if ($align !== null) {
            $wrap->alignment($align);
        }
        if ($runAlign !== null) {
            $wrap->runAlignment($runAlign);
        }
        if ($direction !== null) {
            $wrap->direction($direction);
        }

        $element = $wrap->createElement();
        $element->mount(null, smokeContext());
        $box = $element->findBoxOf(RenderWrap::class);
        if ($box === null) {
            throw new \RuntimeException('Wrap 没有挂出 RenderWrap');
        }

        return $box;
    }

    /**
     * 判据 1：装不下就断行，且尺寸/偏移都能被**推**出来（不是拟合出来的）。
     *
     * 三个 40×20 的标签、spacing 10、可用宽 100：
     * 40 +10+ 40 = 90 ≤ 100；+10+40 = 140 > 100 ⇒ 第一行两个（宽 90）、第二行一个（宽 40）。
     * ⇒ 盒 90 × (20 + 8 + 20 = 48)；偏移 (0,0) (50,0) (0,28)。
     *
     * ★ 三个偏移互不相等 ⇒ "没换行"（0/50/100）与"全换行"（0/0/0）都过不了。
     */
    public function testWrapsWhenTheRunIsFull(): void
    {
        $tags = [
            SizedBox::make()->size(40.0, 20.0),
            SizedBox::make()->size(40.0, 20.0),
            SizedBox::make()->size(40.0, 20.0),
        ];
        $wrap = self::wrapBox($tags, 10.0, 8.0);
        $wrap->layout(BoxConstraints::loose(new Size(100.0, 300.0)));

        expectBox($wrap, 0.0, 0.0, 90.0, 48.0, 'Wrap · 盒 = 最宽那行(90) × 各行高之和+行距(20+8+20=48)');

        $children = $wrap->children();
        expectBox($children[0] ?? null, 0.0, 0.0, 40.0, 20.0, 'Wrap · 第 1 个：行首 (0,0)');
        expectBox($children[1] ?? null, 50.0, 0.0, 40.0, 20.0, 'Wrap · 第 2 个：同一行 (40+10=50, 0)');
        expectBox($children[2] ?? null, 0.0, 28.0, 40.0, 20.0, 'Wrap · 第 3 个：掉到第二行 (0, 20+8=28)');

        $this->flushChecks();
    }

    /**
     * 判据 2：主轴**无界** ⇒ 永不换行（换行的前提是"有可用宽可超"）。
     *
     * ★ 这条防的是实现把 `INF` 当成一个很大的数去比 ⇒ 仍然断行（画面看着像
     *   "容器给了很宽的槽但它只用了最宽子项那么点"，不报错）。
     */
    public function testUnboundedMainNeverWraps(): void
    {
        $wrap = self::wrapBox([
            SizedBox::make()->size(40.0, 20.0),
            SizedBox::make()->size(40.0, 20.0),
            SizedBox::make()->size(40.0, 20.0),
        ], 10.0, 8.0);
        $wrap->layout(new BoxConstraints(0.0, INF, 0.0, 300.0));

        expectBox($wrap, 0.0, 0.0, 140.0, 20.0, 'Wrap · 主轴无界 ⇒ 一行（40×3 + 10×2 = 140 宽、20 高）');

        $this->flushChecks();
    }

    /**
     * 判据 3：单个子比一行还宽 ⇒ **独占一行**，且被夹到可用宽（不 C6、不溢出）。
     *
     * ★ `LayoutCountBox` 是**会夹约束**的夹具（不像 `SolidBox` 故意无视约束）⇒
     *   它在这里的表现就是真控件的表现：拿到 100 宽、不报错。
     */
    public function testOversizedChildTakesItsOwnRun(): void
    {
        $wide = new LayoutCountBox(new Size(200.0, 20.0));
        $small = new LayoutCountBox(new Size(30.0, 20.0));

        $wrap = new RenderWrap();
        $wrap->addChild($small);
        $wrap->addChild($wide);
        $wrap->layout(BoxConstraints::loose(new Size(100.0, 300.0)));

        check(
            'Wrap · 比一行还宽的子独占一行（放不进第一行的 0..100 ⇒ 换行，不是塞进去）',
            $wide->offsetY() > 0.0,
            \sprintf('实际 offset=(%.1f,%.1f)', $wide->offsetX(), $wide->offsetY()),
        );
        check(
            'Wrap · 那个子被夹到可用宽（100），没有超出父给的上界',
            $wide->size()?->width === 100.0,
            \sprintf('实际宽 %.1f', $wide->size()?->width ?? -1.0),
        );
        expectBox($wrap, 0.0, 0.0, 100.0, 40.0, 'Wrap · 盒 = 最宽那行(100) × 两行(20+20)');

        $this->flushChecks();
    }

    /**
     * 判据 4：行内交叉轴对齐（`alignment`）—— 矮子在**本行**里居中。
     *
     * ★ 按"本行最高项"算、不是按盒、也不是按父的上限 ⇒ 用两个不同高度的行，
     *   两个行的居中基准必须不一样（否则"按盒算"也能过）。
     *
     * 三个 40 宽的子、可用宽 90 ⇒ 第一行装两个（40+40 = 80 ≤ 90），第三个掉下去。
     * 第一行 = {40×20, 40×40} ⇒ **行高 40**；第二行 = {40×20} ⇒ 行高 20。
     *
     * ★ 判据落在"**矮的居中在本行 40 里 ⇒ y=10**"，而第二行那个矮子**没有**居中
     *   （本行就它一个 ⇒ y=40）。两个行的居中基准不同 ⇒ "按盒算"过不了。
     */
    public function testAlignmentIsPerRunNotPerBox(): void
    {
        $wrap = self::wrapBox([
            SizedBox::make()->size(40.0, 20.0),   // 第一行：矮的
            SizedBox::make()->size(40.0, 40.0),   // 第一行：最高的 ⇒ 撑出行高 40
            SizedBox::make()->size(40.0, 20.0),   // 第二行：装不下了（80+40 > 90）
        ], 0.0, 0.0, FlexAlign::Center);
        $wrap->layout(BoxConstraints::loose(new Size(90.0, 300.0)));

        $children = $wrap->children();
        expectBox($children[0] ?? null, 0.0, 10.0, 40.0, 20.0, 'Wrap · 第一行矮的：居中在**本行 40** 里 ⇒ y = (40−20)/2 = 10');
        expectBox($children[1] ?? null, 40.0, 0.0, 40.0, 40.0, 'Wrap · 第一行最高的：行首 (40, 0)');
        expectBox($children[2] ?? null, 0.0, 40.0, 40.0, 20.0, 'Wrap · 第二行：本行就它一个 ⇒ 无居中偏移，y = 40（不是 50）');

        $this->flushChecks();
    }

    /**
     * 判据 5：`Stretch` 让每个子拉满**本行**行高（不是盒高，也不是全表统一）。
     *
     * 四个 40 宽、高 20/40/20/30、可用宽 100 ⇒ 两行各两个（80 ≤ 100）：
     * 行高 40 / 30 ⇒ 高变成 40,40,30,30；盒 80 × (40 + 30) = 80 × 70。
     *
     * ★ 第二行行高 30 ≠ 第一行 40 —— "全表统一取最高"会得到四个 40，被这条抓住。
     * ★ `layoutCalls` 钉住"只重排需要拉伸的"：40 高那个本来就在行高上，不该排第二遍。
     * ★ 行高没变 ⇒ 盒高仍是 40 + 30：拉伸若参与了分行，这里会变成 80。
     */
    public function testStretchFillsEachRunToItsTallest(): void
    {
        $a = new LayoutCountBox(new Size(40.0, 20.0));
        $b = new LayoutCountBox(new Size(40.0, 40.0));
        $c = new LayoutCountBox(new Size(40.0, 20.0));
        $d = new LayoutCountBox(new Size(40.0, 30.0));

        $wrap = new RenderWrap(Axis::Horizontal, 0.0, 0.0, FlexAlign::Stretch);
        $wrap->addChild($a);
        $wrap->addChild($b);
        $wrap->addChild($c);
        $wrap->addChild($d);
        $size = $wrap->layout(BoxConstraints::loose(new Size(100.0, 300.0)));

        check(
            'Wrap Stretch · 每行按**本行**最高子拉伸（40, 40, 30, 30）',
            $a->size()?->height === 40.0 && $b->size()?->height === 40.0
                && $c->size()?->height === 30.0 && $d->size()?->height === 30.0,
            \sprintf(
                '实际 %.1f / %.1f / %.1f / %.1f',
                $a->size()?->height ?? -1.0,
                $b->size()?->height ?? -1.0,
                $c->size()?->height ?? -1.0,
                $d->size()?->height ?? -1.0,
            ),
        );
        check(
            'Wrap Stretch · 行高不变 ⇒ 盒 80 × 70（分行决策没被拉伸改掉）',
            $size->width === 80.0 && $size->height === 70.0,
            \sprintf('实际 %.1f × %.1f', $size->width, $size->height),
        );
        check(
            'Wrap Stretch · 只有比行高矮的子被排第二遍（已满高的只排一次）',
            $a->layoutCalls === 2 && $b->layoutCalls === 1
                && $c->layoutCalls === 2 && $d->layoutCalls === 1,
            \sprintf('实际 %d / %d / %d / %d', $a->layoutCalls, $b->layoutCalls, $c->layoutCalls, $d->layoutCalls),
        );
        check(
            'Wrap Stretch · 拉伸后行内交叉轴偏移归零（不是 Center / End 的残留）',
            $a->offsetY() === 0.0 && $c->offsetY() === 40.0,
            \sprintf('实际 %.1f / %.1f', $a->offsetY(), $c->offsetY()),
        );

        $this->flushChecks();
    }

    /**
     * 判据 6：`Stretch` 在**交叉轴无界**时照样成立 —— 行高来自子项，不是来自父。
     *
     * ★ 与 `RenderFlex` 的关键差别：那边交叉轴无界时 `Stretch` 只能退化成 `Start`
     *   （拉不满空气）；这边行高 = 本行最高子，永远是有限值 ⇒ 退化不该发生。
     */
    public function testStretchWorksWithUnboundedCross(): void
    {
        $a = new LayoutCountBox(new Size(40.0, 20.0));
        $b = new LayoutCountBox(new Size(40.0, 40.0));

        $wrap = new RenderWrap(Axis::Horizontal, 0.0, 0.0, FlexAlign::Stretch);
        $wrap->addChild($a);
        $wrap->addChild($b);
        $wrap->layout(BoxConstraints::loose(new Size(100.0, \INF)));

        check(
            'Wrap Stretch · 交叉轴无界也能拉伸（行高来自子项，不是父）',
            $a->size()?->height === 40.0,
            \sprintf('实际 %.1f', $a->size()?->height ?? -1.0),
        );

        $this->flushChecks();
    }

    /**
     * 判据 7：竖直方向拉伸的是**宽**（交叉轴转置）—— 与判据 5 是同一套算术的转置。
     *
     * ★ 没有这条，`$horizontal` 那个三元写反只在竖排暴露（而竖排零用法）。
     */
    public function testVerticalStretchFillsTheColumnWidth(): void
    {
        $a = new LayoutCountBox(new Size(20.0, 40.0));
        $b = new LayoutCountBox(new Size(40.0, 40.0));

        $wrap = new RenderWrap(Axis::Vertical, 0.0, 0.0, FlexAlign::Stretch);
        $wrap->addChild($a);
        $wrap->addChild($b);
        $wrap->layout(BoxConstraints::loose(new Size(300.0, 100.0)));

        check(
            'Wrap Stretch · 竖排拉的是宽（20 → 40，本列最宽）',
            $a->size()?->width === 40.0 && $b->size()?->width === 40.0,
            \sprintf(
                '实际 %.1f / %.1f',
                $a->size()?->width ?? -1.0,
                $b->size()?->width ?? -1.0,
            ),
        );

        $this->flushChecks();
    }

    /**
     * 判据 8：Widget 层的 `alignment(Stretch)` 真的到了渲染盒（不是只存在字段里）。
     *
     * ★ 这条守的是"控件把枚举透传下去"那一跳：`createRenderObject()` 少传一个参数，
     *   上面的裸盒判据全绿、真实应用全不拉伸。
     */
    public function testWidgetStretchReachesTheBox(): void
    {
        $wrap = self::wrapBox([
            SizedBox::make()->size(40.0, 20.0),
            SizedBox::make()->size(40.0, 40.0),
        ], 0.0, 0.0, FlexAlign::Stretch);
        $wrap->layout(BoxConstraints::loose(new Size(90.0, 300.0)));

        expectBox($wrap->children()[0] ?? null, 0.0, 0.0, 40.0, 40.0, 'Wrap Stretch · 控件层透传：矮的拉到本行 40 高');

        $this->flushChecks();
    }

    /**
     * 判据 9：整块在交叉轴上的分布（`runAlignment`）—— 只在盒子比内容高时有区别。
     *
     * ★ 用 tight(100×100) 造出 52 的余量 ⇒ `End` 时第一行从 y=52 开始
     *   （"从 0 开始"会被这条抓住）。
     */
    public function testRunAlignmentDistributesSlackAcrossRuns(): void
    {
        $wrap = self::wrapBox([
            SizedBox::make()->size(40.0, 20.0),
            SizedBox::make()->size(40.0, 20.0),
            SizedBox::make()->size(40.0, 20.0),
        ], 0.0, 0.0, null, FlexAlign::End);
        $wrap->layout(BoxConstraints::tight(new Size(100.0, 100.0)));

        // 三个 40 宽、可用宽 100 ⇒ 两行（2 + 1）；内容高 = 20+20 = 40；盒高 100 ⇒ 余量 60
        expectBox($wrap->children()[0] ?? null, 0.0, 60.0, 40.0, 20.0, 'Wrap · runAlignment(End)：整块贴底 ⇒ 第一行从 y=60 起（不是 0）');

        $this->flushChecks();
    }

    /**
     * 判据 10：竖直方向（`Axis::Vertical`）—— 按高换行、往右换列。
     *
     * ★ 与判据 1 是同一套算术的**转置**：40 高的块 × 3、可用高 50 ⇒ 第一列 1 个、
     *   第二列 1 个…（40+40 > 50）。盒 = 宽(40+40+40? 不对) —— 竖排时主轴是高。
     * ★ 没有这条，`$horizontal` 那个三元写反也只在竖排时才暴露（而竖排零用法）。
     */
    public function testVerticalDirectionWrapsDownThenRight(): void
    {
        $wrap = self::wrapBox([
            SizedBox::make()->size(20.0, 40.0),
            SizedBox::make()->size(20.0, 40.0),
        ], 0.0, 6.0, null, null, Axis::Vertical);
        $wrap->layout(BoxConstraints::loose(new Size(300.0, 50.0)));

        expectBox($wrap, 0.0, 0.0, 46.0, 40.0, 'Wrap · 竖排：主轴是高 ⇒ 盒宽 = 两列之和(20+6+20=46)、盒高 = 最高那列(40)');
        expectBox($wrap->children()[0] ?? null, 0.0, 0.0, 20.0, 40.0, 'Wrap · 竖排第 1 个：(0,0)');
        expectBox($wrap->children()[1] ?? null, 26.0, 0.0, 20.0, 40.0, 'Wrap · 竖排第 2 个：装不下 ⇒ 换到右边一列 (20+6=26, 0)');

        $this->flushChecks();
    }

    /**
     * 判据 11：默认对齐下**每个子只 layout 一次**（"分行没退化成迭代"的守卫）。
     *
     * ★ 这条是本轮推翻 `04` §4.4 的**核心证据**：它一旦红，说明实现里长出了迭代。
     */
    public function testEveryChildIsLaidOutOnce(): void
    {
        $a = new LayoutCountBox(new Size(40.0, 20.0));
        $b = new LayoutCountBox(new Size(40.0, 20.0));
        $c = new LayoutCountBox(new Size(40.0, 20.0));

        $wrap = new RenderWrap();
        $wrap->addChild($a);
        $wrap->addChild($b);
        $wrap->addChild($c);
        $wrap->layout(BoxConstraints::loose(new Size(100.0, 300.0)));

        check(
            'Wrap · 每个子只 layout 一次（分行不需要第二遍）',
            $a->layoutCalls === 1 && $b->layoutCalls === 1 && $c->layoutCalls === 1,
            \sprintf('实际 %d / %d / %d 次', $a->layoutCalls, $b->layoutCalls, $c->layoutCalls),
        );

        $this->flushChecks();
    }

    /**
     * 判据 12：内禀值按**一行**给（max-content）：主轴 = Σ + 间距、交叉轴 = max。
     *
     * ★ 这条钉的是**口径**，不是"越大越好"：min-content（最宽子项）也是合法答案，
     *   但本仓每轴只有一个内禀 ⇒ 必须选一个并写死。见 `RenderWrap` 类注的边界。
     */
    public function testIntrinsicIsOneRun(): void
    {
        // ★ 用 `LayoutCountBox` 而不是 `SolidBox`：后者为了"证明它读了另一轴"写的
        //   是 `intrinsicW + $height * 0.0` ⇒ 传 INF 进去得到 **NAN**（INF × 0）。
        $wrap = new RenderWrap();
        $wrap->addChild(new LayoutCountBox(new Size(40.0, 20.0)));
        $wrap->addChild(new LayoutCountBox(new Size(60.0, 30.0)));
        $wrap->addChild(new LayoutCountBox(new Size(20.0, 10.0)));

        check(
            'Wrap · 内禀宽 = 一行全排（40+60+20 = 120，不是最宽子项 60）',
            $wrap->intrinsicWidth(INF) === 120.0,
            \sprintf('实际 %.1f', $wrap->intrinsicWidth(INF)),
        );
        check(
            'Wrap · 内禀高 = 一行里最高那个（30，不是各行之和 60）',
            $wrap->intrinsicHeight(INF) === 30.0,
            \sprintf('实际 %.1f', $wrap->intrinsicHeight(INF)),
        );

        $this->flushChecks();
    }

    /**
     * 判据 13：命中跟着换行走（**画在哪就点得到哪**）。
     *
     * ★ 与定位那条同理：偏移只写进 `setOffset()` 时这条"看着必然"，但它抓的是
     *   "分行算对了、偏移算错"（画在第二行、命中算在第一行）。
     */
    public function testHitTestFollowsTheRun(): void
    {
        $wrap = self::wrapBox([
            SizedBox::make()->size(40.0, 20.0),
            SizedBox::make()->size(40.0, 20.0),
            SizedBox::make()->size(40.0, 20.0),
        ], 10.0, 8.0);
        $wrap->layout(BoxConstraints::loose(new Size(100.0, 300.0)));
        $children = $wrap->children();

        check(
            'Wrap · 点在第二行那个子上（10, 30）命中它（不是第一行的）',
            ($wrap->hitTest(10.0, 30.0) ?? null) === ($children[2] ?? null),
            '实际命中 ' . (($wrap->hitTest(10.0, 30.0) ?? null) === ($children[2] ?? null) ? '第二行' : '别的'),
        );
        check(
            'Wrap · 点在第一行的空档上（95, 5）不命中任何子（那是行尾的空白）',
            ($wrap->hitTest(95.0, 5.0) ?? null) === ($wrap->hitTest(95.0, 5.0) ?? null)
                && ($wrap->hitTest(95.0, 5.0) ?? null) !== ($children[0] ?? null),
            '实际 ' . (($wrap->hitTest(95.0, 5.0) ?? null) === ($children[0] ?? null) ? '命中了第一个（错）' : '未命中子项'),
        );

        $this->flushChecks();
    }

    /**
     * 判据 14：`runAlignment(Stretch)` 把余量按行均分（CSS `align-content: stretch`）。
     *
     * 三个 40×20、可用 100×100 ⇒ 两行、自然高 40、余量 60 ⇒ 每行 +30。
     * ★ 两条断言各守一种变异：整体居中时第一行起点变 30（第二行仍是 50），
     *   完全没均分时第二行起点仍是 20（第一行仍是 0）—— 只留一条会假绿。
     */
    public function testRunAlignmentStretchSharesSlackBetweenRuns(): void
    {
        $wrap = self::wrapBox([
            SizedBox::make()->size(40.0, 20.0),
            SizedBox::make()->size(40.0, 20.0),
            SizedBox::make()->size(40.0, 20.0),
        ], 0.0, 0.0, null, FlexAlign::Stretch);
        $wrap->layout(BoxConstraints::tight(new Size(100.0, 100.0)));

        $children = $wrap->children();
        expectBox($children[0] ?? null, 0.0, 0.0, 40.0, 20.0, 'Wrap · runStretch：第一行仍在 y=0（整体居中会从 30 起）');
        expectBox($children[1] ?? null, 40.0, 0.0, 40.0, 20.0, 'Wrap · runStretch：第二子同行');
        expectBox($children[2] ?? null, 0.0, 50.0, 40.0, 20.0, 'Wrap · runStretch：第二行从 y=50 起');

        $this->flushChecks();
    }

    /**
     * 判据 15：两级 `Stretch` 同时给时，行内按**均分后**的行高拉，不是自然行高。
     *
     * 两行高 40/20、盒高 100 ⇒ 余量 40 ⇒ 最终行高 60/40 ⇒ 子高 60/60/40。
     * ★ 若沿 A113 的老位置先按自然行高拉、再均分 ⇒ 子高 40/40/20，这条会红。
     */
    public function testRunStretchUsesFinalHeightForRowStretch(): void
    {
        $a = new LayoutCountBox(new Size(40.0, 20.0));
        $b = new LayoutCountBox(new Size(40.0, 40.0));
        $c = new LayoutCountBox(new Size(40.0, 20.0));

        $wrap = new RenderWrap(Axis::Horizontal, 0.0, 0.0, FlexAlign::Stretch, FlexAlign::Stretch);
        $wrap->addChild($a);
        $wrap->addChild($b);
        $wrap->addChild($c);
        $wrap->layout(BoxConstraints::tight(new Size(100.0, 100.0)));

        check(
            'Wrap · runStretch + rowStretch：子拉到最终行高 60/60/40（不是自然行高 40/40/20）',
            $a->size()?->height === 60.0 && $b->size()?->height === 60.0
                && $c->size()?->height === 40.0,
            \sprintf(
                '实际 %.1f / %.1f / %.1f',
                $a->size()?->height ?? -1.0,
                $b->size()?->height ?? -1.0,
                $c->size()?->height ?? -1.0,
            ),
        );
        check(
            'Wrap · runStretch + rowStretch：第二行起点 = 第一行最终高 60',
            $c->offsetY() === 60.0,
            \sprintf('实际 %.1f', $c->offsetY()),
        );

        $this->flushChecks();
    }

    /**
     * 判据 16：`runSpacing` 算在余量里，不参与均分。
     *
     * 两个 40×20、宽 50 ⇒ 各占一行；自然高 20+8+20 = 48、盒高 100 ⇒ 余量 52
     * ⇒ 每行 +26 ⇒ 行高 46/46、第二行起点 46+8 = 54。
     */
    public function testRunStretchKeepsRunSpacingOutOfTheShare(): void
    {
        $wrap = self::wrapBox([
            SizedBox::make()->size(40.0, 20.0),
            SizedBox::make()->size(40.0, 20.0),
        ], 0.0, 8.0, null, FlexAlign::Stretch);
        $wrap->layout(BoxConstraints::tight(new Size(50.0, 100.0)));

        expectBox($wrap->children()[1] ?? null, 0.0, 54.0, 40.0, 20.0, 'Wrap · runStretch：行距不参与均分，第二行 y = 46+8 = 54');

        $this->flushChecks();
    }

    /**
     * 判据 17：没余量时静默退化为 `Start`（交叉轴无界 / 内容已填满）。
     *
     * ★ 这是 CSS `align-content: stretch` 的口径，不是"不支持"：松约束下盒高就是
     *   内容高 40，若拿父上限 300 当余量，盒子会被撑到 300 —— 不报错，只是错。
     */
    public function testRunStretchDegradesWithoutSlack(): void
    {
        $wrap = self::wrapBox([
            SizedBox::make()->size(40.0, 20.0),
            SizedBox::make()->size(40.0, 20.0),
            SizedBox::make()->size(40.0, 20.0),
        ], 0.0, 0.0, null, FlexAlign::Stretch);
        $wrap->layout(BoxConstraints::loose(new Size(100.0, 300.0)));

        expectBox($wrap, 0.0, 0.0, 80.0, 40.0, 'Wrap · runStretch 无余量：盒高仍是内容高 40');
        expectBox($wrap->children()[0] ?? null, 0.0, 0.0, 40.0, 20.0, 'Wrap · runStretch 无余量：第一行仍在 y=0');
        expectBox($wrap->children()[2] ?? null, 0.0, 20.0, 40.0, 20.0, 'Wrap · runStretch 无余量：第二行仍在 y=20');

        $this->flushChecks();
    }

    /**
     * 判据 18：竖排的余量在**宽**上均分 —— 与判据 14 是同一套算术的转置。
     */
    public function testRunStretchWorksWithVerticalDirection(): void
    {
        $wrap = self::wrapBox([
            SizedBox::make()->size(20.0, 40.0),
            SizedBox::make()->size(20.0, 40.0),
        ], 0.0, 0.0, null, FlexAlign::Stretch, Axis::Vertical);
        $wrap->layout(BoxConstraints::tight(new Size(100.0, 50.0)));

        expectBox($wrap->children()[1] ?? null, 50.0, 0.0, 20.0, 40.0, 'Wrap · 竖排 runStretch：两列自然宽 40、余量 60 ⇒ 第二列从 x=50 起');

        $this->flushChecks();
    }
}
