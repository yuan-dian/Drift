<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Rendering;

use Drift\Core\Pipeline;
use Drift\Dev\Bench\FrameTaxApp;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Rect;
use Drift\Geometry\Scale;
use Drift\Geometry\Size;
use Drift\Layout\RenderBox;
use Drift\Rendering\CanvasSurface;
use Drift\Rendering\Color;
use Drift\Rendering\RasterCanvas;
use Drift\Rendering\RenderBackend;
use Drift\Rendering\SurfaceCanvas;
use Drift\Rendering\SurfacePresenter;
use Drift\Widget\BuildContext;
use Drift\Widget\Column;
use Drift\Widget\Row;
use Drift\Widget\SizedBox;
use Drift\Widget\State;
use Drift\Widget\StatefulWidget;
use Drift\Widget\Text;
use Drift\Widget\Widget;

/**
 * 自动 relayout boundary 与局部布局帧（A54）。
 *
 * 三条判据缺一不可：
 *   - 边界判定：显式尺寸盒停在自身；有基线的文本盒不作边界（上传父）；
 *   - 局部帧：单点尺寸变化只排边界，损伤局部且像素与全量重绘逐字节相同；
 *   - 上传：边界尺寸真变时父盒跟着重排（不然父尺寸停在旧值）。
 */
final class RelayoutBoundaryTest extends SmokeTestCase
{
    private const int W = 200;

    public function testBoundaryStopsAtExplicitSizeAndNotAtText(): void
    {
        $tight = BoxConstraints::tight(new Size((float) self::W, (float) self::W));
        $app = new FrameTaxApp(static fn(): Widget => Column::make()->children([
            SizedBox::make(Text::make('x'))->size(100.0, 100.0),
            Row::make()->children([SizedBox::make()->size(10.0, 10.0)]),
        ]));
        $surface = new \Drift\Dev\Smoke\Frame\SurfaceProbe();
        $surface->resize(self::W, self::W, 1.0);
        $app->attach($surface, $tight);
        $app->frame(0.0, $tight);

        $rootBox = $app->root()?->effectiveBox();
        $sizedBox = $rootBox?->childAt(0);
        $textBox = $sizedBox instanceof RenderBox ? $sizedBox->childAt(0) : null;
        $rowBox = $rootBox?->childAt(1);
        check(
            '边界 · 夹具就位（根 / 显式尺寸盒 / 文本盒 / Row）',
            $rootBox !== null && $sizedBox instanceof RenderBox && $textBox instanceof RenderBox && $rowBox instanceof RenderBox,
        );
        if (!$rootBox instanceof RenderBox || !$sizedBox instanceof RenderBox
            || !$textBox instanceof RenderBox || !$rowBox instanceof RenderBox) {
            return;
        }

        $pipeline = Pipeline::current();
        $pipeline->takeDirtyLayout();

        // 显式两轴尺寸 ⇒ 边界：标脏只登记自己，不上传根
        $sizedBox->markNeedsLayout();
        $dirty = $pipeline->takeDirtyLayout();
        check(
            '边界 · 显式尺寸盒标脏只登记自己（不传根）',
            \count($dirty) === 1 && $dirty[0] === $sizedBox,
            'count=' . \count($dirty),
        );
        $sizedBox->layout($sizedBox->rawConstraints() ?? $tight);

        // 文本盒有基线 ⇒ 不作边界：上传到父边界（显式尺寸盒）
        $textBox->markNeedsLayout();
        $dirty = $pipeline->takeDirtyLayout();
        check(
            '边界 · 文本盒（有基线）上传到父边界',
            \count($dirty) === 1 && $dirty[0] === $sizedBox,
            'count=' . \count($dirty),
        );
        $sizedBox->layout($sizedBox->rawConstraints() ?? $tight);

        // 无显式尺寸的 Row 不是边界：上传到根边界
        $rowBox->markNeedsLayout();
        $dirty = $pipeline->takeDirtyLayout();
        check(
            '边界 · 非边界盒上传到最近边界（根）',
            \count($dirty) === 1 && $dirty[0] === $rootBox,
            'count=' . \count($dirty),
        );
        $rootBox->layout($tight);
    }

    public function testLocalRelayoutFramePaintsOnlyDamageAndMatchesFullRedraw(): void
    {
        $tight = BoxConstraints::tight(new Size((float) self::W, (float) self::W));
        $presenter = new RelayoutCapturePresenter();
        $surface = new CanvasSurface(31, RenderBackend::Soft, $presenter);
        $surface->resize(self::W, self::W, 1.0);
        $app = new FrameTaxApp(static fn(): Widget => new RelayoutProbeWidget());
        $app->attach($surface, $tight);
        $app->frame(0.0, $tight);

        $rootBox = $app->root()?->effectiveBox();
        $state = self::findState($app->root(), RelayoutProbeState::class);
        check('局部帧 · 夹具就位（根盒 + State）', $rootBox !== null && $state !== null);
        if ($rootBox === null || $state === null) {
            return;
        }

        $pipeline = Pipeline::current();
        $layoutsBefore = $pipeline->layoutCount();
        $state->innerWidth = 60.0;
        $state->innerHeight = 30.0;
        $state->markDirty();
        $app->frame(16.0, $tight);

        check(
            '局部帧 · 单点尺寸变化没退回整树重排（排过的盒数 < 全树）',
            $pipeline->layoutCount() - $layoutsBefore < 6,
            'layouts=' . ($pipeline->layoutCount() - $layoutsBefore),
        );
        $damage = $presenter->damageAt(1);
        check(
            '局部帧 · 损伤是局部矩形（不是整帧）',
            $damage !== null && ($damage->width < self::W || $damage->height < self::W),
            $damage === null ? 'null' : \sprintf('%g×%g', $damage->width, $damage->height),
        );

        $fresh = new RasterCanvas(self::W, self::W, Color::white(), Scale::of(1.0));
        $rootBox->paintComposed($fresh);
        $expected = $fresh->toRgba();
        $actual = $presenter->rgbaAt(1);
        check('局部帧 · 像素与全量重绘逐字节相同', $actual === $expected, self::firstDiff($actual, $expected));
    }

    public function testBoundarySizeChangeUploadsToParent(): void
    {
        $tight = BoxConstraints::tight(new Size((float) self::W, (float) self::W));
        $app = new FrameTaxApp(static fn(): Widget => new ShrinkProbeWidget());
        $surface = new \Drift\Dev\Smoke\Frame\SurfaceProbe();
        $surface->resize(self::W, self::W, 1.0);
        $app->attach($surface, $tight);
        $app->frame(0.0, $tight);

        $rootBox = $app->root()?->effectiveBox();
        $rowBox = $rootBox?->childAt(0);
        $state = self::findState($app->root(), ShrinkProbeState::class);
        check('上传 · 夹具就位（根 / 行盒 / State）', $rootBox instanceof RenderBox && $rowBox instanceof RenderBox && $state !== null);
        if (!$rootBox instanceof RenderBox || !$rowBox instanceof RenderBox || $state === null) {
            return;
        }
        check(
            '上传 · 首帧行宽跟子边界走（40）',
            $rowBox->size() !== null && \abs($rowBox->size()->width - 40.0) < 0.01,
            'w=' . (string) ($rowBox->size()->width ?? -1),
        );

        $state->childWidth = 80.0;
        $state->markDirty();
        $app->frame(16.0, $tight);

        check(
            '上传 · 边界尺寸变后父行跟着重排（40 → 80）',
            $rowBox->size() !== null && \abs($rowBox->size()->width - 80.0) < 0.01,
            'w=' . (string) ($rowBox->size()->width ?? -1),
        );
        check(
            '上传 · 根仍受紧约束（200×200）',
            $rootBox->size() !== null
                && \abs($rootBox->size()->width - (float) self::W) < 0.01
                && \abs($rootBox->size()->height - (float) self::W) < 0.01,
        );
    }

    /**
     * @template T of State
     * @param class-string<T> $class
     * @return T|null
     */
    private static function findState(?\Drift\Widget\Element $e, string $class): ?State
    {
        if ($e === null) {
            return null;
        }
        if ($e instanceof \Drift\Widget\StatefulElement && $e->state() instanceof $class) {
            return $e->state();
        }
        for ($i = 0; $i < $e->childCount(); $i++) {
            $found = self::findState($e->childAt($i), $class);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    private static function firstDiff(string $a, string $b): string
    {
        if ($a === $b) {
            return 'equal';
        }
        $n = \min(\strlen($a), \strlen($b));
        for ($i = 0; $i < $n; $i++) {
            if ($a[$i] !== $b[$i]) {
                return \sprintf('len %d/%d, first diff at byte %d (%d vs %d)', \strlen($a), \strlen($b), $i, \ord($a[$i]), \ord($b[$i]));
            }
        }

        return \sprintf('len %d/%d, prefix equal', \strlen($a), \strlen($b));
    }
}

/** @internal 捕获每帧像素与损伤（局部测试自用，不复用别处的 Presenter） */
final class RelayoutCapturePresenter implements SurfacePresenter
{
    /** @var list<array{rgba: string, damage: ?Rect}> */
    private array $frames = [];

    public function present(int $windowHandle, SurfaceCanvas $canvas, int $width, int $height, ?Rect $damage = null): void
    {
        $this->frames[] = ['rgba' => $canvas->toRgba(), 'damage' => $damage];
    }

    public function damageAt(int $index): ?Rect
    {
        return $this->frames[$index]['damage'] ?? null;
    }

    public function rgbaAt(int $index): string
    {
        return $this->frames[$index]['rgba'] ?? '';
    }
}

/** @internal 局部尺寸变化探针：外层固定 100×100，内部叶可变 */
final class RelayoutProbeWidget extends StatefulWidget
{
    public function createState(): State
    {
        return new RelayoutProbeState();
    }
}

/** @internal */
final class RelayoutProbeState extends State
{
    public float $innerWidth = 20.0;

    public float $innerHeight = 20.0;

    public function build(BuildContext $ctx): Widget
    {
        return Column::make()->children([
            SizedBox::make(
                Column::make()->children([
                    SizedBox::make()
                        ->size($this->innerWidth, $this->innerHeight)
                        ->background(Color::fromRgb(255, 0, 0)),
                    SizedBox::make()->size(20.0, 20.0)->background(Color::fromRgb(0, 0, 255)),
                ])
            )->size(100.0, 100.0)->background(Color::fromRgb(180, 180, 180)),
            SizedBox::make()->size(20.0, 20.0)->background(Color::fromRgb(0, 160, 0)),
        ]);
    }
}

/** @internal 边界尺寸变化上传父探针 */
final class ShrinkProbeWidget extends StatefulWidget
{
    public function createState(): State
    {
        return new ShrinkProbeState();
    }
}

/** @internal */
final class ShrinkProbeState extends State
{
    public float $childWidth = 40.0;

    public function build(BuildContext $ctx): Widget
    {
        return Column::make()->children([
            Row::make()->children([
                SizedBox::make()
                    ->size($this->childWidth, 20.0)
                    ->background(Color::fromRgb(200, 40, 40)),
            ]),
        ]);
    }
}
