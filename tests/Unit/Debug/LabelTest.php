<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Debug;

use Drift\DevTools\Inspect\Label;
use Drift\Geometry\Rect;
use PHPUnit\Framework\TestCase;

/**
 * 叠加层标签：文案与落位的不变量。
 *
 * 只钉"值对不对"与"有没有跑出视口"，不钉具体像素坐标 —— 那是把排版结果
 * 当契约，换个字号就红。
 *
 * | 方法 | 咬住什么 |
 * |---|---|
 * | `testSizeTextDropsTrailingZero` | 尺寸写成 `320.0×48.0` / 丢掉小数 |
 * | `testHaloSitsOutsideTheBorder` | 外圈描边压到框上（那就等于加粗边框，不是托底） |
 * | `testCornersFollowTheRect` | 角标四角位置算错 / 长度超过半边长 |
 * | `testCornersClampOnSmallRects` | 小框上角标互相穿插 |
 */
final class LabelTest extends TestCase
{
    public function testSizeTextDropsTrailingZero(): void
    {
        self::assertSame('320×48', Label::size(320.0, 48.0));
        self::assertSame('12.5×7', Label::size(12.5, 7.0));
        // 乘号不是小写 x：混用会让人读成"三百二十个字母 x"
        self::assertStringContainsString('×', Label::size(1.0, 1.0));
        self::assertStringNotContainsString('x', Label::size(1.0, 1.0));
    }

    public function testHaloSitsOutsideTheBorder(): void
    {
        $border = new Rect(10.0, 20.0, 100.0, 50.0);
        $halo = Label::halo($border);

        self::assertSame(8.0, $halo->left);
        self::assertSame(18.0, $halo->top);
        self::assertSame(104.0, $halo->width);
        self::assertSame(54.0, $halo->height);
        // 外圈必须真的包住框：相等就等于没托底
        self::assertTrue($halo->left < $border->left && $halo->bottom() > $border->bottom());
    }

    public function testCornersFollowTheRect(): void
    {
        $rect = new Rect(0.0, 0.0, 100.0, 40.0);
        $segments = Label::corners($rect, 7.0);

        self::assertCount(8, $segments, '四个角各两条线段');
        // 左上角：横段从 (0,0) 向右，竖段从 (0,0) 向下
        self::assertSame([0.0, 0.0, 7.0, 0.0], $segments[0]);
        self::assertSame([0.0, 0.0, 0.0, 7.0], $segments[1]);
        // 右下角：横段向左、竖段向上，都从 (100,40) 出发
        self::assertSame([100.0, 40.0, 93.0, 40.0], $segments[6]);
        self::assertSame([100.0, 40.0, 100.0, 33.0], $segments[7]);
    }

    /** 框比两倍角标还小时，角标必须收窄 —— 否则四个角的线会叠在一起变成一团。 */
    public function testCornersClampOnSmallRects(): void
    {
        $small = new Rect(0.0, 0.0, 6.0, 4.0);
        foreach (Label::corners($small, 7.0) as $i => [$x1, $y1, $x2, $y2]) {
            self::assertLessThanOrEqual(3.0, \abs($x2 - $x1), '第 ' . $i . ' 段横向超过半宽');
            self::assertLessThanOrEqual(2.0, \abs($y2 - $y1), '第 ' . $i . ' 段纵向超过半高');
        }
    }
}
