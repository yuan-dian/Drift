<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Input;

use Drift\Input\GestureArena;
use Drift\Input\GestureRecognizer;
use PHPUnit\Framework\TestCase;

/**
 * 竞技场取消语义：`leave()` 是"作废"，不是"选一个赢家"。
 *
 * ★ ESC / 失焦 / 离窗三条路径都靠它；改成触发默认胜者会让"取消手势"变成
 *   "激活控件"，而 tap/drag 那三条 feature 判据从不走 leave，全绿。
 */
final class GestureArenaTest extends TestCase
{
    public function testLeaveCancelsWithoutPickingAWinner(): void
    {
        $wins = [];
        $arena = new GestureArena(10.0, 10.0);
        $arena->add(GestureRecognizer::tap(static function (float $x, float $y) use (&$wins): void {
            $wins[] = 'tap';
        }));
        $arena->add(GestureRecognizer::drag(6.0, static function (float $x, float $y) use (&$wins): void {
            $wins[] = 'drag';
        }));

        $arena->move(12.0, 12.0);   // 位移 ~2.8 < 6 ⇒ 仍未裁决
        self::assertFalse($arena->isClosed());

        $arena->leave();
        self::assertTrue($arena->isClosed());
        self::assertSame([], $wins, 'leave 作废手势，不许让 tap 默认胜出');

        $arena->up(12.0, 12.0);     // 迟到的抬起也不能翻案
        self::assertSame([], $wins);
    }
}
