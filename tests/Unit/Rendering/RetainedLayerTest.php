<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Rendering;

use Drift\App\Frame;
use Drift\Core\Pipeline;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Rect;
use Drift\Geometry\Scale;
use Drift\Geometry\Size;
use Drift\Rendering\ClipRectLayer;
use Drift\Rendering\Color;
use Drift\Rendering\DisplayList;
use Drift\Rendering\OpacityLayer;
use Drift\Rendering\Paint;
use Drift\Rendering\PictureLayer;
use Drift\Rendering\RasterCanvas;
use Drift\Rendering\TransformLayer;
use Drift\Testing\RecordingSurface;
use Drift\Widget\Column;
use Drift\Widget\SizedBox;

/**
 * 保留式图层树：层对象属性可变，改属性不重录命令流，回放读当前值；
 * 离屏层是真组不透明度（重叠子不双乘）。
 */
final class RetainedLayerTest extends SmokeTestCase
{
    private static function raster(int $w, int $h): RasterCanvas
    {
        return new RasterCanvas($w, $h, Color::white(), Scale::of(1.0));
    }

    public function testRetainedOpacityReadsCurrentValueWithoutReRecord(): void
    {
        $picture = new PictureLayer(new DisplayList());
        $rec = new \Drift\Rendering\RecordingCanvas($picture->picture);
        $rec->drawRect(new Rect(0.0, 0.0, 40.0, 40.0), Paint::fill(Color::black()));

        $layer = new OpacityLayer($picture, 0.5);
        $list = new DisplayList();
        $list->record(DisplayList::OP_DRAW_LAYER, $layer);

        $a = self::raster(60, 60);
        $list->replay($a);
        $before = $a->pixelAt(20, 20)->r;

        // 只改层字段，命令流一字不动
        $layer->opacity = 0.25;
        $b = self::raster(60, 60);
        $list->replay($b);
        $after = $b->pixelAt(20, 20)->r;

        check(
            '保留层 · 改 opacity 字段不重录，回放读当前值（0.5 ⇒ ≈127，0.25 ⇒ ≈191）',
            abs($before - 127) <= 2 && abs($after - 191) <= 2 && $list->count() === 1,
            "before={$before} after={$after} ops={$list->count()}"
        );
        check(
            '保留层 · countOp 计入层自身发出的 op（OP_LAYER_PUSH / OP_TRANSLATE）',
            $list->countOp(DisplayList::OP_LAYER_PUSH) === 1
                && $list->countOp(DisplayList::OP_SAVE) === 1
                && $list->containsOp(DisplayList::OP_LAYER_PUSH),
            'push=' . $list->countOp(DisplayList::OP_LAYER_PUSH)
        );

        $this->flushChecks();
    }

    public function testTransformAndClipLayersReplayAtCurrentProps(): void
    {
        $picture = new PictureLayer(new DisplayList());
        $rec = new \Drift\Rendering\RecordingCanvas($picture->picture);
        $rec->drawRect(new Rect(0.0, 0.0, 10.0, 10.0), Paint::fill(Color::black()));

        $transform = new TransformLayer($picture, 0.0, 0.0, null, 20.0, 10.0);
        $list = new DisplayList();
        $list->record(DisplayList::OP_DRAW_LAYER, $transform);

        $canvas = self::raster(60, 60);
        $list->replay($canvas);
        check(
            '保留层 · TransformLayer 的 dx/dy 生效（(25,15) 黑、(5,5) 白）',
            $canvas->pixelAt(25, 15)->r === 0 && $canvas->pixelAt(5, 5)->r === 255,
            'moved=' . $canvas->pixelAt(25, 15)->r . ' home=' . $canvas->pixelAt(5, 5)->r
        );

        $big = new PictureLayer(new DisplayList());
        $bigRec = new \Drift\Rendering\RecordingCanvas($big->picture);
        $bigRec->drawRect(new Rect(0.0, 0.0, 40.0, 40.0), Paint::fill(Color::black()));
        $clip = new ClipRectLayer($big, new Rect(0.0, 0.0, 20.0, 20.0));
        $clipList = new DisplayList();
        $clipList->record(DisplayList::OP_DRAW_LAYER, $clip);

        $clipped = self::raster(60, 60);
        $clipList->replay($clipped);
        check(
            '保留层 · ClipRectLayer 裁到矩形（(10,10) 黑、(30,30) 白）',
            $clipped->pixelAt(10, 10)->r === 0 && $clipped->pixelAt(30, 30)->r === 255,
            'in=' . $clipped->pixelAt(10, 10)->r . ' out=' . $clipped->pixelAt(30, 30)->r
        );

        $this->flushChecks();
    }

    public function testOffscreenLayerIsTrueGroupOpacity(): void
    {
        $canvas = self::raster(80, 80);
        $canvas->pushLayer(0.5);
        $canvas->drawRect(new Rect(0.0, 0.0, 50.0, 50.0), Paint::fill(Color::black()));
        $canvas->drawRect(new Rect(25.0, 0.0, 50.0, 50.0), Paint::fill(Color::black()));
        $canvas->popLayer();

        $left = $canvas->pixelAt(10, 25)->r;
        $overlap = $canvas->pixelAt(40, 25)->r;
        check(
            '离屏层 · 重叠子与单层同色（真组不透明度，不双乘变淡）',
            abs($left - 127) <= 2 && abs($overlap - 127) <= 2,
            "left={$left} overlap={$overlap}"
        );

        $nested = self::raster(40, 40);
        $nested->pushLayer(0.5);
        $nested->pushLayer(0.5);
        $nested->drawRect(new Rect(0.0, 0.0, 40.0, 40.0), Paint::fill(Color::black()));
        $nested->popLayer();
        $nested->popLayer();
        $px = $nested->pixelAt(20, 20)->r;
        check(
            '离屏层 · 嵌套 0.5×0.5 = 0.25（白底上 ≈191）',
            abs($px - 191) <= 2,
            "px={$px}"
        );

        $this->flushChecks();
    }

    public function testComposeAnimationReplaysBoundaryAndUpdatesPixels(): void
    {
        $root = Column::make()->children([
            SizedBox::make()
                ->size(40.0, 40.0)
                ->background(Color::fromRgb(255, 0, 0))
                ->opacity(0.5),
        ])->repaintBoundary();
        $element = $root->createElement();
        $element->mount(null, smokeContext());

        $surface = new RecordingSurface();
        $surface->resize(100, 100, 1.0);
        $frame = new Frame($surface);
        $tight = BoxConstraints::tight(new Size(100.0, 100.0));
        $frame->run($element, $tight, 0.0);

        $box = $element->childAt(0)->effectiveBox();
        check(
            '保留层 · 前置：找到带 compose 的盒',
            $box !== null && $box->composeOpacity() === 0.5,
            'opacity=' . ($box === null ? 'null' : (string) $box->composeOpacity())
        );
        if ($box === null) {
            $this->flushChecks();

            return;
        }

        $p1 = $surface->raster()->pixelAt(10, 10);
        $pipeline = Pipeline::current();
        $paintBefore = $pipeline->paintCount();
        $replayBefore = $pipeline->replayCount();

        // 两端都非恒等：只改保留层字段，不失效外层边界缓存
        $box->setCompose(0.25);
        $frame->run($element, $tight, 16.0);

        $p2 = $surface->raster()->pixelAt(10, 10);
        check(
            '保留层 · 合成动画不重录外层边界（paintCount 不涨、replayCount 涨）',
            $pipeline->paintCount() === $paintBefore && $pipeline->replayCount() > $replayBefore,
            'paint=' . ($pipeline->paintCount() - $paintBefore) . ' replay=' . ($pipeline->replayCount() - $replayBefore)
        );
        check(
            '保留层 · 回放读新 opacity（像素从 0.5 变到 0.25）',
            abs($p1->g - 127) <= 2 && abs($p2->g - 191) <= 2,
            'g1=' . $p1->g . ' g2=' . $p2->g
        );

        $this->flushChecks();
    }
}
