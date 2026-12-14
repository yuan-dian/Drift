<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Overlay;

use Drift\Dev\Preview\SvgSurface;
use Drift\Dev\Smoke\App\MenuApplication;
use Drift\Dev\Smoke\App\ModalApplication;
use Drift\Dev\Smoke\App\OverlayLabApplication;
use Drift\Dev\Smoke\Overlay\FlatBox;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Testing\RecordingSurface;
use Drift\Widget\Button;
use Drift\Widget\Element;

/**
 * 浮层进出场（`overlayFade()`）：**逻辑关闭**与**视觉退场**是两件事。
 *
 * ★ 每条判据都在钉同一件事：出场中的条目仍要画（否则没有淡出），但对命中、
 *   焦点、`isMenuOpen()` 已经不存在了。漏掉任何一面都会变成"菜单关了但点不到
 *   下面的按钮"或"淡出中途还能点"。
 * ★ 默认 `fadeMs == 0`（硬切）：既有 93 条浮层测试逐字节不变，这是零回归的证明。
 */
final class OverlayFadeTest extends SmokeTestCase
{
    private const TIGHT = [320.0, 240.0];

    /** @return array{0: MenuApplication, 1: BoxConstraints} */
    private static function boot(): array
    {
        [$w, $h] = self::TIGHT;
        $surface = new SvgSurface();
        $surface->resize((int) $w, (int) $h, 1.0);
        $app = new MenuApplication();
        $app->attach($surface, BoxConstraints::tight(new Size($w, $h)));

        return [$app, BoxConstraints::tight(new Size($w, $h))];
    }

    /** @return array{0: ModalApplication, 1: BoxConstraints} */
    private static function bootModal(): array
    {
        [$w, $h] = self::TIGHT;
        $surface = new SvgSurface();
        $surface->resize((int) $w, (int) $h, 1.0);
        $app = new ModalApplication();
        $app->attach($surface, BoxConstraints::tight(new Size($w, $h)));

        return [$app, BoxConstraints::tight(new Size($w, $h))];
    }

    public function testDefaultIsHardCut(): void
    {
        [$app, $tight] = self::boot();

        $app->showMenu(self::panel(), null, 10.0, 10.0);
        $entry = $app->overlays()->top();
        $app->frame(16.0, $tight);

        check('浮层动画 · 默认不淡入（条目一入栈就不透明）', $entry !== null && $entry->opacity === 1.0);

        $app->closeMenu();
        check('浮层动画 · 默认硬切（关闭即出栈）', $app->overlays()->count() === 0);

        $this->flushChecks();
    }

    public function testEnterFadesInOverTheDuration(): void
    {
        [$app, $tight] = self::boot();
        $app->overlayFade(100.0);

        $app->showMenu(self::panel(), null, 10.0, 10.0);
        $entry = $app->overlays()->top();
        check('浮层动画 · 入栈时全透明', $entry !== null && $entry->opacity === 0.0);

        $app->frame(1000.0, $tight);
        $app->frame(1050.0, $tight);
        $half = $entry?->opacity ?? -1.0;
        check('浮层动画 · 半程约 0.5', $half > 0.4 && $half < 0.6, 'opacity=' . $half);
        // 相位要真的落到盒上：只改条目字段的话画面一动不动（`setCompose()` 才是出口）
        $compose = $entry?->element?->effectiveBox()?->composeOpacity() ?? -1.0;
        check('浮层动画 · 不透明度已写到盒上', \abs($compose - $half) < 0.001, 'compose=' . $compose);

        $app->frame(1120.0, $tight);
        check('浮层动画 · 到点后全不透明', $entry !== null && $entry->opacity === 1.0);

        $this->flushChecks();
    }

    public function testClosingEntryStillPaintsButIsLogicallyGone(): void
    {
        [$app, $tight] = self::boot();
        $app->overlayFade(100.0);

        $app->showMenu(self::panel(), null, 10.0, 10.0);
        $app->frame(1000.0, $tight);
        $app->frame(1200.0, $tight);   // 入场跑完

        $app->closeMenu();

        check('浮层动画 · 关闭后立刻"不算开"', !$app->isMenuOpen());
        check('浮层动画 · 但条目还在栈里（要淡出）', $app->overlays()->count() === 1);
        check('浮层动画 · 出场中的不是 top（不再吃点击）', $app->overlays()->top() === null);

        $app->frame(1250.0, $tight);
        check('浮层动画 · 出场半程仍可见', $app->overlays()->count() === 1);

        $app->frame(1400.0, $tight);
        check('浮层动画 · 出场结束才真摘', $app->overlays()->count() === 0);

        $this->flushChecks();
    }

    public function testInterruptedEnterDoesNotJumpBackToOne(): void
    {
        [$app, $tight] = self::boot();
        $app->overlayFade(100.0);

        $app->showMenu(self::panel(), null, 10.0, 10.0);
        $entry = $app->overlays()->top();
        $app->frame(1000.0, $tight);
        $app->frame(1030.0, $tight);   // 入场约 30%
        $before = $entry?->opacity ?? -1.0;

        $app->closeMenu();
        $app->frame(1040.0, $tight);
        $after = $entry?->opacity ?? -1.0;

        check(
            '浮层动画 · 入场被打断时从当前不透明度继续淡出（不跳回 1）',
            $after <= $before && $after > 0.0,
            "before={$before} after={$after}",
        );

        $this->flushChecks();
    }

    /**
     * 模态走 `CENTER` 分支（盖满客户区、原点归零），与普通弹层的落位不是同一条返回路径。
     * ★ 那条分支早期是 `return` 在写不透明度**之前** ⇒ 模态淡入完全不生效，
     *   而弹层正常，肉眼只在"开对话框"这一处看出来。
     */
    public function testModalFadesToo(): void
    {
        [$app, $tight] = self::bootModal();
        $app->overlayFade(100.0);
        $app->openConfirm();

        $entry = $app->overlays()->top();
        $app->frame(1000.0, $tight);
        $app->frame(1050.0, $tight);

        $compose = $entry?->element?->effectiveBox()?->composeOpacity() ?? -1.0;
        check('浮层动画 · 模态也淡入（CENTER 分支写到盒上）', $compose > 0.4 && $compose < 0.6, 'compose=' . $compose);

        $this->flushChecks();
    }

    /**
     * 锚点卸载是**框架自愈**路径：`placeOverlays()` 每帧都查，会重复 `dismissOverlay`。
     * 旧判据 `!$e->closing` 让第二帧直接真摘（出场只画一帧）—— 这里钉"多帧淡出才摘"。
     */
    public function testAnchorUnmountFadesBeforeRemoval(): void
    {
        $surface = new RecordingSurface();
        $surface->resize(320, 240, 1.0);
        $app = new OverlayLabApplication();
        $tight = BoxConstraints::tight(new Size(320.0, 240.0));
        $app->attach($surface, $tight);

        $app->overlayFade(100.0);
        $anchor = findElement(
            $app->root(),
            static fn(Element $e): bool => $e->widget() instanceof Button
                && $e->widget()->commandName() === 'lab.anchor',
        );

        $app->openPanel(FlatBox::make(80.0, 30.0), $anchor);
        $app->frame(1000.0, $tight);   // 入场基准对齐
        $app->frame(1100.0, $tight);   // 入场完成

        $entry = $app->overlays()->top();
        check('浮层动画 · 锚点卸载前置：入场完成', $entry !== null && $entry->opacity === 1.0);

        $app->root()->unmount();
        $app->frame(1150.0, $tight);
        check('浮层动画 · 锚点卸载首帧只标记关闭、不硬摘', $app->overlays()->count() === 1);

        $app->frame(1200.0, $tight);
        $op = $entry?->opacity ?? -1.0;
        check(
            '浮层动画 · 锚点卸载第二帧继续淡出（重复 dismiss 不硬摘）',
            $app->overlays()->count() === 1 && $op > 0.0 && $op < 1.0,
            'count=' . $app->overlays()->count() . ' opacity=' . $op,
        );

        $app->frame(1300.0, $tight);
        check('浮层动画 · 淡出结束才真摘', $app->overlays()->count() === 0);

        $this->flushChecks();
    }

    private static function panel(): \Drift\Widget\Widget
    {
        return \Drift\Widget\PopupPanel::make(\Drift\Widget\Text::make('x'));
    }
}
