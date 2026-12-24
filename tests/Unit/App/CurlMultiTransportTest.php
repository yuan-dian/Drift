<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\App;

use Drift\App\Io\CurlMultiTransport;
use Drift\Core\Pipeline;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Diagnostics;
use Drift\Errors;

/**
 * 帧内传输后端的两条归属判据（都不碰外部网络：127.0.0.1 上一个没人听的端口）。
 *
 * | 判据 | 挡的退化 |
 * |---|---|
 * | 关窗**就地**摘掉在途项（不等下一次 pump） | 最后一窗关掉后没有下一次 pump ⇒ `inFlight()` 永不归零、handle 留到进程退出 |
 * | 不结算（不 resolve 不 reject） | reject 会撞"未接的失败即 Fatal"；resolve 会让 `then` 跑在死窗里 |
 */
final class CurlMultiTransportTest extends SmokeTestCase
{
    public function testCloseDropsInflightRequestWithoutSettling(): void
    {
        Diagnostics::reset();
        $transport = new CurlMultiTransport();
        $window = new Pipeline();
        $prev = Pipeline::active() ?? Pipeline::current();

        Pipeline::enter($window);

        $settled = null;
        $future = $transport->submit('GET', 'http://127.0.0.1:1/never', ['timeout' => 5.0]);
        $future->then(static function () use (&$settled): void { $settled = 'resolved'; });
        $future->catch(static function () use (&$settled): void { $settled = 'rejected'; });

        check('提交后在途 1', $transport->inFlight() === 1, 'inFlight=' . $transport->inFlight());

        $before = \count(Errors::recentDiagnostics());
        $window->close();

        check('关窗即摘（没有下一次 pump 也一样）', $transport->inFlight() === 0, 'inFlight=' . $transport->inFlight());
        check('不结算：不 resolve 也不 reject', $settled === null && !$future->isDone(),
            'settled=' . var_export($settled, true) . ' done=' . var_export($future->isDone(), true));

        $ring = \array_slice(Errors::recentDiagnostics(), $before);
        check(
            '摘 handle 留 [DX] http/abandoned-inflight（整条请求被放弃，与队列那条不同事）',
            \count($ring) === 1 && \str_contains($ring[0], 'http/abandoned-inflight'),
            \json_encode($ring, \JSON_UNESCAPED_UNICODE),
        );

        Pipeline::enter($prev);

        $this->flushChecks();
    }

    public function testSubmitWithoutOwnerReportsDegradedAndDoesNotCreateDefaultPipeline(): void
    {
        Diagnostics::reset();
        $transport = new CurlMultiTransport();
        $prev = self::swapCurrent(null);

        try {
            $before = \count(Errors::recentDiagnostics());
            $future = $transport->submit('GET', 'http://127.0.0.1:1/never', ['timeout' => 5.0]);

            $ring = \array_slice(Errors::recentDiagnostics(), $before);
            check(
                '无主提交留 [DX] http/submit-without-owner',
                \count($ring) === 1 && \str_contains($ring[0], 'http/submit-without-owner'),
                \json_encode($ring, \JSON_UNESCAPED_UNICODE),
            );
            check('无主提交仍登记在途', $transport->inFlight() === 1, 'inFlight=' . $transport->inFlight());
            check('无主提交不惰性造默认管线（不假装有帧可推进）', Pipeline::active() === null,
                \var_export(Pipeline::active(), true));

            $future->cancel();
            check('取消后摘掉在途项', $transport->inFlight() === 0, 'inFlight=' . $transport->inFlight());
        } finally {
            self::swapCurrent($prev);
        }

        $this->flushChecks();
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
