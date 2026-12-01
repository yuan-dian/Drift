<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Rendering;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Layout\RenderProxy;
use Drift\Rendering\Color;
use Drift\Rendering\Gradient;
use Drift\Rendering\RasterCanvas;
use Drift\Widget\SizedBox;
use Drift\Widget\Widget;

/**
 * A112：渐变描边从"渲染原语"接到"Widget 声明"。
 *
 * `Paint` 早就能同时持 gradient 与 stroke（两个后端各自正交消费），但构造期有条
 * FATAL 挡着，且 `BoxStyle` 只有底色渐变 —— 两层都断了。这组判据落在**像素**上：
 * 只断言 `hasGradient()` 为真等于"存了但没画"，正是这一档要修的病。
 *
 * ★ 中心点必须是背景色：那证明画的是**描边**，不是把整个矩形填成了渐变。
 */
final class GradientBorderTest extends SmokeTestCase
{
    private const float WIDTH = 8.0;

    private static function red(): Color
    {
        return Color::fromRgb(255, 0, 0);
    }

    private static function blue(): Color
    {
        return Color::fromRgb(0, 0, 255);
    }

    private static function paintBox(Widget $root, int $w = 100, int $h = 100): RasterCanvas
    {
        $element = $root->createElement();
        $element->mount(null, smokeContext());
        $box = $element->findBoxOf(RenderProxy::class);
        if ($box === null) {
            throw new \RuntimeException('SizedBox 没有挂出 RenderProxy');
        }
        $box->layout(BoxConstraints::tight(new Size((float) $w, (float) $h)));

        return spinCanvas($box, $w, $h);
    }

    /**
     * 判据 1：渐变真的画在**边框**上，且沿盒宽换算比例。
     *
     * 三点读数：左边框（起色）/ 右边框（止色）/ 中心（背景）。
     * ★ 中心点不可省 —— 边框画对了但整块被填成渐变时，左右两点同样会对。
     */
    public function testBorderGradientReachesPixels(): void
    {
        $canvas = self::paintBox(
            SizedBox::make()->width(100.0)->height(100.0)
                ->border(Color::fromRgb(0, 255, 0), self::WIDTH)
                ->borderGradient(Gradient::horizontal([self::red(), self::blue()]), self::WIDTH),
        );

        $left = $canvas->pixelAt(3, 50);
        $right = $canvas->pixelAt(96, 50);
        $center = $canvas->pixelAt(50, 50);

        check(
            '渐变描边 · 左边框是起色（红）',
            $left->r > 180 && $left->b < 80,
            sprintf('rgb(%d,%d,%d)', $left->r, $left->g, $left->b),
        );
        check(
            '渐变描边 · 右边框是止色（蓝）',
            $right->b > 180 && $right->r < 80,
            sprintf('rgb(%d,%d,%d)', $right->r, $right->g, $right->b),
        );
        check(
            '渐变描边 · 中心是背景（画的是边框，不是整块填充）',
            $center->r > 200 && $center->g > 200 && $center->b > 200,
            sprintf('rgb(%d,%d,%d)', $center->r, $center->g, $center->b),
        );

        $this->flushChecks();
    }

    /**
     * 判据 2：`borderGradient(null)` 回退到 `border()` 的实色。
     *
     * ★ 这条同时钉住"只清源不清宽度"：回退后边框必须还在。
     */
    public function testNullBorderGradientFallsBackToSolid(): void
    {
        $canvas = self::paintBox(
            SizedBox::make()->width(100.0)->height(100.0)
                ->border(Color::fromRgb(0, 255, 0), self::WIDTH)
                ->borderGradient(Gradient::horizontal([self::red(), self::blue()]), self::WIDTH)
                ->borderGradient(null),
        );

        $left = $canvas->pixelAt(3, 50);

        check(
            '渐变描边 · 清掉渐变后回退到实色（绿，不是红）',
            $left->g > 180 && $left->r < 80,
            sprintf('rgb(%d,%d,%d)', $left->r, $left->g, $left->b),
        );

        $this->flushChecks();
    }

    /**
     * 判据 3：只声明渐变、不声明实色也画得出来。
     *
     * `hasBorder()` 的判据是"有宽度且有颜色**或**渐变" —— 漏了后半句这条会静默无边框。
     */
    public function testGradientAloneIsEnoughForBorder(): void
    {
        $canvas = self::paintBox(
            SizedBox::make()->width(100.0)->height(100.0)
                ->borderGradient(Gradient::horizontal([self::red(), self::blue()]), self::WIDTH),
        );

        $left = $canvas->pixelAt(3, 50);
        $right = $canvas->pixelAt(96, 50);

        check(
            '渐变描边 · 只给渐变（不给实色）也画得出左边框',
            $left->r > 180 && $left->b < 80,
            sprintf('rgb(%d,%d,%d)', $left->r, $left->g, $left->b),
        );
        check(
            '渐变描边 · 只给渐变也画得出右边框',
            $right->b > 180 && $right->r < 80,
            sprintf('rgb(%d,%d,%d)', $right->r, $right->g, $right->b),
        );

        $this->flushChecks();
    }
}
