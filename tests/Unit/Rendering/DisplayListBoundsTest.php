<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Rendering;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\Matrix2D;
use Drift\Geometry\Rect;
use Drift\Rendering\Canvas;
use Drift\Rendering\ClipRectLayer;
use Drift\Rendering\Color;
use Drift\Rendering\DisplayList;
use Drift\Rendering\GroupLayer;
use Drift\Rendering\Layer;
use Drift\Rendering\OpacityLayer;
use Drift\Rendering\Paint;
use Drift\Rendering\Path;
use Drift\Rendering\PictureLayer;
use Drift\Rendering\RecordingCanvas;
use Drift\Rendering\TransformLayer;
use Drift\Text\DeterministicFontManager;
use Drift\Text\DeterministicMetricsProvider;
use Drift\Text\DeterministicShaper;
use Drift\Text\TextStyle;

/**
 * 命令流的保守外接框与自足判定。
 *
 * ★ 外接框是光栅缓存位图的范围：宁大勿小（描边 / 阴影 / 文本墨迹 / 变换都要计入）；
 *   只验"正好等于矩形"会奖励"漏掉外扩"的写法（那会裁掉墨）。
 * ★ 自足判定是缓存正确性的前提：含活层引用或背景采样的流按内容身份缓存会冻结画面。
 */
final class DisplayListBoundsTest extends SmokeTestCase
{
    private static function list(): array
    {
        $list = new DisplayList();

        return [$list, new RecordingCanvas($list)];
    }

    public function testEmptyListHasNoBounds(): void
    {
        $list = new DisplayList();
        check('外接框 · 空流返回 null', $list->bounds() === null);
        check('外接框 · 空流自足', $list->isSelfContained());
        $this->flushChecks();
    }

    public function testRectStrokeTranslateAndTransform(): void
    {
        [$list, $rec] = self::list();
        $rec->drawRect(new Rect(10.0, 20.0, 30.0, 40.0), Paint::fill(Color::black()));
        $b = $list->bounds();
        check(
            '外接框 · 矩形原样',
            $b !== null && $b->left === 10.0 && $b->top === 20.0 && $b->right() === 40.0 && $b->bottom() === 60.0,
            $b === null ? 'null' : \sprintf('%g,%g..%g,%g', $b->left, $b->top, $b->right(), $b->bottom()),
        );

        [$strokeList, $strokeRec] = self::list();
        $strokeRec->drawRect(new Rect(10.0, 20.0, 30.0, 40.0), Paint::stroke(Color::black(), 4.0));
        $sb = $strokeList->bounds();
        check(
            '外接框 · 描边按半宽外扩（4 → 各边 2）',
            $sb !== null && $sb->left === 8.0 && $sb->top === 18.0 && $sb->right() === 42.0 && $sb->bottom() === 62.0,
            $sb === null ? 'null' : \sprintf('%g,%g..%g,%g', $sb->left, $sb->top, $sb->right(), $sb->bottom()),
        );

        [$transList, $transRec] = self::list();
        $transRec->save();
        $transRec->translate(5.0, 7.0);
        $transRec->drawRect(new Rect(0.0, 0.0, 10.0, 10.0), Paint::fill(Color::black()));
        $transRec->restore();
        $transRec->drawRect(new Rect(100.0, 100.0, 5.0, 5.0), Paint::fill(Color::black()));
        $tb = $transList->bounds();
        check(
            '外接框 · 平移只作用于 save 块内，restore 后回原坐标（并集 5,7..105,105）',
            $tb !== null && $tb->left === 5.0 && $tb->top === 7.0 && $tb->right() === 105.0 && $tb->bottom() === 105.0,
            $tb === null ? 'null' : \sprintf('%g,%g..%g,%g', $tb->left, $tb->top, $tb->right(), $tb->bottom()),
        );

        [$scaleList, $scaleRec] = self::list();
        $scaleRec->save();
        $scaleRec->transform(Matrix2D::scaling(2.0, 3.0));
        $scaleRec->drawRect(new Rect(0.0, 0.0, 10.0, 10.0), Paint::fill(Color::black()));
        $scaleRec->restore();
        $scb = $scaleList->bounds();
        check(
            '外接框 · 缩放矩阵计入（10×10 → 20×30）',
            $scb !== null && $scb->left === 0.0 && $scb->top === 0.0 && $scb->right() === 20.0 && $scb->bottom() === 30.0,
            $scb === null ? 'null' : \sprintf('%g,%g..%g,%g', $scb->left, $scb->top, $scb->right(), $scb->bottom()),
        );

        $this->flushChecks();
    }

    public function testParagraphAndPathBoundsAreConservative(): void
    {
        $metrics = new DeterministicMetricsProvider(
            DeterministicFontManager::standard()->collection(),
            new DeterministicShaper(),
        );
        $paragraph = $metrics->layout('Hi', TextStyle::of(20.0), 1000.0);
        [$list, $rec] = self::list();
        $rec->drawParagraph($paragraph, Paint::fill(Color::black()), 10.0, 12.0);
        $b = $list->bounds();
        check(
            '外接框 · 段落含墨迹余量（左/上不晚于原点、右/下不早于排版盒）',
            $b !== null
                && $b->left < 10.0 && $b->top < 12.0
                && $b->right() > 10.0 + $paragraph->width
                && $b->bottom() > 12.0 + $paragraph->height,
            $b === null ? 'null' : \sprintf('%g,%g..%g,%g', $b->left, $b->top, $b->right(), $b->bottom()),
        );

        $path = Path::create();
        $path->moveTo(2.0, 3.0);
        $path->lineTo(20.0, 10.0);
        $path->cubicTo(30.0, 40.0, -5.0, 8.0, 12.0, 6.0);
        $path->close();
        [$plist, $prec] = self::list();
        $prec->drawPath($path, Paint::fill(Color::black()));
        $pb = $plist->bounds();
        check(
            '外接框 · 路径取控制点包围盒（含负坐标控制点，CLOSE 的 0 不污染）',
            $pb !== null && $pb->left === -5.0 && $pb->top === 3.0 && $pb->right() === 30.0 && $pb->bottom() === 40.0,
            $pb === null ? 'null' : \sprintf('%g,%g..%g,%g', $pb->left, $pb->top, $pb->right(), $pb->bottom()),
        );

        $this->flushChecks();
    }

    public function testNestedListAndLayerBounds(): void
    {
        $child = new DisplayList();
        $crec = new RecordingCanvas($child);
        $crec->drawRect(new Rect(0.0, 0.0, 10.0, 10.0), Paint::fill(Color::black()));

        [$parent, $prec] = self::list();
        $prec->save();
        $prec->translate(5.0, 5.0);
        $prec->drawPicture($child);
        $prec->restore();
        $b = $parent->bounds();
        check(
            '外接框 · 嵌套子流按当前平移展开（0..10 → 5..15）',
            $b !== null && $b->left === 5.0 && $b->top === 5.0 && $b->right() === 15.0 && $b->bottom() === 15.0,
            $b === null ? 'null' : \sprintf('%g,%g..%g,%g', $b->left, $b->top, $b->right(), $b->bottom()),
        );

        $pic = new PictureLayer($child);
        $op = new OpacityLayer($pic, 0.5);
        $tr = new TransformLayer($op, 3.0, 4.0, null, 5.0, 6.0);
        $tb = $tr->bounds();
        check(
            '外接框 · TransformLayer 把偏移与合成平移计入（+8, +10）',
            $tb !== null && $tb->left === 8.0 && $tb->top === 10.0 && $tb->right() === 18.0 && $tb->bottom() === 20.0,
            $tb === null ? 'null' : \sprintf('%g,%g..%g,%g', $tb->left, $tb->top, $tb->right(), $tb->bottom()),
        );

        $trMatrix = new TransformLayer($op, 3.0, 4.0, new Matrix2D(2.0, 0.0, 0.0, 1.0, 100.0, 0.0), 5.0, 6.0);
        $mb = $trMatrix->bounds();
        check(
            '外接框 · TransformLayer 与 replay 同序（offset → matrix → 合成平移）',
            $mb !== null && $mb->left === 111.0 && $mb->top === 10.0 && $mb->right() === 131.0 && $mb->bottom() === 20.0,
            $mb === null ? 'null' : \sprintf('%g,%g..%g,%g', $mb->left, $mb->top, $mb->right(), $mb->bottom()),
        );

        $clip = new ClipRectLayer($tr, new Rect(0.0, 0.0, 12.0, 14.0));        $cb = $clip->bounds();
        check(
            '外接框 · ClipRectLayer 与裁剪矩形求交（8,10..12,14）',
            $cb !== null && $cb->left === 8.0 && $cb->top === 10.0 && $cb->right() === 12.0 && $cb->bottom() === 14.0,
            $cb === null ? 'null' : \sprintf('%g,%g..%g,%g', $cb->left, $cb->top, $cb->right(), $cb->bottom()),
        );

        $group = new GroupLayer([$pic, new TransformLayer($pic, 20.0, 0.0)]);
        $gb = $group->bounds();
        check(
            '外接框 · GroupLayer 取子层并集（0..30）',
            $gb !== null && $gb->left === 0.0 && $gb->top === 0.0 && $gb->right() === 30.0 && $gb->bottom() === 10.0,
            $gb === null ? 'null' : \sprintf('%g,%g..%g,%g', $gb->left, $gb->top, $gb->right(), $gb->bottom()),
        );

        $zero = new OpacityLayer($pic, 0.0);
        check('外接框 · 透明度为 0 的层定不了界（null）', $zero->bounds() === null);

        $this->flushChecks();
    }

    public function testDrawLayerBoundsAndUnknownLayerMakesListUnbounded(): void
    {
        $inner = new DisplayList();
        $irec = new RecordingCanvas($inner);
        $irec->drawRect(new Rect(0.0, 0.0, 10.0, 10.0), Paint::fill(Color::black()));
        $layer = new PictureLayer($inner);

        $outer = new DisplayList();
        $outer->record(DisplayList::OP_DRAW_LAYER, $layer);
        $b = $outer->bounds();
        check(
            '外接框 · OP_DRAW_LAYER 取层外接框',
            $b !== null && $b->right() === 10.0 && $b->bottom() === 10.0,
            $b === null ? 'null' : \sprintf('%g,%g..%g,%g', $b->left, $b->top, $b->right(), $b->bottom()),
        );

        $unknown = new DisplayList();
        $unknown->record(DisplayList::OP_DRAW_LAYER, new OpacityLayer($layer, 0.0));
        check('外接框 · 含定不了界的引用层 ⇒ 整张返回 null（保守不可定界）', $unknown->bounds() === null);

        $this->flushChecks();
    }

    public function testSelfContainedRejectsLiveLayerAndBackdropSampling(): void
    {
        [$plain, $plainRec] = self::list();
        $plainRec->drawRect(new Rect(0.0, 0.0, 5.0, 5.0), Paint::fill(Color::black()));
        check('自足 · 纯绘制命令流自足', $plain->isSelfContained());

        [$backdrop, $backdropRec] = self::list();
        $backdropRec->blurBackdrop(4.0, new Rect(0.0, 0.0, 10.0, 10.0));
        check('自足 · 含背景模糊采样不自足', !$backdrop->isSelfContained());

        $pic = new PictureLayer($plain);
        $withLayer = new DisplayList();
        $withLayer->record(DisplayList::OP_DRAW_LAYER, new OpacityLayer($pic, 0.5));
        check('自足 · 含活层引用不自足', !$withLayer->isSelfContained());

        $parent = new DisplayList();
        $prec = new RecordingCanvas($parent);
        $prec->drawPicture($withLayer);
        check('自足 · 嵌套子流里的活层引用同样传染（不自足）', !$parent->isSelfContained());

        $this->flushChecks();
    }

    public function testBoundsMemoInvalidatedOnRecord(): void
    {
        [$list, $rec] = self::list();
        $rec->drawRect(new Rect(0.0, 0.0, 10.0, 10.0), Paint::fill(Color::black()));
        $first = $list->bounds();
        $rec->drawRect(new Rect(50.0, 50.0, 10.0, 10.0), Paint::fill(Color::black()));
        $second = $list->bounds();
        check(
            '外接框 · 追加命令后记忆失效（并集扩到 60）',
            $first !== null && $second !== null && $first->right() === 10.0 && $second->right() === 60.0,
            $second === null ? 'null' : 'right=' . $second->right(),
        );

        $this->flushChecks();
    }

    public function testBackdropRectsCarrySamplingHaloAndTransform(): void
    {
        [$plain] = self::list();
        check('背景模糊矩形 · 无模糊的空列表', $plain->backdropRects() === []);

        $list = new DisplayList();
        $list->record(DisplayList::OP_SAVE);
        $list->record(DisplayList::OP_TRANSLATE, 10.0, 20.0);
        $list->record(DisplayList::OP_BLUR_BACKDROP, 4.0, new Rect(0.0, 0.0, 80.0, 60.0));
        $list->record(DisplayList::OP_RESTORE);
        $rects = $list->backdropRects();
        // pad = 3σ+1 = 13；再叠加 translate(10,20) ⇒ (-3,7)..(103,93)
        check(
            '背景模糊矩形 · 含 3σ+1 采样光晕与平移变换',
            $rects !== null && \count($rects) === 1
                && $rects[0]->left === -3.0 && $rects[0]->top === 7.0
                && $rects[0]->right() === 103.0 && $rects[0]->bottom() === 93.0,
            $rects === null ? 'null' : \sprintf('%g,%g..%g,%g', $rects[0]->left, $rects[0]->top, $rects[0]->right(), $rects[0]->bottom()),
        );

        $nested = new DisplayList();
        $nested->record(DisplayList::OP_BLUR_BACKDROP, 0.0, new Rect(0.0, 0.0, 20.0, 20.0));
        $parent = new DisplayList();
        $parent->record(DisplayList::OP_SAVE);
        $parent->record(DisplayList::OP_TRANSLATE, 5.0, 0.0);
        $parent->record(DisplayList::OP_DRAW_LIST, $nested);
        $parent->record(DisplayList::OP_RESTORE);
        $pr = $parent->backdropRects();
        check(
            '背景模糊矩形 · 嵌套子流按父变换折算',
            $pr !== null && \count($pr) === 1 && $pr[0]->left === 4.0 && $pr[0]->right() === 26.0,
            $pr === null ? 'null' : \sprintf('%g..%g', $pr[0]->left, $pr[0]->right()),
        );

        // 与模糊无关的活层（合成位移 / 裁剪）不参与定界：跳过，不把整帧拖下水
        $unrelated = new DisplayList();
        $unrelated->record(DisplayList::OP_DRAW_LAYER, new PictureLayer(new DisplayList()));
        $unrelated->record(
            DisplayList::OP_DRAW_LAYER,
            new TransformLayer(
                new ClipRectLayer(new PictureLayer(new DisplayList()), new Rect(0.0, 0.0, 10.0, 10.0)),
                5.0,
                0.0,
            ),
        );
        $unrelated->record(DisplayList::OP_BLUR_BACKDROP, 0.0, new Rect(0.0, 0.0, 20.0, 20.0));
        $ur = $unrelated->backdropRects();
        check(
            '背景模糊矩形 · 无关活层跳过（不因兄弟层退整帧）',
            $ur !== null && \count($ur) === 1 && $ur[0]->left === -1.0 && $ur[0]->right() === 21.0,
            $ur === null ? 'null' : (string) \count($ur),
        );

        // 含模糊的 PictureLayer 可展开（带层自身变换）
        $inner = new DisplayList();
        $inner->record(DisplayList::OP_BLUR_BACKDROP, 0.0, new Rect(0.0, 0.0, 20.0, 20.0));
        $withLayer = new DisplayList();
        $withLayer->record(DisplayList::OP_DRAW_LAYER, new TransformLayer(new PictureLayer($inner), 10.0, 0.0));
        $lr = $withLayer->backdropRects();
        check(
            '背景模糊矩形 · 含模糊的图层按变换折算展开',
            $lr !== null && \count($lr) === 1 && $lr[0]->left === 9.0 && $lr[0]->right() === 31.0,
            $lr === null ? 'null' : \sprintf('%g..%g', $lr[0]->left, $lr[0]->right()),
        );

        // 自定义层：含模糊但无法静态展开 ⇒ null（整帧）
        $live = new DisplayList();
        $live->record(DisplayList::OP_DRAW_LAYER, new BlurOnlyLayer());
        check('背景模糊矩形 · 无法展开的自定义层退回整帧', $live->backdropRects() === null);

        $this->flushChecks();
    }
}

/** @internal 测试替身：含背景模糊但无法静态展开的自定义层 */
final class BlurOnlyLayer extends Layer
{
    public function replay(Canvas $canvas): void
    {
    }

    public function containsOp(int $op, int $depth = 0): bool
    {
        return $op === DisplayList::OP_BLUR_BACKDROP;
    }
}
