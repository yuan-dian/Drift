<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Table;

use Drift\App\Frame;
use Drift\Core\Pipeline;
use Drift\Dev\Preview\SvgSurface;
use Drift\Dev\Smoke\App\TableScrollApplication;
use Drift\Dev\Smoke\Frame\SurfaceProbe;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Input\KeyChord;
use Drift\Input\KeyEvent;
use Drift\Rendering\ColorToken;
use Drift\Theme\ThemeData;
use Drift\Widget\Table\TableSelection;

/**
 * 交互只改绘制：悬停 / 光标移动不重建、不重排、不换 `RenderTable` 盒。
 *
 * ★ 画面等价 ⇒ 只能靠计数器：谁把 `TableChrome` 的直推改回 `setState()`，
 *   重建/重排/盒身份三条断言都会红。
 */
final class PaintPathTest extends SmokeTestCase
{
    public function testHoverRowRepaintsWithoutRebuildOrLayout(): void
    {
        $surface = new SvgSurface();
        $surface->resize(320, 240, 1.0);
        $el = Fixtures::selectable(TableSelection::none(), null, new SelectionSink())->createElement();
        $el->mount(null, smokeContext());
        $frame = new Frame($surface);
        $tight = BoxConstraints::tight(new Size(Fixtures::VIEW_W, Fixtures::VIEW_H));
        $frame->run($el, $tight, 0.0);
        $frame->run($el, $tight, 16.0);

        $box = Fixtures::boxOf($el);
        $handler = Fixtures::rowElsOf($el)[1]->widget()->interaction()->hoverHandler;
        check('Table 前置：交互行挂了 hover 回调', $handler !== null);
        if ($handler === null) {
            $this->flushChecks();

            return;
        }

        $rebuilds = Pipeline::current()->rebuiltCount();
        $layouts = Pipeline::current()->layoutCount();
        $paints = Pipeline::current()->paintRunCount();
        $handler(true);
        $frame->run($el, $tight, 32.0);

        check(
            'Table · 悬停进入 ⇒ 重建 0 / 重排 0 / 重绘 1（只改盒上的行底色）',
            Pipeline::current()->rebuiltCount() === $rebuilds
                && Pipeline::current()->layoutCount() === $layouts
                && Pipeline::current()->paintRunCount() === $paints + 1,
            \sprintf(
                'rebuild=%d layout=%d paint=%d',
                Pipeline::current()->rebuiltCount() - $rebuilds,
                Pipeline::current()->layoutCount() - $layouts,
                Pipeline::current()->paintRunCount() - $paints,
            ),
        );
        check('Table · 悬停进入 ⇒ 不换 RenderTable 盒', Fixtures::boxOf($el) === $box);

        $hoverInk = ThemeData::light()->color(ColorToken::Hover);
        $px = Fixtures::rasterOf(Fixtures::boxOf($el), 320, 240)->pixelAt(305, 92);
        check(
            'Table · 悬停行真的画出来了（第 1 行是 Hover 底色，压过斑马）',
            $px->equals($hoverInk),
            \sprintf('rgb(%d,%d,%d)', $px->r, $px->g, $px->b),
        );

        $rebuilds = Pipeline::current()->rebuiltCount();
        $layouts = Pipeline::current()->layoutCount();
        $paints = Pipeline::current()->paintRunCount();
        $handler(false);
        $frame->run($el, $tight, 48.0);

        check(
            'Table · 悬停离开 ⇒ 重建 0 / 重排 0 / 重绘 1（第 1 行回落到斑马）',
            Pipeline::current()->rebuiltCount() === $rebuilds
                && Pipeline::current()->layoutCount() === $layouts
                && Pipeline::current()->paintRunCount() === $paints + 1
                && Fixtures::rasterOf(Fixtures::boxOf($el), 320, 240)->pixelAt(305, 92)
                    ->equals(ThemeData::light()->color(ColorToken::Pane)),
            \sprintf(
                'rebuild=%d layout=%d paint=%d',
                Pipeline::current()->rebuiltCount() - $rebuilds,
                Pipeline::current()->layoutCount() - $layouts,
                Pipeline::current()->paintRunCount() - $paints,
            ),
        );

        $this->flushChecks();
    }

    public function testCursorMoveRepaintsWithoutRebuildOrLayout(): void
    {
        $tight = BoxConstraints::tight(new Size(Fixtures::VIEW_W, Fixtures::VIEW_H));
        $app = new TableScrollApplication();
        $app->attach(new SurfaceProbe(), $tight);
        $app->focus()?->focusNext();
        $app->frame(16.0, $tight);

        $root = $app->root();
        $box = Fixtures::boxOf($root);
        $state = Fixtures::stateOf($root);

        $rebuilds = Pipeline::current()->rebuiltCount();
        $layouts = Pipeline::current()->layoutCount();
        $paints = Pipeline::current()->paintRunCount();
        $app->focus()?->dispatchKey(KeyEvent::down(KeyChord::down()));
        $app->frame(17.0, $tight);

        check(
            'Table · 光标下移 ⇒ 重建 0 / 重排 0 / 重绘 1，且不换盒',
            Pipeline::current()->rebuiltCount() === $rebuilds
                && Pipeline::current()->layoutCount() === $layouts
                && Pipeline::current()->paintRunCount() === $paints + 1
                && Fixtures::boxOf($root) === $box
                && $state?->focusedCell() === ['row' => 1, 'col' => 0]
                && $box?->focusRect()?->top === 40.0,
            \sprintf(
                'rebuild=%d layout=%d paint=%d top=%s',
                Pipeline::current()->rebuiltCount() - $rebuilds,
                Pipeline::current()->layoutCount() - $layouts,
                Pipeline::current()->paintRunCount() - $paints,
                $box?->focusRect() === null ? 'null' : (string) $box->focusRect()->top,
            ),
        );

        $this->flushChecks();
    }

    public function testBoxReusedWhenGeometryUnchangedAndReplacedOnWindowShift(): void
    {
        $root = Fixtures::mount(Fixtures::build(10000));
        $box = Fixtures::boxOf($root);

        Fixtures::pump($root);
        check(
            'Table · 几何不变的重建 ⇒ 复用 RenderTable 盒（不白丢重排边界与层缓存）',
            Fixtures::boxOf($root) === $box && $box !== null,
        );

        Fixtures::stateOf($root)?->scrollBy(400.0);
        Fixtures::pump($root);
        check(
            'Table · 滚出缓冲带（窗口起点变了）⇒ 换新盒重排',
            Fixtures::boxOf($root) !== $box && Fixtures::boxOf($root) !== null,
        );

        $this->flushChecks();
    }
}
