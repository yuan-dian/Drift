<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Rendering;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\Rect;
use Drift\Geometry\Scale;
use Drift\Platform\Macos\MacosPresenter;
use Drift\Platform\Win32\Win32Presenter;
use Drift\Rendering\Color;
use Drift\Rendering\SkiaCanvas;

/**
 * 损伤区在 Skia 桥与平台 Presenter 的落点：清损伤区走 `clear_rect`，
 * 直贴按损伤矩形走 `*_present_skia_rect`，零面积不贴。
 */
final class DamagePresentTest extends SmokeTestCase
{
    public function testSkiaClearRegionUsesDevicePixels(): void
    {
        skiaBridgeReset();
        $canvas = new SkiaCanvas(64, 32, Color::white(), Scale::of(2.0));
        $canvas->clearRegion(new Rect(1.0, 2.0, 3.0, 4.0), Color::fromRgb(10, 20, 30));

        $found = null;
        foreach (skiaCalls() as $call) {
            if ($call[0] === 'clear_rect') {
                $found = $call;
            }
        }
        check(
            'SkiaCanvas · clearRegion 按设备像素与 ARGB 调桥',
            $found !== null
                && $found[1] === 2.0 && $found[2] === 4.0 && $found[3] === 6.0 && $found[4] === 8.0
                && $found[5] === 0xFF0A141E,
            $found === null ? 'no clear_rect' : \implode(',', \array_map('strval', \array_slice($found, 1))),
        );
    }

    public function testWin32PresenterDispatchesDamageRectToBridge(): void
    {
        skiaBridgeReset();
        $GLOBALS['DRIFT_SMOKE_PRESENT_RECT'] = [];
        $GLOBALS['DRIFT_SMOKE_PRESENT_SKIA'] = [];
        $canvas = new SkiaCanvas(64, 32, Color::white(), Scale::of(1.0));
        $presenter = new Win32Presenter();

        $presenter->present(5, $canvas, 64, 32, new Rect(1.0, 2.0, 10.0, 8.0));
        check(
            'Win32Presenter · 局部帧走 present_skia_rect（物理整数矩形）',
            ($GLOBALS['DRIFT_SMOKE_PRESENT_RECT'] ?? []) === [[5, 1, 1, 2, 10, 8]],
            \json_encode($GLOBALS['DRIFT_SMOKE_PRESENT_RECT'] ?? []),
        );

        $presenter->present(5, $canvas, 64, 32, Rect::zero());
        check(
            'Win32Presenter · 零面积损伤不贴屏',
            \count($GLOBALS['DRIFT_SMOKE_PRESENT_RECT'] ?? []) === 1 && ($GLOBALS['DRIFT_SMOKE_PRESENT_SKIA'] ?? []) === [],
        );

        $presenter->present(5, $canvas, 64, 32, null);
        check(
            'Win32Presenter · 整帧走 present_skia',
            ($GLOBALS['DRIFT_SMOKE_PRESENT_SKIA'] ?? []) === [[5, 1]],
            \json_encode($GLOBALS['DRIFT_SMOKE_PRESENT_SKIA'] ?? []),
        );
    }

    public function testMacosPresenterDispatchesDamageRectToBridge(): void
    {
        skiaBridgeReset();
        macosFakeReset();
        $canvas = new SkiaCanvas(64, 32, Color::white(), Scale::of(1.0));
        $presenter = new MacosPresenter();

        $presenter->present(7, $canvas, 64, 32, new Rect(1.0, 2.0, 10.0, 8.0));
        check(
            'MacosPresenter · 局部帧走 present_skia_rect（物理整数矩形）',
            ($GLOBALS['DRIFT_FAKE_MACOS_PRESENT_SKIA_RECT'] ?? []) === [[7, 1, 1, 2, 10, 8]],
            \json_encode($GLOBALS['DRIFT_FAKE_MACOS_PRESENT_SKIA_RECT'] ?? []),
        );
        check(
            'MacosPresenter · 局部帧不走整帧 present_skia',
            ($GLOBALS['DRIFT_FAKE_MACOS_PRESENT_SKIA'] ?? []) === [],
            \json_encode($GLOBALS['DRIFT_FAKE_MACOS_PRESENT_SKIA'] ?? []),
        );

        $presenter->present(7, $canvas, 64, 32, null);
        check(
            'MacosPresenter · 整帧走 present_skia',
            ($GLOBALS['DRIFT_FAKE_MACOS_PRESENT_SKIA'] ?? []) === [[7, 1]],
            \json_encode($GLOBALS['DRIFT_FAKE_MACOS_PRESENT_SKIA'] ?? []),
        );

        $presenter->present(7, $canvas, 64, 32, Rect::zero());
        check(
            'MacosPresenter · 零面积损伤不贴屏',
            \count($GLOBALS['DRIFT_FAKE_MACOS_PRESENT_SKIA_RECT'] ?? []) === 1
                && \count($GLOBALS['DRIFT_FAKE_MACOS_PRESENT_SKIA'] ?? []) === 1,
        );
        macosFakeReset();
    }
}
