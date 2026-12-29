<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\App;

use Drift\App\Completion;
use Drift\App\ProcessTaskHost;
use Drift\Dev\Smoke\App\NamedEchoJob;
use Drift\Dev\Smoke\App\SmokeJobRegistry;
use Drift\Dev\Tests\Support\SmokeTestCase;

/**
 * `ProcessTaskHost` 的 JSONL 大载荷路径：大回复在预算内循环读完、大参数不阻塞 UI。
 *
 * ## 判据各钉什么
 *
 * | # | 判据 | 漏了会怎样 |
 * |---|---|---|
 * | 1 | 256KB 回复 ≤ 8 帧交付 | 每帧只读 8KB ⇒ 32 帧（~0.5s）；1MB ≈ 2s |
 * | 2 | 往返内容逐字节一致 | outbox 部分写被截断 / 重排 ⇒ 行协议坏 |
 * | 3 | 1MiB 参数 `submit()` 不阻塞（worker stdin 非阻塞） | 阻塞写 stdin 在管道满时卡 UI 帧 |
 *
 * ★ 每条提交都必须挂 `catch()`：Future 结算没人接会走 Fatal 序列，测试进程直接消失。
 */
final class ProcessTaskHostStreamingTest extends SmokeTestCase
{
    private static function host(): ProcessTaskHost
    {
        return new ProcessTaskHost(
            [\PHP_BINARY, __DIR__ . '/../../../tools/Smoke/App/worker.php'],
            SmokeJobRegistry::make(),
            1,
            0,   // 关掉超时兜底：这里判的是流式读写，不能被超时抢先结算
        );
    }

    /**
     * @param list<string> $errors
     * @param list<mixed>  $values
     */
    private static function submit(ProcessTaskHost $host, NamedEchoJob $job, array &$errors, array &$values): void
    {
        $host->submit($job)
            ->then(static function (mixed $v) use (&$values): void {
                $values[] = $v;
            })
            ->catch(static function (\Throwable $e) use (&$errors): void {
                $errors[] = $e->getMessage();
            });
    }

    private static function pump(ProcessTaskHost $host, ?int $budgetMs = null): void
    {
        $host->drain(static function (Completion $c): void {
            if ($c->error !== null) {
                $c->future->reject($c->error);

                return;
            }
            $c->future->resolve($c->value);
        }, $budgetMs);
    }

    /** @return array<int, resource> 各 worker 的 stdin 管道 */
    private static function workerInputs(ProcessTaskHost $host): array
    {
        $workers = (new \ReflectionProperty(ProcessTaskHost::class, 'workers'))->getValue($host);
        $pipes = [];
        foreach ($workers as $index => $worker) {
            $pipes[$index] = $worker['in'];
        }

        return $pipes;
    }

    /** 1–2：大回复在预算内循环读完，帧数不随字节数线性摊开，内容逐字节一致。 */
    public function testLargeReplyDrainsWithinFewFrames(): void
    {
        $host = self::host();
        $payload = \str_repeat('abcdefgh', 32 * 1024); // 256 KiB
        $errors = [];
        $values = [];
        // 预热：worker 进程首次启动要几十毫秒，等待启动的帧不该算进"读大回复用了几帧"
        // （否则判据在机器负载高时抖动成假红）。先做一次小往返确认子进程已就绪。
        $warm = [];
        self::submit($host, new NamedEchoJob('ping'), $errors, $warm);
        $warmDeadline = \microtime(true) + 10.0;
        while ($warm === [] && $errors === [] && \microtime(true) < $warmDeadline) {
            self::pump($host, 8);
            \usleep(2000);
        }
        check('worker 已就绪', $warm === ['ping'], 'errors=' . \implode('|', $errors));
        self::submit($host, new NamedEchoJob($payload), $errors, $values);

        // 每帧 8ms 预算（≈ 真实帧预算的一半）：判"帧数"，不判墙钟。
        $frames = 0;
        $deadline = \microtime(true) + 10.0;
        while ($values === [] && $errors === [] && \microtime(true) < $deadline) {
            self::pump($host, 8);
            ++$frames;
            \usleep(2000);
        }

        check('大回复已交付', $values === [$payload] && $errors === [], 'errors=' . \implode('|', $errors));
        check('256KB 回复 ≤ 8 帧交付（8KB/帧的旧实现要 32 帧）', $frames <= 8, 'frames=' . $frames);

        $this->flushChecks();
        $host->shutdown();
    }

    /** 3 + 2：1MiB 参数不阻塞 `submit()`，且往返内容一致（outbox 续写没破坏行协议）。 */
    public function testLargeArgumentDoesNotBlockSubmit(): void
    {
        $host = self::host();
        $payload = \str_repeat('0123456789abcdef', 64 * 1024); // 1 MiB
        $errors = [];
        $values = [];

        self::submit($host, new NamedEchoJob($payload), $errors, $values);

        // 不判墙钟（负载下会抖）：直接钉机制 —— worker 的 stdin 必须是非阻塞管道，
        // 写不完的字节留在 outbox 由下帧 `flush()` 续写（见 `pumpOutbox()`）。
        $inputs = self::workerInputs($host);
        $blocked = [];
        foreach ($inputs as $index => $pipe) {
            if ((\stream_get_meta_data($pipe)['blocked'] ?? true) !== false) {
                $blocked[] = $index;
            }
        }
        check(
            '1MiB 参数 submit() 不阻塞 UI（worker stdin 是非阻塞管道）',
            $inputs !== [] && $blocked === [],
            'workers=' . \count($inputs) . ' blocked=' . \implode(',', $blocked),
        );

        $deadline = \microtime(true) + 15.0;
        while ($values === [] && $errors === [] && \microtime(true) < $deadline) {
            self::pump($host, 8);
            \usleep(2000);
        }

        check(
            '大参数往返内容一致（行协议没被截断 / 重排）',
            $values === [$payload] && $errors === [],
            'errors=' . \implode('|', $errors) . ' values=' . \count($values),
        );

        $this->flushChecks();
        $host->shutdown();
    }
}
