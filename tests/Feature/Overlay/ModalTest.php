<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Overlay;

use Drift\Dev\Preview\SvgSurface;
use Drift\Dev\Smoke\App\ModalApplication;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Scale;
use Drift\Geometry\Size;
use Drift\Input\KeyChord;
use Drift\Input\KeyEvent;
use Drift\Input\PointerEvent;
use Drift\Layout\RenderBox;
use Drift\Layout\RenderModalHost;
use Drift\Layout\RenderPopupPanel;
use Drift\Layout\RenderProxy;
use Drift\Rendering\Color;
use Drift\Rendering\RasterCanvas;
use Drift\Widget\Button;
use Drift\Widget\Element;
use Drift\Widget\IconButton;
use Drift\Widget\Modal;
use Drift\Widget\PopupPanel;
use Drift\Widget\Text;

/**
 * 模态：复用浮层槽位 + 紧约束盖满 + 遮罩自绘 + 拒绝 ≠ 放行。
 *
 * ★ 客户区取 480×360（不是 320）：`Modal` 默认 minWidth=320，320 宽的客户区会让
 *   面板几乎盖满 ⇒ 遮罩区只剩投影留白，"四角都是遮罩"这条判据就废了。
 * ★ `dismissible=false` 的判据必须成对（"不关" + "被吞"）：只验"不关"的话
 *   放行给下面的按钮也照样绿。
 * ★ 点面板内按钮 ⇒ 命令分发但模态**不自己关**（关不关归应用）—— 这是 §A.3.7 的裁决，
 *   不是实现细节。
 */
final class ModalTest extends SmokeTestCase
{
    private const SIZE = [480.0, 360.0];

    private static function boot(?ModalApplication &$app = null): array
    {
        [$w, $h] = self::SIZE;
        $surface = new SvgSurface();
        $surface->resize((int) $w, (int) $h, 1.0);
        $tight = BoxConstraints::tight(new Size($w, $h));
        $app = new ModalApplication();
        $app->attach($surface, $tight);

        return [$app, $surface, $tight];
    }

    /** 沿盒树找第一个 PopupPanel（模态不自造 chrome，形体复用菜单那套） */
    private static function findPanel(?RenderBox $node): ?RenderPopupPanel
    {
        if ($node === null) {
            return null;
        }
        if ($node instanceof RenderPopupPanel) {
            return $node;
        }
        foreach (childBoxes($node) as $child) {
            $hit = self::findPanel($child);
            if ($hit !== null) {
                return $hit;
            }
        }

        return null;
    }

    public function testOpensAndCoversClientArea(): void
    {
        [$app, , $tight] = self::boot();
        check(
            '模态 · attach 后默认没开（槽位与菜单共用，两个开关各自诚实）',
            !$app->isModalOpen() && $app->modal() === null && !$app->isMenuOpen(),
        );

        $app->openConfirm();
        $app->frame(16.0, $tight);
        check(
            '模态 · showModal ⇒ 打开（浮层槽位被占，但 isMenuOpen() 仍为假）',
            $app->isModalOpen() && $app->overlays()->top()?->element !== null && !$app->isMenuOpen(),
        );

        // 根是默认错误边界（A46），遮罩宿主在其子树里。
        $box = $app->overlays()->top()?->element?->childAt(0)?->effectiveBox();
        check('模态 · 浮层盒是 RenderModalHost（遮罩 + 盖满住同一个盒）', $box instanceof RenderModalHost);
        check(
            '模态 · 紧约束盖满客户区（不是自尺寸 —— 盖不满就"后面还能点"）',
            $box?->size() !== null
                && abs($box->size()->width - 480.0) < 0.01
                && abs($box->size()->height - 360.0) < 0.01,
            sprintf('实际 %.6g × %.6g', $box?->size()?->width ?? -1.0, $box?->size()?->height ?? -1.0),
        );
        $top = $app->overlays()->top();
        check('模态 · 原点归零（模态不钉锚点）', $top !== null && $top->x === 0.0 && $top->y === 0.0);
    }

    public function testPanelIsCenteredPopupPanel(): void
    {
        [$app, , $tight] = self::boot();
        $app->openConfirm();
        $app->frame(16.0, $tight);

        $hostBox = $app->overlays()->top()?->element?->effectiveBox();
        $panel = self::findPanel($hostBox);
        check('模态 · 面板是 PopupPanel（形体复用，模态不自造一套 chrome）', $panel instanceof RenderPopupPanel);

        $rect = $panel?->panelRect();
        [$px, $py] = $panel instanceof RenderBox ? boxOrigin($panel) : [0.0, 0.0];
        $cx = $px + ($rect?->left ?? 0.0) + ($rect?->width ?? 0.0) / 2.0;
        $cy = $py + ($rect?->top ?? 0.0) + ($rect?->height ?? 0.0) / 2.0;
        check(
            '模态 · 面板居中（Center 组合出来的，不是盒里写死的偏移）',
            abs($cx - 240.0) < 1.0 && abs($cy - 180.0) < 1.0,
            sprintf('面板中心 (%.6g, %.6g)，客户区中心 (240, 180)', $cx, $cy),
        );
    }

    public function testBarrierIsTranslucentAndBelowPanel(): void
    {
        [$app, , $tight] = self::boot();
        $app->openConfirm();
        $app->frame(16.0, $tight);

        $hostBox = $app->overlays()->top()?->element?->effectiveBox();
        $panel = self::findPanel($hostBox);
        $rect = $panel?->panelRect();
        [$px, $py] = $panel instanceof RenderBox ? boxOrigin($panel) : [0.0, 0.0];

        $raster = new RasterCanvas(480, 360, Color::white(), Scale::of(1.0));
        $hostBox?->paint($raster);
        $barrier = $raster->pixelAt(2, 2);
        check(
            '模态 · 遮罩半透明混色（白底 × 35% 黑 ⇒ 灰；纯白/纯黑都说明 alpha 没走通）',
            $barrier->r === $barrier->g && $barrier->g === $barrier->b
                && $barrier->r > 120 && $barrier->r < 230,
            sprintf('角落 rgb(%d,%d,%d)', $barrier->r, $barrier->g, $barrier->b),
        );

        $cornersOk = true;
        foreach ([[2, 2], [477, 2], [2, 357], [477, 357]] as $pt) {
            if (!$raster->pixelAt($pt[0], $pt[1])->equals($barrier)) {
                $cornersOk = false;
            }
        }
        check('模态 · 遮罩覆盖四角（盖满是真的盖满，不是画了个中间块）', $cornersOk);

        $panelPx = $raster->pixelAt(
            (int) round($px + ($rect?->left ?? 0.0) + 8.0),
            (int) round($py + ($rect?->top ?? 0.0) + 8.0),
        );
        check(
            '模态 · 面板画在遮罩之上（面板内像素 ≠ 遮罩色）',
            !$panelPx->equals($barrier),
            sprintf('面板内 rgb(%d,%d,%d)', $panelPx->r, $panelPx->g, $panelPx->b),
        );
    }

    public function testDismissibleTrueClosesOnEscAndClearsSlot(): void
    {
        [$app, , $tight] = self::boot();
        $app->openConfirm();
        $app->frame(16.0, $tight);

        $panel = self::findPanel($app->overlays()->top()?->element?->effectiveBox());
        $rect = $panel?->panelRect();
        [$px, $py] = $panel instanceof RenderBox ? boxOrigin($panel) : [0.0, 0.0];

        $app->dispatchInput(PointerEvent::down($px + ($rect?->left ?? 0.0) + 8.0, $py + ($rect?->top ?? 0.0) + 8.0));
        check('模态 · 点面板内 ⇒ 不关（遮罩只挡面板外）', $app->isModalOpen());

        $app->dispatchInput(KeyEvent::down(KeyChord::escape()));
        check('模态 · ESC ⇒ 关（dismissible 默认 true）', !$app->isModalOpen());
        check(
            '模态 · 关后槽位清空 + 模态标记归零（不留脏状态）',
            $app->overlays()->top()?->element === null && $app->modal() === null && !$app->isMenuOpen(),
        );
        $app->closeModal();
        check('模态 · closeModal 幂等（没开再关一次不炸）', !$app->isModalOpen());
    }

    public function testDismissibleFalseSwallowsBothPaths(): void
    {
        [$app, , $tight] = self::boot();
        $app->dismissible = false;
        $app->openConfirm();
        $app->frame(16.0, $tight);
        $app->seen = [];
        check(
            '模态 · dismissible=false 的模态已打开（前置）',
            $app->isModalOpen() && $app->modal()?->isDismissible() === false,
        );

        $app->dispatchInput(KeyEvent::down(KeyChord::escape()));
        check(
            '模态 · dismissible=false ⇒ ESC 不关且被吞（不落到第 ① 环加速键）',
            $app->isModalOpen() && $app->seen === [],
            'open=' . ($app->isModalOpen() ? 'yes' : 'no') . ' seen=' . implode(',', $app->seen),
        );

        $app->dispatchInput(PointerEvent::down(5.0, 5.0));
        check(
            '模态 · dismissible=false ⇒ 点遮罩不关且被吞（拒绝 ≠ 放行给下面的按钮）',
            $app->isModalOpen() && $app->seen === [],
            'open=' . ($app->isModalOpen() ? 'yes' : 'no') . ' seen=' . implode(',', $app->seen),
        );
    }

    public function testClickOnBarrierClosesAndSwallows(): void
    {
        [$app, , $tight] = self::boot();
        $app->openConfirm();
        $app->frame(16.0, $tight);
        $app->seen = [];
        $app->dispatchInput(PointerEvent::down(5.0, 5.0));
        check(
            '模态 · dismissible=true ⇒ 点遮罩关 + 吞掉该次按下（不穿透到下面的按钮）',
            !$app->isModalOpen() && $app->seen === [],
            'open=' . ($app->isModalOpen() ? 'yes' : 'no') . ' seen=' . implode(',', $app->seen),
        );
    }

    public function testConfirmButtonDispatchesButModalStaysOpen(): void
    {
        [$app, , $tight] = self::boot();
        $app->openConfirm();
        $app->frame(16.0, $tight);
        $app->seen = [];

        $el = findElement(
            $app->overlays()->top()?->element,
            fn (Element $e): bool => $e->widget() instanceof Button && $e->widget()->commandName() === 'modal.confirm',
        );
        $box = $el?->effectiveBox();
        [$x, $y] = $box === null ? [0.0, 0.0] : boxOrigin($box);
        $app->dispatchInput(PointerEvent::down(
            $x + ($box?->size()?->width ?? 0.0) / 2.0,
            $y + ($box?->size()?->height ?? 0.0) / 2.0,
        ));
        check(
            '模态 · 点面板内按钮 ⇒ 命令分发，模态**不自己关**（§A.3.7：关不关归应用）',
            $app->seen === ['modal.confirm'] && $app->isModalOpen(),
            'seen=' . implode(',', $app->seen) . ' open=' . ($app->isModalOpen() ? 'yes' : 'no'),
        );
    }

    public function testCloseIconIsInjectedOnlyWhenDismissible(): void
    {
        [$app, , $tight] = self::boot();
        $app->openConfirm();
        $app->frame(16.0, $tight);

        // ① 框架注入了 ⇒ 画；② 按钮真在树上；③ 点它 ⇒ 模态关（端到端，不是"盒在那儿"）
        $modal = $app->modal();
        check(
            '模态 · showModal 注入了 dismiss ⇒ showsCloseIcon() 为真',
            $modal instanceof Modal && $modal->showsCloseIcon(),
        );
        $closeEl = findElement(
            $app->overlays()->top()?->element,
            fn (Element $e): bool => $e->widget() instanceof IconButton && $e->widget()->label() === '关闭',
        );
        check('模态 · 关闭按钮在树上（按可访问名「关闭」）', $closeEl !== null);

        $box = $closeEl?->effectiveBox();
        [$x, $y] = $box === null ? [0.0, 0.0] : boxOrigin($box);
        $app->dispatchInput(PointerEvent::down(
            $x + ($box?->size()?->width ?? 0.0) / 2.0,
            $y + ($box?->size()?->height ?? 0.0) / 2.0,
        ));
        check(
            '模态 · 点关闭按钮 ⇒ 模态关（框架注入的 dismiss 真的接了线）',
            !$app->isModalOpen(),
            'open=' . ($app->isModalOpen() ? 'yes' : 'no'),
        );

        // 反例：`dismissible=false` ⇒ 没有 X（不是"有个点了没反应的 X"）
        $app->dismissible = false;
        $app->openConfirm();
        $app->frame(16.0, $tight);
        check(
            '模态 · dismissible=false ⇒ 不画关闭按钮（与"拒绝用户关闭"同一条语义）',
            $app->modal()?->showsCloseIcon() === false,
        );
    }

    /**
     * 光栅上的主张：面板是**画出来的一块近白大块**，X 是**真的墨**，且只在 dismissible 时出现。
     *
     * ★ 这条替的是已删的真机探针（A141）：它当年在窗口里量"中央近白包围盒 / 右上角墨迹"，
     *   而这两件事在进程内光栅里就有。`showsCloseIcon()` 为真证明不了"画了" —— 按钮
     *   在树上却不落墨（尺寸为零 / 画到盒外 / 被面板盖住）时，只有像素判据会红。
     */
    public function testPanelPaintsAsNearWhiteBlockWithCloseInkOnlyWhenDismissible(): void
    {
        [$app, , $tight] = self::boot();
        $app->openConfirm();
        $app->frame(16.0, $tight);

        // 两个独立来源必须对上：光栅里的白块 vs 布局算出来的面板矩形。
        // 写死尺寸会在主题 / 内容一改就变成"刚好过"，而这条主张要的是"画的就是它"。
        $rect = self::panelRectOf($app);
        $raster = self::rasterOf($app);
        $block = self::nearWhiteBlock($raster);
        $area = $rect === null ? 0.0 : $rect[2] * $rect[3];
        $cover = $block === null || $area <= 0.0 ? 0.0 : $block[4] / $area;
        check(
            '模态 · 面板矩形里几乎全是近白（Surface 真画出来了，不是只在树上）',
            $cover >= 0.85 && $rect !== null && $rect[2] >= 200.0 && $rect[3] >= 80.0,
            $block === null
                ? '一个近白像素都没有（面板没画 / 底色不是 Surface）'
                : sprintf(
                    '近白 %d px / 面板 %.0f×%.0f = %.1f%%',
                    $block[4],
                    $rect[2] ?? 0.0,
                    $rect[3] ?? 0.0,
                    $cover * 100.0,
                ),
        );
        if ($block === null || $rect === null) {
            return; // 没有面板 ⇒ 下面「右上角有没有墨」无从谈起
        }

        $cx = ($block[0] + $block[2]) / 2.0;
        $cy = ($block[1] + $block[3]) / 2.0;
        $ex = $rect[0] + $rect[2] / 2.0;
        $ey = $rect[1] + $rect[3] / 2.0;
        check(
            '模态 · 白块就是布局算的那块面板（位置对得上，没画到别处）',
            abs($cx - $ex) <= 6.0 && abs($cy - $ey) <= 6.0,
            sprintf('光栅 bbox 中心 (%.1f, %.1f)，panelRect 中心 (%.1f, %.1f)', $cx, $cy, $ex, $ey),
        );

        // X 的命中盒贴在面板右上角
        $ink = self::closeInk($raster, $rect);
        check(
            '模态 · 面板右上角有 X 墨迹（关闭按钮真的落墨了）',
            $ink >= 12,
            sprintf('右上角色块墨迹 %d px', $ink),
        );

        // 反例：同一个右上角色块，`dismissible=false` 时必须是空的
        $app->closeModal();
        $app->dismissible = false;
        $app->openConfirm();
        $app->frame(16.0, $tight);

        $stubRect = self::panelRectOf($app);
        if ($stubRect === null) {
            check('反例 · dismissible=false 也有面板（前置）', false, '找不到面板盒');
            return;
        }
        $inkStub = self::closeInk(self::rasterOf($app), $stubRect);
        check(
            '反例 · dismissible=false ⇒ 右上角没有墨（画个点了没反应的 X 比没有更糟）',
            $inkStub < 12,
            sprintf('右上角色块墨迹 %d px（dismissible 时有 %d px）', $inkStub, $ink),
        );
    }

    /**
     * 面板右上角 X 的墨迹像素数（`IconButton` 命中盒约 32×32，距右边 6、距上边 6）。
     *
     * @param array{0: float, 1: float, 2: float, 3: float} $rect
     */
    private static function closeInk(RasterCanvas $raster, array $rect): int
    {
        $right = (int) ($rect[0] + $rect[2]);
        $top = (int) $rect[1];

        return self::darkInkIn($raster, $right - 44, $top + 6, $right - 6, $top + 44);
    }

    /**
     * 面板矩形在**客户区坐标**下的 `[x, y, w, h]`（布局侧，`null` = 没有面板盒）。
     *
     * @return array{0: float, 1: float, 2: float, 3: float}|null
     */
    private static function panelRectOf(ModalApplication $app): ?array
    {
        $panel = self::findPanel($app->overlays()->top()?->element?->effectiveBox());
        $rect = $panel?->panelRect();
        if (!$panel instanceof RenderBox || $rect === null) {
            return null;
        }
        [$x, $y] = boxOrigin($panel);

        return [$x + $rect->left, $y + $rect->top, $rect->width, $rect->height];
    }

    /** 把遮罩 + 面板画进一张白底光栅（判"画出来什么"，不判"树里有什么"） */
    private static function rasterOf(ModalApplication $app): RasterCanvas
    {
        $raster = new RasterCanvas(480, 360, Color::white(), Scale::of(1.0));
        $app->overlays()->top()?->element?->effectiveBox()?->paint($raster);

        return $raster;
    }

    /**
     * 近白包围盒（Surface 面板）。遮罩混出来是灰、页面底色不到 248 ⇒ 只有面板算。
     *
     * @return array{0: int, 1: int, 2: int, 3: int, 4: int}|null `[x0, y0, x1, y1, 像素数]`
     */
    private static function nearWhiteBlock(RasterCanvas $raster): ?array
    {
        $x0 = 480;
        $y0 = 360;
        $x1 = -1;
        $y1 = -1;
        $n = 0;
        for ($y = 0; $y < 360; $y++) {
            for ($x = 0; $x < 480; $x++) {
                $c = $raster->pixelAt($x, $y);
                if ($c->r >= 248 && $c->g >= 248 && $c->b >= 248) {
                    $n++;
                    $x0 = min($x0, $x);
                    $y0 = min($y0, $y);
                    $x1 = max($x1, $x);
                    $y1 = max($y1, $y);
                }
            }
        }

        return $n === 0 ? null : [$x0, $y0, $x1, $y1, $n];
    }

    /** 区域内的深墨像素数（图标 / 文字；门槛与真机探针同口径） */
    private static function darkInkIn(RasterCanvas $raster, int $x0, int $y0, int $x1, int $y1): int
    {
        $n = 0;
        for ($y = max(0, $y0); $y <= min(359, $y1); $y++) {
            for ($x = max(0, $x0); $x <= min(479, $x1); $x++) {
                $c = $raster->pixelAt($x, $y);
                if (intdiv($c->r + $c->g + $c->b, 3) < 150) {
                    $n++;
                }
            }
        }

        return $n;
    }

    public function testModalStacksAboveMenuInsteadOfClearingIt(): void
    {
        [$app, , $tight] = self::boot();
        // ★ W3 行为变化（`01` §8）：旧语义"同一槽位 ⇒ 打开模态先清菜单"是槽位的产物，
        //   不是需求：在下拉里点「新建分类…」弹出对话框，关掉后下拉应该还在。
        $app->showMenu(PopupPanel::make(Text::make('菜单项')));
        check('模态 · 前置：菜单开着', $app->isMenuOpen() && !$app->isModalOpen());

        $app->openConfirm();
        check(
            '模态 · 模态盖在菜单之上（不再清菜单 —— `01` §8 的行为变化）',
            $app->isModalOpen() && $app->isMenuOpen() && $app->overlays()->count() === 2,
            'modal=' . ($app->isModalOpen() ? 'yes' : 'no')
            . ' menu=' . ($app->isMenuOpen() ? 'yes' : 'no')
            . ' depth=' . $app->overlays()->count(),
        );

        $app->closeModal();
        check(
            '模态 · 关掉对话框后菜单还在（栈没被连坐清掉）',
            !$app->isModalOpen() && $app->isMenuOpen() && $app->overlays()->count() === 1,
            'modal=' . ($app->isModalOpen() ? 'yes' : 'no')
            . ' menu=' . ($app->isMenuOpen() ? 'yes' : 'no')
            . ' depth=' . $app->overlays()->count(),
        );
    }

    public function testBuildShapeIsHostCenterPanel(): void
    {
        $el = Modal::make()->body(Text::make('只有正文'))->createElement();
        $el->mount(null, smokeContext());
        $box = $el->effectiveBox();

        $center = false;
        foreach (childBoxes($box) as $child) {
            $mods = $child->mods();
            $center = $child instanceof RenderProxy && $mods !== null && $mods->alignment() !== null;
        }
        check(
            'Modal · build = ModalHost → Center → PopupPanel（居中靠组合，不是盒里的开关）',
            $box instanceof RenderModalHost && $center,
        );
    }
}
