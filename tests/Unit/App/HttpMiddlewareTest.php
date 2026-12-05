<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\App;

use Drift\App\Io\HttpTiming;
use Drift\App\Io\AsyncHttp;
use Drift\App\Io\HttpMiddleware;
use Drift\App\Io\HttpRequest;
use Drift\App\Io\HttpResponse;
use Drift\App\Io\HttpTransport;
use Drift\App\TaskDispatch;
use Drift\Async\Future;
use Drift\DevTools\Debug\Recorder;
use Drift\DevTools\Session\History;
use Drift\Dev\Tests\Support\SmokeTestCase;

/**
 * 网络中间件：请求改写、响应改写、短路，以及"短路要自报 mock"。
 *
 * 只测门面层 —— Job 里直接调 `Http::get()` 的路径不经过中间件，那是已声明的
 * 边界，不在这里假装覆盖。
 */
final class HttpMiddlewareTest extends SmokeTestCase
{
    public function testEmptyChainIsTransparent(): void
    {
        $transport = new EchoTransport();
        $http = new AsyncHttp(TaskDispatch::sync(), $transport);
        $got = null;
        $http->get('http://e.test/a')->then(static function (HttpResponse $r) use (&$got): void {
            $got = $r;
        });

        check('空链 · 直达 transport', \count($transport->submitted) === 1, '提交数=' . \count($transport->submitted));
        check('空链 · 原样拿到响应', $got instanceof HttpResponse && $got->body() === 'raw',
            $got === null ? 'null' : $got->body());

        $this->flushChecks();
    }

    public function testRequestRewriteReachesTransport(): void
    {
        $transport = new EchoTransport();
        $http = new AsyncHttp(TaskDispatch::sync(), $transport);
        $http->useMiddleware(new AddHeaderMiddleware());

        $http->get('http://e.test/a');

        $sent = $transport->submitted[0] ?? [];
        $headers = $sent['opts']['headers'] ?? [];
        check('请求改写 · 头到了 transport', ($headers['Authorization'] ?? '') === 'Bearer t', \json_encode($headers));
        check('请求改写 · URL 也到了 transport', ($sent['url'] ?? '') === 'http://e.test/a?v=2', (string) ($sent['url'] ?? ''));

        $this->flushChecks();
    }

    public function testResponseRewriteIsVisibleToCaller(): void
    {
        $http = new AsyncHttp(TaskDispatch::sync(), new EchoTransport());
        $http->useMiddleware(new WrapBodyMiddleware());

        $got = null;
        $http->get('http://e.test/a')->then(static function (HttpResponse $r) use (&$got): void {
            $got = $r;
        });

        check('响应改写 · 调用方拿到新 body', $got instanceof HttpResponse && $got->body() === 'wrapped:raw',
            $got === null ? 'null' : $got->body());

        $this->flushChecks();
    }

    public function testShortCircuitSkipsTransport(): void
    {
        $transport = new EchoTransport();
        $http = new AsyncHttp(TaskDispatch::sync(), $transport);
        $http->useMiddleware(new MockMiddleware());

        $got = null;
        $http->get('http://e.test/a')->then(static function (HttpResponse $r) use (&$got): void {
            $got = $r;
        });

        check('短路 · transport 未提交', $transport->submitted === [], '提交数=' . \count($transport->submitted));
        check('短路 · 调用方拿到 mock 响应', $got instanceof HttpResponse && $got->body() === 'mocked',
            $got === null ? 'null' : $got->body());

        $this->flushChecks();
    }

    public function testOnionOrder(): void
    {
        $trace = new Trace();
        $http = new AsyncHttp(TaskDispatch::sync(), new EchoTransport());
        $http->useMiddleware(new TraceMiddleware($trace, 'A'), new TraceMiddleware($trace, 'B'));

        $http->get('http://e.test/a')->then(static function (HttpResponse $r): HttpResponse {
            return $r;
        });

        check('洋葱顺序 · 请求 A→B、响应 B→A', $trace->log === ['A-in', 'B-in', 'B-out', 'A-out'], \implode(',', $trace->log));

        $this->flushChecks();
    }

    public function testShortCircuitRecordsMock(): void
    {
        $recorder = Recorder::install();
        $history = new History($recorder);
        try {
            $http = new AsyncHttp(TaskDispatch::sync(), new EchoTransport());
            $http->useMiddleware(new MockMiddleware());

            $recorder->beginFrame(0.0);
            $http->get('https://api.example.com/mock');
            $recorder->endFrame([], 0.0);

            $rows = $history->networkRows();
            check('短路 · 记了一条请求', \count($rows) === 1, '请求数=' . \count($rows));
            $row = $rows[0] ?? null;
            check(
                '短路 · 标 mock 与 middleware',
                $row !== null && $row->mock === true && $row->path === 'middleware',
                $row === null ? 'null' : \json_encode(['mock' => $row->mock, 'path' => $row->path]),
            );
        } finally {
            Recorder::uninstall();
        }

        $this->flushChecks();
    }
}

/** 立刻结算的传输后端：让"响应改写"能在同帧验证。 */
final class EchoTransport implements HttpTransport
{
    /** @var list<array{method: string, url: string, opts: array<string, mixed>}> */
    public array $submitted = [];

    public function submit(string $method, string $url, array $opts): Future
    {
        $this->submitted[] = ['method' => $method, 'url' => $url, 'opts' => $opts];

        return Future::resolved(new HttpResponse(200, ['x-echo' => '1'], 'raw', $url, HttpTiming::totalOnly(1.0)));
    }

    public function pump(): void
    {
    }

    public function inFlight(): int
    {
        return 0;
    }
}

/** 请求改写：加鉴权头 + 追加查询参数。 */
final class AddHeaderMiddleware implements HttpMiddleware
{
    public function handle(HttpRequest $request, callable $next): Future
    {
        return $next($request
            ->withHeader('Authorization', 'Bearer t')
            ->withUrl($request->url . '?v=2'));
    }
}

/** 响应改写：包一层 body，验证 readonly 重建。 */
final class WrapBodyMiddleware implements HttpMiddleware
{
    public function handle(HttpRequest $request, callable $next): Future
    {
        return $next($request)->then(static function (HttpResponse $response): HttpResponse {
            return $response->withBody('wrapped:' . $response->body());
        });
    }
}

/** 短路：不调 next，直接返回 mock 响应。 */
final class MockMiddleware implements HttpMiddleware
{
    public function handle(HttpRequest $request, callable $next): Future
    {
        return Future::resolved(new HttpResponse(200, [], 'mocked', $request->url, HttpTiming::totalOnly(0.0)));
    }
}

/** 记录进入 / 退出顺序。 */
final class Trace
{
    /** @var list<string> */
    public array $log = [];
}

/** 洋葱顺序探针。 */
final class TraceMiddleware implements HttpMiddleware
{
    public function __construct(private readonly Trace $trace, private readonly string $name)
    {
    }

    public function handle(HttpRequest $request, callable $next): Future
    {
        $this->trace->log[] = $this->name . '-in';

        return $next($request)->then(function (HttpResponse $response): HttpResponse {
            $this->trace->log[] = $this->name . '-out';

            return $response;
        });
    }
}
