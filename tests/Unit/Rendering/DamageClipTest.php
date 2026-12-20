<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Rendering;

use Drift\App\Frame;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\DamageRegion;
use Drift\Geometry\Rect;
use Drift\Geometry\Scale;
use Drift\Geometry\Size;
use Drift\Rendering\CanvasSurface;
use Drift\Rendering\Color;
use Drift\Rendering\DisplayList;
use Drift\Rendering\Paint;
use Drift\Rendering\RasterCanvas;
use Drift\Rendering\RecordingCanvas;
use Drift\Rendering\RenderBackend;
use Drift\Rendering\SkiaCanvas;
use Drift\Rendering\SurfaceCanvas;
use Drift\Rendering\SurfacePresenter;
use Drift\Widget\Column;
use Drift\Widget\SizedBox;

/**
 * 矩形并集裁剪（损伤区）在画布 / 命令流 / 帧叠加层上的落点。
 *
 * ★ 判据必须两侧同时成立：并集内画上、并集外（含两块之间的空隙）保持旧像素。
 */
final class DamageClipTest extends SmokeTestCase
{
    public function testRasterClipRegionKeepsOnlyUnion(): void
    {
        $canvas = new RasterCanvas(80, 80, Color::white(), Scale::of(1.0));
        $region = DamageRegion::of(new Rect(0.0, 0.0, 20.0, 20.0))
            ->with(new Rect(50.0, 50.0, 20.0, 20.0));

        $canvas->pushClipRegion($region);
        $canvas->drawRect(new Rect(0.0, 0.0, 80.0, 80.0), Paint::fill(Color::fromRgb(255, 0, 0)));
        $canvas->popClip();

        check(
            '裁剪并集 · 两块损伤内画上',
            $this->isRed($canvas->pixelAt(5, 5)) && $this->isRed($canvas->pixelAt(60, 60)),
            $this->fmt($canvas->pixelAt(5, 5)) . ' / ' . $this->fmt($canvas->pixelAt(60, 60)),
        );
        check(
            '裁剪并集 · 空隙与并集外保持旧像素',
            $this->isWhite($canvas->pixelAt(40, 40)) && $this->isWhite($canvas->pixelAt(75, 5)),
            $this->fmt($canvas->pixelAt(40, 40)) . ' / ' . $this->fmt($canvas->pixelAt(75, 5)),
        );
    }

    public function testRasterClipRegionIntersectsExistingClip(): void
    {
        $canvas = new RasterCanvas(80, 80, Color::white(), Scale::of(1.0));

        $canvas->pushClip(new Rect(0.0, 0.0, 40.0, 80.0));
        $canvas->pushClipRegion(
            DamageRegion::of(new Rect(20.0, 0.0, 40.0, 20.0))
                ->with(new Rect(50.0, 40.0, 20.0, 20.0))
        );
        $canvas->drawRect(new Rect(0.0, 0.0, 80.0, 80.0), Paint::fill(Color::fromRgb(255, 0, 0)));
        $canvas->popClip();
        $canvas->popClip();

        check(
            '裁剪并集 · 与已有裁剪求交（交集内画上、外侧被旧裁剪挡住）',
            $this->isRed($canvas->pixelAt(25, 10)) && $this->isWhite($canvas->pixelAt(60, 50)) && $this->isWhite($canvas->pixelAt(10, 10)),
            $this->fmt($canvas->pixelAt(25, 10)) . ' / ' . $this->fmt($canvas->pixelAt(60, 50)) . ' / ' . $this->fmt($canvas->pixelAt(10, 10)),
        );
    }

    public function testRecordingCanvasRoundTripsClipRegion(): void
    {
        $list = new DisplayList();
        $rec = new RecordingCanvas($list);
        $region = DamageRegion::of(new Rect(4.0, 4.0, 8.0, 8.0))
            ->with(new Rect(30.0, 30.0, 8.0, 8.0));
        $rec->pushClipRegion($region);
        $rec->drawRect(new Rect(0.0, 0.0, 80.0, 80.0), Paint::fill(Color::fromRgb(0, 0, 255)));
        $rec->popClip();
        $rec->assertFrameBalanced();

        $canvas = new RasterCanvas(80, 80, Color::white(), Scale::of(1.0));
        $list->replay($canvas);

        check(
            '命令流 · OP_PUSH_CLIP_REGION 录制回放保留并集裁剪',
            $list->countOp(DisplayList::OP_PUSH_CLIP_REGION) === 1
                && $this->isBlue($canvas->pixelAt(6, 6))
                && $this->isBlue($canvas->pixelAt(34, 34))
                && $this->isWhite($canvas->pixelAt(20, 20)),
            $this->fmt($canvas->pixelAt(6, 6)) . ' / ' . $this->fmt($canvas->pixelAt(34, 34)) . ' / ' . $this->fmt($canvas->pixelAt(20, 20)),
        );
    }

    public function testSkiaClipRegionPacksDeviceRects(): void
    {
        skiaBridgeReset();
        $canvas = new SkiaCanvas(80, 40, Color::white(), Scale::of(2.0));
        $canvas->pushClipRegion(
            DamageRegion::of(new Rect(1.0, 2.0, 3.0, 4.0))
                ->with(new Rect(10.0, 5.0, 2.0, 2.0))
        );
        $canvas->popClip();

        $found = null;
        foreach (skiaCalls() as $call) {
            if ($call[0] === 'push_clip_region') {
                $found = $call;
            }
        }
        $packed = $found === null ? [] : array_values(\unpack('V*', (string) $found[2]));
        check(
            'SkiaCanvas · pushClipRegion 按物理像素打包并集矩形调桥',
            $found !== null && $found[1] === 2
                && $packed === [2, 4, 8, 12, 20, 10, 24, 14],
            $found === null ? 'no push_clip_region' : \json_encode($packed),
        );
    }

    public function testPartialFrameAfterPaintIsClippedToDamage(): void
    {
        $presenter = new NullPresenter();
        $surface = new CanvasSurface(1, RenderBackend::Soft, $presenter);
        $surface->resize(100, 100, 1.0);

        $root = Column::make()->children([
            SizedBox::make()->size(20.0, 20.0)->background(Color::fromRgb(255, 0, 0))->opacity(0.5),
        ]);
        $element = $root->createElement();
        $element->mount(null, smokeContext());
        $frame = new Frame($surface);
        $tight = BoxConstraints::tight(new Size(100.0, 100.0));
        $afterPaint = static function (\Drift\Rendering\Canvas $canvas): void {
            // 半透明整屏叠加：局部帧若整张重画会在旧像素上反复叠加
            $canvas->drawRect(new Rect(0.0, 0.0, 100.0, 100.0), Paint::fill(new Color(0, 0, 0, 128)));
        };

        $frame->run($element, $tight, 0.0, [], $afterPaint);
        $box = $element->childAt(0)->effectiveBox();
        check('叠加裁剪 · 前置：找到可改合成的子盒', $box !== null);
        if ($box === null) {
            $this->flushChecks();

            return;
        }

        $outsideBefore = $this->pixelOf($presenter, 80, 80);
        $insideBefore = $this->pixelOf($presenter, 10, 10);

        $box->setCompose(0.25);
        $painted = $frame->run($element, $tight, 16.0, [], $afterPaint);

        $outsideAfter = $this->pixelOf($presenter, 80, 80);
        $insideAfter = $this->pixelOf($presenter, 10, 10);
        check(
            '叠加裁剪 · 局部帧真的画了且损伤内像素更新',
            $painted && $insideAfter !== $insideBefore,
            "painted={$painted} before={$insideBefore} after={$insideAfter}",
        );
        check(
            '叠加裁剪 · 损伤区外的半透明叠加不再重复混合（像素保持不变）',
            $outsideAfter === $outsideBefore,
            "before={$outsideBefore} after={$outsideAfter}",
        );

        $this->flushChecks();
    }

    private function pixelOf(NullPresenter $presenter, int $x, int $y): string
    {
        $canvas = $presenter->lastCanvas;
        if (!$canvas instanceof RasterCanvas) {
            return 'no-raster';
        }

        return $this->fmt($canvas->pixelAt($x, $y));
    }

    private function isRed(Color $c): bool
    {
        return $c->r === 255 && $c->g === 0 && $c->b === 0;
    }

    private function isWhite(Color $c): bool
    {
        return $c->r === 255 && $c->g === 255 && $c->b === 255;
    }

    private function isBlue(Color $c): bool
    {
        return $c->r === 0 && $c->g === 0 && $c->b === 255;
    }

    private function fmt(Color $c): string
    {
        return \sprintf('%d,%d,%d,%d', $c->r, $c->g, $c->b, $c->a);
    }
}

/** @internal 帧测试不需要贴屏；只记下最近一张画布供断言读像素 */
final class NullPresenter implements SurfacePresenter
{
    public ?SurfaceCanvas $lastCanvas = null;

    public function present(
        int $windowHandle,
        SurfaceCanvas $canvas,
        int $width,
        int $height,
        ?Rect $damage = null,
    ): void {
        $this->lastCanvas = $canvas;
    }
}
