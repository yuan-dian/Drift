<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\App;

use Drift\App\CancelSupport;
use Drift\App\Io\IoPoller;
use Drift\App\Job;
use Drift\App\PumpHost;
use Drift\App\PumpHostHost;
use Drift\App\TaskHost;
use Drift\Async\Future;
use Drift\Core\Pipeline;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Errors;

/**
 * 回调异常边界（P2-3）：用户回调抛异常时 debug / release 的分叉与逐条隔离。
 *
 * 口径（见 `PumpHost::guarded()`）：
 * - debug（测试默认 / 开发壳）：`RECOVERABLE` 走中止序列（exit 3）—— 响亮失败；
 * - release（AOT 产物 / `AppEntry::run()` 置 `Errors::setDebug(false)`）：写日志 +
 *   记面包屑后继续，**同批其余回调不丢**（定时器 / IO watcher / 归属结算）。
 *
 * ★ 子进程用例在 `tests/Support/fatal_cases.php`（`timer-callback-boom` /
 *   `task-drain-boom`）：debug 中止是 `exit(3)`，进程内抓不到。
 * ★ 组合根开关（`DRIFT_DEV_SHELL`）的判据在 `AppEntryTest`。
 */
final class CallbackExceptionBoundaryTest extends SmokeTestCase
{
    /**
     * 在发布态（`Errors::setDebug(false)`）跑一段体，返回期间的 `Errors.log` 文本。
     *
     * ★ 全局状态（debug 开关 / 日志落点）在 finally 里恢复；`Errors::reset()` 清掉
     *   上一个用例的环，保证日志里只有本轮这几条。
     */
    private static function inRelease(\Closure $body): string
    {
        $log = \sys_get_temp_dir() . '/drift-callback-' . \getmypid() . '-' . \mt_rand() . '.log';
        $debugWas = Errors::isDebug();
        $logWas = Errors::logPath();
        Errors::reset();
        Errors::setDebug(false);
        Errors::setLogPath($log);

        try {
            $body();
        } finally {
            $text = \is_file($log) ? (string) \file_get_contents($log) : '';
            Errors::setDebug($debugWas);
            Errors::setLogPath($logWas);
            @\unlink($log);
        }

        return $text;
    }

    /** 最小宿主：只满足 `PumpHostHost` 的口子 */
    private static function host(): PumpHostHost
    {
        return new CallbackPumpHost();
    }

    /** @return array{0: resource, 1: resource} loopback 一对流（都非阻塞） */
    private static function pair(): array
    {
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

    public function testTimerCallbacksAreIsolatedInRelease(): void
    {
        $ran = [];
        $text = self::inRelease(static function () use (&$ran): void {
            $pumps = new PumpHost(self::host(), new Pipeline());
            $pumps->after(0, static function () use (&$ran): void {
                $ran[] = 'first';
                throw new \RuntimeException('定时器回调炸了');
            });
            $pumps->after(0, static function () use (&$ran): void {
                $ran[] = 'second';
            });
            $pumps->pumpTimers(1000.0);
        });

        check(
            'release · 第一条定时器抛异常后同批第二条仍执行',
            $ran === ['first', 'second'],
            \json_encode($ran, \JSON_UNESCAPED_UNICODE),
        );
        check(
            'release · 定时器回调异常留痕（RECOVERABLE + 来源 + 消息）',
            \str_contains($text, 'RECOVERABLE')
            && \str_contains($text, '定时器回调未捕获异常')
            && \str_contains($text, '定时器回调炸了'),
            $text,
        );

        $this->flushChecks();
    }

    public function testIoWatcherCallbacksAreIsolatedInRelease(): void
    {
        [$self, $peer] = self::pair();
        $hits = [];
        $text = self::inRelease(static function () use ($self, $peer, &$hits): void {
            $poller = new IoPoller();
            $poller->watch($self, true, static function () use (&$hits): void {
                $hits[] = 'first';
                throw new \RuntimeException('IO 回调炸了');
            });
            $poller->watch($self, true, static function () use (&$hits): void {
                $hits[] = 'second';
            });
            \fwrite($peer, 'x');
            $poller->poll();
        });
        \fclose($self);
        \fclose($peer);

        check(
            'release · 第一个 IO watcher 抛异常后同批第二个仍收到',
            $hits === ['first', 'second'],
            \json_encode($hits, \JSON_UNESCAPED_UNICODE),
        );
        check(
            'release · IO 回调异常留痕（RECOVERABLE + 来源 + 消息）',
            \str_contains($text, 'RECOVERABLE')
            && \str_contains($text, 'IO 就绪回调未捕获异常')
            && \str_contains($text, 'IO 回调炸了'),
            $text,
        );

        $this->flushChecks();
    }

    public function testTaskDrainExceptionIsRecordedInRelease(): void
    {
        $threw = false;
        $text = self::inRelease(static function () use (&$threw): void {
            $pumps = new PumpHost(self::host(), new Pipeline());
            $pumps->attach(new ThrowingTaskHost(), null, null);
            try {
                $pumps->pumpTasks();
            } catch (\Throwable $e) {
                $threw = true;
            }
        });

        check('release · 任务队列异常不冒到帧循环', !$threw, 'threw=' . var_export($threw, true));
        check(
            'release · 任务队列异常留痕（RECOVERABLE + 来源 + 消息）',
            \str_contains($text, 'RECOVERABLE')
            && \str_contains($text, '后台结果回调未捕获异常')
            && \str_contains($text, '任务队列炸了'),
            $text,
        );

        $this->flushChecks();
    }

    public function testTimerCallbackExceptionAbortsInDebug(): void
    {
        $log = \sys_get_temp_dir() . '/drift-cb-timer-' . \getmypid() . '.log';
        @\unlink($log);
        [$code, $out] = runFatalCase('timer-callback-boom', $log);
        $text = \is_file($log) ? (string) \file_get_contents($log) : '';
        @\unlink($log);

        check('debug · 定时器回调异常 ⇒ 退出码 3（中止序列）', $code === 3, 'code=' . $code . ' out=' . $out);
        check(
            'debug · 日志记 RECOVERABLE + 来源',
            \str_contains($text, 'RECOVERABLE') && \str_contains($text, '定时器回调未捕获异常'),
            $text,
        );

        $this->flushChecks();
    }

    public function testTaskDrainExceptionAbortsInDebug(): void
    {
        $log = \sys_get_temp_dir() . '/drift-cb-task-' . \getmypid() . '.log';
        @\unlink($log);
        [$code, $out] = runFatalCase('task-drain-boom', $log);
        $text = \is_file($log) ? (string) \file_get_contents($log) : '';
        @\unlink($log);

        check('debug · 任务队列异常 ⇒ 退出码 3（中止序列）', $code === 3, 'code=' . $code . ' out=' . $out);
        check(
            'debug · 日志记 RECOVERABLE + 来源',
            \str_contains($text, 'RECOVERABLE') && \str_contains($text, '后台结果回调未捕获异常'),
            $text,
        );

        $this->flushChecks();
    }
}

/** 最小 `PumpHostHost` 实现：泵判据不碰真窗口 */
final class CallbackPumpHost implements PumpHostHost
{
    public function assertUiThread(string $where): void
    {
    }

    public function lastTimestampMs(): float
    {
        return 0.0;
    }

    public function lastInputMs(): float
    {
        return 0.0;
    }

    public function frameBudgetMs(): float
    {
        return 16.7;
    }
}

/** `drain()` 直接抛异常的 TaskHost：守 `pumpTasks()` 外层 guarded 的 release 行为 */
final class ThrowingTaskHost implements TaskHost
{
    public function submit(Job $job): Future
    {
        return Future::pending();
    }

    public function cancelSupport(): CancelSupport
    {
        return CancelSupport::AlreadyDone;
    }

    public function pending(): int
    {
        return 0;
    }

    public function needsPolling(): bool
    {
        return false;
    }

    public function drain(callable $onEach, ?int $budgetMs = null): void
    {
        throw new \RuntimeException('任务队列炸了');
    }

    public function shutdown(): void
    {
    }
}
