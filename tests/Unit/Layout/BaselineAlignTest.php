<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Layout;

use Drift\Dev\Smoke\Layout\SolidBox;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Diagnostics;
use Drift\Errors;
use Drift\Geometry\Axis;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\EdgeInsets;
use Drift\Geometry\FlexAlign;
use Drift\Geometry\Size;
use Drift\Layout\Overflow;
use Drift\Layout\RenderBox;
use Drift\Layout\RenderFlex;
use Drift\Layout\RenderText;
use Drift\Layout\RenderWrap;
use Drift\Rendering\Modifier;
use Drift\Text\DeterministicFontManager;
use Drift\Text\DeterministicMetricsProvider;
use Drift\Text\DeterministicShaper;
use Drift\Text\TextStyle;

/**
 * `FlexAlign::Baseline`：把一组混排的首行基线摆到同一条线上。
 *
 * 三条判据各自防一类静默错：
 * ① 有基线的子按**基线**对齐（不是顶对齐 / 底对齐 —— 那两种也"看起来差不多"）；
 * ② 无基线的子按**底边**落在这条线上（图标 + 文字的真需求）；
 * ③ 一个基线都没有 / 声明在 `Column` 或 `Wrap` 上 —— 按 `Start` 排，且留一条诊断。
 */
final class BaselineAlignTest extends SmokeTestCase
{
    /** @param list<RenderBox> $children */
    private static function row(FlexAlign $cross, array $children, float $spacing = 0.0): RenderFlex
    {
        $row = new RenderFlex(false, $spacing, new EdgeInsets(), $cross, Overflow::Clip);
        foreach ($children as $child) {
            $row->addChild($child);
        }

        return $row;
    }

    /** @return list<string> 上次读数之后新增的诊断 */
    private static function diagnosticsSince(int $before): array
    {
        return \array_slice(Errors::recentDiagnostics(), $before);
    }

    public function testBaselinesLineUp(): void
    {
        // 两个"文字盒"：高 20 基线 15、高 30 基线 22 ⇒ 锚点取靠下的 22
        $small = new SolidBox(new Size(40.0, 20.0), 40.0, 20.0, 15.0);
        $large = new SolidBox(new Size(40.0, 30.0), 40.0, 30.0, 22.0);

        self::row(FlexAlign::Baseline, [$small, $large])
            ->layout(new BoxConstraints(0.0, 200.0, 0.0, 40.0));

        $a = $small->offsetY();
        $b = $large->offsetY();

        check('Layout · 基线对齐：两基线落在同一处', $a + 15.0 === $b + 22.0, $a . '+15 vs ' . $b . '+22');
        check('Layout · 基线对齐：靠下的子不动', 0.0 === $b, (string) $b);
        check('Layout · 基线对齐：靠上的子下移基线差', 7.0 === $a, (string) $a);
    }

    public function testChildWithoutBaselineSitsOnTheLine(): void
    {
        // 图标（16×16，无基线）+ 文字（高 20 基线 15）：图标底边 16 比锚点低 ⇒ 不动
        $icon = new SolidBox(new Size(16.0, 16.0), 16.0, 16.0);
        $label = new SolidBox(new Size(40.0, 20.0), 40.0, 20.0, 15.0);

        self::row(FlexAlign::Baseline, [$icon, $label], 4.0)
            ->layout(new BoxConstraints(0.0, 200.0, 0.0, 40.0));

        check('Layout · 无基线子：底边已在锚点之下则不推', 0.0 === $icon->offsetY(), (string) $icon->offsetY());
        check('Layout · 有基线子：基线就是锚点', 0.0 === $label->offsetY(), (string) $label->offsetY());

        // 更矮的图标（8×8）：下移 7 让底边正好落在锚点 15 上
        $tiny = new SolidBox(new Size(8.0, 8.0), 8.0, 8.0);
        $label2 = new SolidBox(new Size(40.0, 20.0), 40.0, 20.0, 15.0);

        self::row(FlexAlign::Baseline, [$tiny, $label2])
            ->layout(new BoxConstraints(0.0, 200.0, 0.0, 40.0));

        check('Layout · 无基线子按底边贴线', 7.0 === $tiny->offsetY(), (string) $tiny->offsetY());
    }

    public function testNoBaselineAnywhereFallsBackToStart(): void
    {
        $short = new SolidBox(new Size(30.0, 12.0), 30.0, 12.0);
        $tall = new SolidBox(new Size(30.0, 24.0), 30.0, 24.0);

        self::row(FlexAlign::Baseline, [$short, $tall])
            ->layout(new BoxConstraints(0.0, 200.0, 0.0, 40.0));

        // 锚点 0 时 `max(0, 0 - 高)` 全贴顶 —— 这正是"一个基线都没有"的退路
        check(
            'Layout · 无基线可对：整排不位移',
            0.0 === $short->offsetY() && 0.0 === $tall->offsetY(),
            $short->offsetY() . '/' . $tall->offsetY(),
        );
    }

    /**
     * 竖直方向声明 `Baseline`：按 `Start` 排 + 一条诊断。
     *
     * ★ 用**两个**实例：去重是「key 级、进程一次」而不是「每盒一个布尔」—— 后者会随
     *   盒数刷屏（一帧几十个 `Column` 就是几十条），前者才是 `Diagnostics` 的语义。
     * ★ `Diagnostics::reset()` 只清去重状态，让结论不依赖测试执行顺序。
     */
    public function testColumnReportsBaselineOncePerKey(): void
    {
        Diagnostics::reset();
        $before = \count(Errors::recentDiagnostics());

        $offsets = [];
        for ($i = 0; $i < 2; ++$i) {
            $child = new SolidBox(new Size(30.0, 12.0), 30.0, 12.0, 9.0);
            $column = new RenderFlex(true, 0.0, new EdgeInsets(), FlexAlign::Baseline, Overflow::Clip);
            $column->addChild($child);
            $column->layout(new BoxConstraints(0.0, 100.0, 0.0, 100.0));
            $offsets[] = $child->offsetY();
        }

        $hits = 0;
        foreach (self::diagnosticsSince($before) as $entry) {
            if (\str_contains($entry, '[DX] flex/baseline-on-column')) {
                ++$hits;
            }
        }

        check('Layout · Column 上声明 Baseline 按 Start 排', [0.0, 0.0] === $offsets, \implode('/', $offsets));
        check('Layout · 两个 Column 只报一条诊断', 1 === $hits, (string) $hits);
    }

    public function testWrapReportsBaselineUnsupported(): void
    {
        Diagnostics::reset();
        $before = \count(Errors::recentDiagnostics());

        $wrap = new RenderWrap(Axis::Horizontal, 0.0, 0.0, FlexAlign::Baseline, FlexAlign::Start);
        $wrap->addChild(new SolidBox(new Size(10.0, 10.0), 10.0, 10.0, 8.0));
        $wrap->layout(new BoxConstraints(0.0, 100.0, 0.0, 100.0));

        $ring = self::diagnosticsSince($before);
        check(
            'Layout · Wrap 上声明 Baseline 要留诊断',
            1 === \count($ring) && \str_contains($ring[0], '[DX] wrap/baseline-unsupported'),
            \implode('；', $ring),
        );
    }

    public function testTextBoxReportsFirstLineBaseline(): void
    {
        $metrics = new DeterministicMetricsProvider(
            DeterministicFontManager::standard()->collection(),
            new DeterministicShaper(),
        );
        $box = new RenderText('Ag', TextStyle::of(14.0), $metrics);

        check('Layout · 没排版过的文本盒没有基线', null === $box->baseline());

        $box->layout(new BoxConstraints(0.0, 200.0, 0.0, 100.0));

        // 14px / 行高 1.2 / 字体面 ascent .875 descent .125（`DeterministicFontManager`）
        // ⇒ 基线 = 16.8/2 + (0.875-0.125)×14/2 = 13.65
        $baseline = $box->baseline();
        $height = $box->size()?->height ?? 0.0;
        check('Layout · 文本盒报首行基线', null !== $baseline);
        check(
            'Layout · 首行基线 = 半行高 + 半 x 高度',
            null !== $baseline && \abs($baseline - 13.65) < 1e-6,
            (string) $baseline,
        );
        check(
            'Layout · 基线落在盒内',
            null !== $baseline && $baseline > 0.0 && $baseline < $height,
            $baseline . ' / 高 ' . $height,
        );
    }

    /**
     * 带内边距的文本盒：基线是**盒顶**到基线的距离，必须含 `padding.top`。
     *
     * ★ 段落画在内容盒坐标系（`paint()` 已平移），基线漏加 padding 的后果是
     *   混排里整体偏下 `padTop` —— 静默、且看起来像"字体度量不准"。
     */
    public function testPaddedTextBoxBaselineIncludesPadding(): void
    {
        $metrics = new DeterministicMetricsProvider(
            DeterministicFontManager::standard()->collection(),
            new DeterministicShaper(),
        );
        $padded = new RenderText('Ag', TextStyle::of(14.0), $metrics);
        $padded->setMods((new Modifier())->withPadding(0.0, 10.0, 0.0, 0.0));
        $padded->layout(new BoxConstraints(0.0, 200.0, 0.0, 100.0));

        $baseline = $padded->baseline();
        check(
            'Layout · 文本盒基线含 padding.top',
            null !== $baseline && \abs($baseline - 23.65) < 1e-6,
            (string) $baseline,
        );

        // 与一个无内边距、基线 15 的盒子混排：两基线的**绝对位置**必须相同。
        // ★ 左边用写死的 23.65（上一条判据钉住的真值），不用 `$padded->baseline()` ——
        //   后者等于拿协议验协议：基线报错时两边同时错，等式照样成立。
        $plain = new SolidBox(new Size(20.0, 20.0), 20.0, 20.0, 15.0);
        self::row(FlexAlign::Baseline, [$padded, $plain])
            ->layout(new BoxConstraints(0.0, 200.0, 0.0, 100.0));

        $left = $padded->offsetY() + 23.65;
        $right = $plain->offsetY() + 15.0;
        check('Layout · 带内边距的文本与无内边距的盒基线重合', \abs($left - $right) < 1e-9, $left . ' vs ' . $right);
    }
}
