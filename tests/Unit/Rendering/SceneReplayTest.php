<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Rendering;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\DamageRegion;
use Drift\Geometry\Rect;
use Drift\Geometry\Scale;
use Drift\Rendering\Color;
use Drift\Rendering\DisplayList;
use Drift\Rendering\Paint;
use Drift\Rendering\RasterCanvas;
use Drift\Rendering\RecordingCanvas;
use Drift\Rendering\Scene;

/**
 * Scene 重放：整帧直接回放，局部帧按损伤矩形裁剪重放。
 *
 * ★ 判据是"损伤外保持旧像素、损伤内变新像素"两侧同时成立：
 *   只验损伤内会奖励"永远整帧重放"；只验损伤外会奖励"什么都不画"。
 */
final class SceneReplayTest extends SmokeTestCase
{
    public function testPartialReplayOnlyTouchesDamage(): void
    {
        $list = $this->twoRectList();

        $fresh = $this->canvas(Color::white());
        $list->replay($fresh);
        check('Scene · 整帧回放两矩形都出现', $this->isRed($fresh->pixelAt(5, 5)) && $this->isBlue($fresh->pixelAt(45, 45)));

        $partial = $this->canvas(Color::fromRgb(0, 200, 0));
        $scene = new Scene($list, DamageRegion::of(new Rect(0.0, 0.0, 20.0, 20.0)));
        $scene->replay($partial);

        check('Scene · 损伤内画上新像素（红块）', $this->isRed($partial->pixelAt(5, 5)), $this->fmt($partial->pixelAt(5, 5)));
        check('Scene · 损伤外保留旧像素（蓝块位置仍是绿）', $this->isGreen($partial->pixelAt(45, 45)), $this->fmt($partial->pixelAt(45, 45)));
        check('Scene · 空白损伤外也保持旧像素', $this->isGreen($partial->pixelAt(70, 70)), $this->fmt($partial->pixelAt(70, 70)));
    }

    public function testFullAndClipDisabledReplayWholeList(): void
    {
        $list = $this->twoRectList();

        $full = $this->canvas(Color::fromRgb(0, 200, 0));
        (new Scene($list, DamageRegion::full()))->replay($full);
        check(
            'Scene · 整帧损伤重放全部命令',
            $this->isRed($full->pixelAt(5, 5)) && $this->isBlue($full->pixelAt(45, 45)),
        );

        $noClip = $this->canvas(Color::fromRgb(0, 200, 0));
        (new Scene($list, DamageRegion::of(new Rect(0.0, 0.0, 20.0, 20.0))))->replay($noClip, false);
        check(
            'Scene · clipToDamage=false 时忽略损伤裁剪',
            $this->isRed($noClip->pixelAt(5, 5)) && $this->isBlue($noClip->pixelAt(45, 45)),
        );
    }

    public function testEmptySceneReportsEmpty(): void
    {
        $scene = new Scene(new DisplayList(), DamageRegion::empty());
        check('Scene · 空命令流 isEmpty', $scene->isEmpty());
        check('Scene · 非空命令流不 isEmpty', !(new Scene($this->twoRectList(), DamageRegion::empty()))->isEmpty());
    }

    public function testContainsOpFindsNestedOp(): void
    {
        $child = new DisplayList();
        $childRec = new RecordingCanvas($child);
        $childRec->drawRect(new Rect(0.0, 0.0, 4.0, 4.0), Paint::fill(Color::fromRgb(1, 2, 3)));
        $childRec->blurBackdrop(4.0, new Rect(0.0, 0.0, 4.0, 4.0));

        $parent = new DisplayList();
        $parent->record(DisplayList::OP_SAVE);
        $parent->record(DisplayList::OP_DRAW_LIST, $child);
        $parent->record(DisplayList::OP_RESTORE);

        check('DisplayList · containsOp 命中嵌套子流里的 op', $parent->containsOp(DisplayList::OP_BLUR_BACKDROP));
        check('DisplayList · containsOp 不误报未出现的 op', !$parent->containsOp(DisplayList::OP_DRAW_ELLIPSE));
        check('DisplayList · 顶层 op 直接命中', $parent->containsOp(DisplayList::OP_SAVE));
    }

    private function twoRectList(): DisplayList
    {
        $list = new DisplayList();
        $rec = new RecordingCanvas($list);
        $rec->drawRect(new Rect(0.0, 0.0, 20.0, 20.0), Paint::fill(Color::fromRgb(255, 0, 0)));
        $rec->drawRect(new Rect(40.0, 40.0, 20.0, 20.0), Paint::fill(Color::fromRgb(0, 0, 255)));

        return $list;
    }

    private function canvas(Color $bg): RasterCanvas
    {
        return new RasterCanvas(80, 80, $bg, Scale::of(1.0));
    }

    private function isRed(Color $c): bool
    {
        return $c->r === 255 && $c->g === 0 && $c->b === 0;
    }

    private function isBlue(Color $c): bool
    {
        return $c->r === 0 && $c->g === 0 && $c->b === 255;
    }

    private function isGreen(Color $c): bool
    {
        return $c->r === 0 && $c->g === 200 && $c->b === 0;
    }

    private function fmt(Color $c): string
    {
        return \sprintf('%d,%d,%d,%d', $c->r, $c->g, $c->b, $c->a);
    }
}
