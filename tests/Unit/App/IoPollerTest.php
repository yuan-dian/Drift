<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\App;

use Drift\App\Io\IoPoller;
use Drift\Core\Pipeline;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Diagnostics;
use Drift\Errors;

/**
 * `IoPoller` 的两条判据（都是"静默错"，线上没有报错可看）。
 *
 * | 判据 | 挡的退化 |
 * |---|---|
 * | 同一个流的每个 watcher 都收到 | `break` 只给插入顺序第一个 ⇒ 另一个永远等不到（读+写切换是常见用法） |
 * | 只派发本窗的 watcher | 轮询器进程一份、帧一窗一份 ⇒ 同一事件被每个窗各派发一次，回调落在别人的帧里 |
 * | 关窗**就地**摘掉它的 watcher | 最后一窗关掉后没有下一次 poll ⇒ 监听表留到进程退出 |
 *
 * ★ 用 `stream_socket_pair`（进程内一对 fd），不碰网络、不碰 curl。
 */
final class IoPollerTest extends SmokeTestCase
{
    /** @return array{0: resource, 1: resource} 本端、对端（都设成非阻塞） */
    private function pair(): array
    {
        // Windows 没有 AF_UNIX 的 `stream_socket_pair` ⇒ 用 loopback TCP 造一对
        //   （不经过外部网络；CI 上可用，见 SocketTransportTest 的同款做法）。
        $server = \stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($server === false) {
            self::fail('开不了 loopback 监听：' . $errstr);
        }
        $name = (string) \stream_socket_get_name($server, false);
        $peer = \stream_socket_client('tcp://' . $name, $errno, $errstr, 2);
        if ($peer === false) {
            \fclose($server);
            self::fail('连不上自己开的端口：' . $errstr);
        }
        $self = \stream_socket_accept($server, 2);
        \fclose($server);
        if ($self === false) {
            \fclose($peer);
            self::fail('accept 没有给出连接');
        }
        \stream_set_blocking($self, false);
        \stream_set_blocking($peer, false);

        return [$self, $peer];
    }

    public function testEveryWatcherOfOneStreamIsCalled(): void
    {
        [$self, $peer] = $this->pair();
        $poller = new IoPoller();
        $hits = [];

        $poller->watch($self, true, static function () use (&$hits): void { $hits[] = 'r1'; });
        $poller->watch($self, true, static function () use (&$hits): void { $hits[] = 'r2'; });
        $poller->watch($self, false, static function () use (&$hits): void { $hits[] = 'w'; });

        $poller->poll();
        check('读未就绪时只有写 watcher 收到', $hits === ['w'], \implode(',', $hits));

        \fwrite($peer, 'x');
        $poller->poll();
        // 顺序 = 注册顺序；写一侧仍就绪，所以 w 再来一次（回调没消费任何东西）。
        check('可读时两个读 watcher 各收到一次（原来只有第一个）', $hits === ['w', 'r1', 'r2', 'w'], \implode(',', $hits));

        \fclose($self);
        \fclose($peer);

        $this->flushChecks();
    }

    public function testPollOnlyDispatchesWatchersOfTheOwnWindow(): void
    {
        [$self, $peer] = $this->pair();
        $poller = new IoPoller();
        $prev = Pipeline::active();
        $windowA = new Pipeline();
        $windowB = new Pipeline();

        $hits = 0;
        $requestsA = $windowA->frameRequestCount();
        $requestsB = $windowB->frameRequestCount();

        Pipeline::enter($windowA);
        $poller->watch($self, false, static function () use (&$hits): void { $hits++; });

        check('watch 唤醒的是**归属窗**，不是"最后进入的管线"',
            $windowA->frameRequestCount() === $requestsA + 1 && $windowB->frameRequestCount() === $requestsB,
            \sprintf('A %d→%d / B %d→%d', $requestsA, $windowA->frameRequestCount(), $requestsB, $windowB->frameRequestCount()));

        Pipeline::enter($windowB);
        $poller->poll();
        check('别的窗口的帧不派发本窗的流', $hits === 0, 'hits=' . $hits);

        Pipeline::enter($windowA);
        $poller->poll();
        check('归属窗的帧才派发', $hits === 1, 'hits=' . $hits);

        // 复位"当前管线"给同进程后面的判据：`$prev` 为 null（本进程还没进过帧）时
        //   也要复位 —— 不复位就是把一个临时 Pipeline 留在全局，后续判据读到它。
        Pipeline::enter($prev ?? Pipeline::current());
        \fclose($self);
        \fclose($peer);

        $this->flushChecks();
    }

    public function testWatcherOfClosedWindowIsDroppedAndUnclaimedOneIsAdopted(): void
    {
        [$self, $peer] = $this->pair();
        $poller = new IoPoller();
        $prev = Pipeline::active() ?? Pipeline::current();
        $live = new Pipeline();
        $dead = new Pipeline();

        $hits = 0;
        Pipeline::enter($dead);
        $poller->watch($self, false, static function () use (&$hits): void { $hits++; });
        $dead->close();

        // 关窗那一刻就摘（不等"存活窗下一次 poll" —— 最后一窗关掉后没有那一次）。
        check('关窗即摘，不靠轮询', $poller->watchCount() === 0, 'count=' . $poller->watchCount());

        Pipeline::enter($live);
        $poller->poll();
        check('摘掉之后也不派发', $hits === 0, 'hits=' . $hits);

        // 首帧之前注册的监听（`active()` 为 null）：第一次被轮询时认领，
        //   之后只由那一窗派发 —— 否则多窗下每个窗各派发一次。
        $poller->watch($self, false, static function () use (&$hits): void { $hits++; });
        self::forceOwner($poller, null);

        Pipeline::enter($live);
        $poller->poll();
        Pipeline::enter(new Pipeline());
        $poller->poll();
        check('无主监听首个 poll 认领后只派发一次', $hits === 1, 'hits=' . $hits);

        Pipeline::enter($prev);
        \fclose($self);
        \fclose($peer);

        $this->flushChecks();
    }

    public function testAdoptedWatcherIsDroppedWhenAdoptingWindowCloses(): void
    {
        [$self, $peer] = $this->pair();
        $poller = new IoPoller();
        Diagnostics::reset();
        // 无活跃窗口上下文 ⇒ watch() 真正走无主分支，**不**登记 onClose。
        //   这样"认领窗关闭即摘"只能靠 poll() 认领时补登记，变异自证才有效。
        $prev = self::swapCurrent(null);
        try {
            $poller->watch($self, false, static function (): void {
            });
            $live = new Pipeline();
            self::swapCurrent($live);
            $poller->poll();   // 首个轮询它的窗认领
            check('认领后监听仍登记', $poller->watchCount() === 1, 'count=' . $poller->watchCount());

            // ★ 认领即补登记 onClose：纯靠认领的窗关闭时也就地摘掉，不靠"存活窗下一次 poll"。
            //   漏了它 watchCount 恒 > 0 ⇒ hasPolledAsync() 恒真 ⇒ 帧时钟永不休息。
            $live->close();
            check('认领窗关闭即摘（不滞留死管线上的监听）', $poller->watchCount() === 0, 'count=' . $poller->watchCount());
        } finally {
            self::swapCurrent($prev);
            \fclose($self);
            \fclose($peer);
        }

        $this->flushChecks();
    }

    public function testWatchWithoutOwnerReportsDegradedAndDoesNotCreateDefaultPipeline(): void
    {
        [$self, $peer] = $this->pair();
        $poller = new IoPoller();
        Diagnostics::reset();
        $prev = self::swapCurrent(null);

        try {
            $before = \count(Errors::recentDiagnostics());
            $token = $poller->watch($self, false, static function (): void {
            });

            $ring = \array_slice(Errors::recentDiagnostics(), $before);
            check(
                '无主注册留 [DX] io/watch-without-owner',
                \count($ring) === 1 && \str_contains($ring[0], 'io/watch-without-owner'),
                \json_encode($ring, \JSON_UNESCAPED_UNICODE),
            );
            check('无主注册仍登记监听（首个 poll 可认领）', $token > 0 && $poller->watchCount() === 1,
                'token=' . $token . ' count=' . $poller->watchCount());
            check('无主注册不惰性造默认管线（不假装有帧可唤醒）', Pipeline::active() === null,
                \var_export(Pipeline::active(), true));
        } finally {
            self::swapCurrent($prev);
            \fclose($self);
            \fclose($peer);
        }

        $this->flushChecks();
    }

    /** 把唯一一条 watcher 的归属改写成 `$owner`（模拟"注册在首帧之前"） */
    private static function forceOwner(IoPoller $poller, ?Pipeline $owner): void
    {
        $property = new \ReflectionProperty(IoPoller::class, 'watchers');
        $watchers = $property->getValue($poller);
        $token = \array_key_first($watchers);
        $watchers[$token]['owner'] = $owner;
        $property->setValue($poller, $watchers);
    }

    /** @return ?Pipeline 之前的当前管线（测试需要"无活跃窗口"上下文） */
    private static function swapCurrent(?Pipeline $next): ?Pipeline
    {
        $property = new \ReflectionProperty(Pipeline::class, 'current');
        $prev = $property->getValue();
        $property->setValue(null, $next);

        return $prev;
    }
}
