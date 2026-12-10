<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\App;

use Drift\App\Io\Http;
use Drift\App\Io\HttpRouting;
use Drift\Dev\Tests\Support\SmokeTestCase;

/**
 * `HttpRouting` —— "这条请求在哪跑、能跑多久"的唯一一处。
 *
 * | 判据 | 挡的退化 |
 * |---|---|
 * | 阈值边界 = `>` 而不是 `>=` | 正好 64KB 的请求被塞进帧内，帧内预算被挤爆 |
 * | multipart 一律走池 | 流式上传占 fd + 进度回调顶 UI 帧 |
 * | worker 墙钟 = HTTP 超时 + 余量 | 用户设 `timeout=60` 被默认 30s 误杀（字面量 `10.0` 复写默认值的旧写法） |
 */
final class HttpRoutingTest extends SmokeTestCase
{
    public function testSizeBoundaryIsExclusive(): void
    {
        $routing = new HttpRouting(); // 默认 64KB
        $limit = HttpRouting::DEFAULT_INLINE_LIMIT;

        check('正好等于默认阈值 ⇒ 帧内', !$routing->needsWorker(['body' => \str_repeat('x', $limit)]), 'n/a');
        check('默认阈值 + 1 ⇒ 进程池', $routing->needsWorker(['body' => \str_repeat('x', $limit + 1)]), 'n/a');
        check('空 body ⇒ 帧内', !$routing->needsWorker([]), 'n/a');
        check('multipart 不看大小 ⇒ 进程池', $routing->needsWorker(['fields' => ['a' => '1']]) && $routing->needsWorker(['files' => ['f' => '/tmp/x']]), 'n/a');

        // 阈值可调：测试要验"大请求路径"不必造 64KB 的 body。
        $tiny = new HttpRouting(0);
        check('阈值 0 ⇒ 一个字节也走池', $tiny->needsWorker(['body' => 'a']) && !$tiny->needsWorker(['body' => '']), 'n/a');

        $this->flushChecks();
    }

    public function testWorkerDeadlineFollowsHttpTimeout(): void
    {
        $routing = new HttpRouting();
        $margin = HttpRouting::WORKER_TIMEOUT_MARGIN_MS;

        check('缺省 timeout 取 Http 的默认值（不再抄一份 10.0）',
            $routing->workerTimeoutMs([]) === (int) \ceil(Http::DEFAULT_TIMEOUT_S * 1000.0) + $margin,
            (string) $routing->workerTimeoutMs([]));
        check('显式 timeout=60 ⇒ 60s + 余量', $routing->workerTimeoutMs(['timeout' => 60.0]) === 60_000 + $margin, (string) $routing->workerTimeoutMs(['timeout' => 60.0]));
        check('小数秒向上取整（2.5 ⇒ 2500）', $routing->workerTimeoutMs(['timeout' => 2.5]) === 2_500 + $margin, (string) $routing->workerTimeoutMs(['timeout' => 2.5]));

        $this->flushChecks();
    }
}
