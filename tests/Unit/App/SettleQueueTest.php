<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\App;

use Drift\App\Io\SettleQueue;
use Drift\Core\Pipeline;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Diagnostics;
use Drift\Errors;

/**
 * `SettleQueue` —— "完成事件归发起它的那个窗口"这条规则的载体。
 *
 * | 判据 | 挡的退化 |
 * |---|---|
 * | 只跑归属窗的项 | 谁的帧先泵到谁结算 ⇒ 窗口 A 的 `then()` 跑在 B 的 settle 段里 |
 * | `null` 不结算 | 帧外结算 = 回到"没有 settle 段"的状态 |
 * | 回调里新排的不被本轮吞掉 | 先摘再跑，否则取消 / 再提交的项静默丢失 |
 * | 关窗**就地**清（不等 drain） | 最后一窗关掉后没有下一帧 ⇒ 条目钉住整棵树、`inFlight()` 永不归零 |
 * | 丢弃留 `[DX]` 一条 | 静默丢结果 = 界面永远转圈；跨窗共享 Future 时无从得知 |
 */
final class SettleQueueTest extends SmokeTestCase
{
    public function testClosePurgesItsItemsWithoutAFrame(): void
    {
        // 清场发生在关窗那一刻，不靠"存活窗下一帧顺带 drain"。
        Diagnostics::reset();
        $queue = new SettleQueue();
        $closed = new Pipeline();
        $live = new Pipeline();
        $ran = [];

        $queue->push($closed, static function () use (&$ran): void { $ran[] = 'closed'; });
        $queue->push($live, static function () use (&$ran): void { $ran[] = 'live'; });

        $before = \count(Errors::recentDiagnostics());
        $closed->close();

        check('关窗即清：没 drain 也已经只剩活窗那条', $queue->count() === 1, 'count=' . $queue->count());
        check('死窗的回调没跑', $ran === [], \implode(',', $ran));
        check(
            '关窗那一刻就留痕（不是等某个窗的帧才发现）',
            \count(\array_slice(Errors::recentDiagnostics(), $before)) === 1,
            \json_encode(\array_slice(Errors::recentDiagnostics(), $before), \JSON_UNESCAPED_UNICODE),
        );

        // 活窗的帧照常结算本窗那条。
        $queue->drain($live);
        check('活窗的项照常结算', $ran === ['live'] && $queue->count() === 0, \implode(',', $ran) . ' / count=' . $queue->count());

        $this->flushChecks();
    }

    public function testPushAfterCloseIsDroppedImmediately(): void
    {
        // 丢可以，静默不行：跨窗复用同一条 Future 时，另一个窗口会永久 pending ——
        //   这条诊断是唯一能让它"看得见"的地方。
        // ★ 登记晚于关闭也是真实路径（关窗回调里发起的请求）：那时钩子表已清空，
        //   `onClose()` 必须当场跑，否则这条就永远留在队列里。
        Diagnostics::reset();
        $queue = new SettleQueue();
        $closed = new Pipeline();
        $ran = 0;
        $closed->close();

        $before = \count(Errors::recentDiagnostics());
        $queue->push($closed, static function () use (&$ran): void { ++$ran; });

        $ring = \array_slice(Errors::recentDiagnostics(), $before);
        check('已关闭 ⇒ 当场丢，不入队', $ran === 0 && $queue->count() === 0, 'ran=' . $ran . ' count=' . $queue->count());
        check(
            '丢弃留 [DX] settle/abandoned-owner',
            \count($ring) === 1 && \str_contains($ring[0], 'settle/abandoned-owner'),
            \json_encode($ring, \JSON_UNESCAPED_UNICODE),
        );
        check(
            '诊断给的是可操作改法（复用结果，不复用 Future）',
            \str_contains($ring[0] ?? '', 'State') && \str_contains($ring[0] ?? '', 'Future'),
            $ring[0] ?? '',
        );

        $this->flushChecks();
    }

    public function testDrainKeepsTheRestWhenARunThrows(): void
    {
        $queue = new SettleQueue();
        $window = new Pipeline();
        $ran = [];

        $queue->push($window, static function (): void { throw new \RuntimeException('链上的框架 bug'); });
        $queue->push($window, static function () use (&$ran): void { $ran[] = 'second'; });

        try {
            $queue->drain($window);
        } catch (\RuntimeException $e) {
            // 异常该冒出去（帧循环会把它变成诊断），这里只关心"剩下的没丢"。
        }

        $queue->drain($window);
        check('抛异常后剩下的项仍在（`finally` 里恢复）', $ran === ['second'], \implode(',', $ran));

        $this->flushChecks();
    }

    public function testOwnerClosedMidDrainIsStillDropped(): void
    {
        // `drain()` 先把整批摘到局部再跑：跑的过程中归属窗关掉，关闭钩子看不见这批，
        //   出队那一处必须自己再判一次 —— 否则 `finally` 会把死项原样放回队列。
        $queue = new SettleQueue();
        $window = new Pipeline();
        $late = new Pipeline();
        $ran = [];

        $queue->push($window, static function () use ($late): void { $late->close(); }, 1);
        $queue->push($late, static function () use (&$ran): void { $ran[] = 'late'; }, 2);
        $queue->drain($window);

        check('本帧里才关的窗，它的项也不许留到下一帧', $ran === [] && $queue->count() === 0,
            \implode(',', $ran) . ' / count=' . $queue->count());

        $this->flushChecks();
    }

    public function testDrainOnlyRunsTheOwnersItems(): void
    {
        $queue = new SettleQueue();
        $windowA = new Pipeline();
        $windowB = new Pipeline();
        $ran = [];

        $queue->push($windowA, static function () use (&$ran): void { $ran[] = 7; }, 7);
        $queue->push($windowB, static function () use (&$ran): void { $ran[] = 8; }, 8);

        check('count 计入两条', $queue->count() === 2, 'count=' . $queue->count());

        $queue->drain($windowB);
        check('只跑本窗那条', $ran === [8], \implode(',', $ran));
        check('另一条留着', $queue->count() === 1, 'count=' . $queue->count());

        $queue->drain(null);
        check('帧外（null）一条都不跑', $ran === [8] && $queue->count() === 1, \implode(',', $ran));

        $queue->drain($windowA);
        check('归属窗来了才结算', $ran === [8, 7] && $queue->count() === 0, \implode(',', $ran));

        $this->flushChecks();
    }

    public function testForgetDropsWithoutRunning(): void
    {
        $queue = new SettleQueue();
        $window = new Pipeline();
        $ran = false;

        $queue->push($window, static function () use (&$ran): void { $ran = true; }, 3);
        $queue->forget(3);
        $queue->drain($window);

        check('forget 之后不再跑（取消的是已算完但没结算的那条）', $ran === false && $queue->count() === 0, 'ran=' . var_export($ran, true));

        $this->flushChecks();
    }

    public function testItemPushedWhileDrainingSurvivesTheRound(): void
    {
        $queue = new SettleQueue();
        $window = new Pipeline();
        $ran = [];

        $queue->push($window, function () use ($queue, $window, &$ran): void {
            $ran[] = 1;
            $queue->push($window, static function () use (&$ran): void { $ran[] = 2; });
        }, 1);
        $queue->drain($window);

        check('回调里新排的项不被本轮吞掉（先摘再跑）', $ran === [1] && $queue->count() === 1, \implode(',', $ran));

        $queue->drain($window);
        check('下一轮照常跑到', $ran === [1, 2] && $queue->count() === 0, \implode(',', $ran));

        $this->flushChecks();
    }
}
