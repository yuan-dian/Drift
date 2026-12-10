<?php
declare(strict_types=1);

namespace Drift\App\Io;

use Drift\Debug\Trace;

use Drift\App\HttpRequestJob;
use Drift\App\TaskDispatch;
use Drift\Async\Future;


/**
 * 异步 HTTP 门面 —— 应用侧唯一的异步 HTTP 入口，返回 Future<HttpResponse>。
 *
 * 与阻塞的 `Http` 的关系：`Http` 只能在 Job::run() 里用（worker 进程），本类让
 * UI 侧也能发请求，且两条路径共用 `Http::prepare()` / `Http::finish()` —— 语义
 * （校验 / TLS / 头 / 错误分类）零分叉。
 *
 * ## 自动分流（门面内部决定，应用侧一个 API）
 * - 小请求（无 multipart、body 不超过阈值）→ 帧内 curl_multi：不占 worker、不用配池大小。
 * - 大请求（multipart 或超过阈值）→ 进程池的 `HttpRequestJob`：流式上传的 fd
 *   与进度回调留在 worker，不顶 UI 帧。
 * 阈值（默认 64KB）、判据与墙钟都归 `HttpRouting`（一条策略一个家），这里只问
 * `needsWorker()`。两条路径的完成事件也走同一个归属队列（见 `SettleQueue`）。
 *
 * ## 心智负担
 * 对开发者仍是"`get()` 返回 Future，then / AsyncScope::await 拿 HttpResponse"，
 * 分流与后端选择全在门面内部 —— 不引入第二套协程、不暴露两个客户端类。
 *
 * @api
 */
final class AsyncHttp
{
    private HttpTransport $transport;

    private TaskDispatch $dispatch;

    /** 分流策略（阈值 / 判据 / worker 墙钟）；只读，换它没有消费者 */
    private HttpRouting $routing;

    /** @var list<HttpMiddleware> */
    private array $middleware = [];

    /**
     * @param TaskDispatch $dispatch 大请求分流的提交策略（同步 / 拒绝 / 后台）
     * @param null|HttpTransport $transport 默认 `CurlMultiTransport`；可注入以便单测
     *        或将来切换后端（Swoole 见 `HttpTransport` 接口的裁决说明）
     * @param null|HttpRouting $routing 默认 64KB 阈值；测试传 `new HttpRouting(0)` 可强制走进程池
     * @param null|SettleQueue $settles 进程一份的归属队列（`AppScope::settles()`）；
     *        默认自建一份 —— 只有"手动泵、没有帧宿主"的测试会走到那条默认
     */
    public function __construct(
        TaskDispatch $dispatch,
        ?HttpTransport $transport = null,
        ?HttpRouting $routing = null,
        ?SettleQueue $settles = null,
    ) {
        $this->dispatch = $dispatch;
        $this->transport = $transport ?? new CurlMultiTransport($settles);
        $this->routing = $routing ?? new HttpRouting();
    }

    /** GET（最常用） */
    public function get(string $url, array $opts = []): Future
    {
        return $this->request('GET', $url, $opts);
    }

    /** POST（body 走第二个参数，与 `Http::post()` 同款） */
    public function post(string $url, string $body = '', array $opts = []): Future
    {
        if (isset($opts['body'])) {
            throw new \InvalidArgumentException('AsyncHttp::post() 的 body 走第二个参数，$opts 里不要再给 body');
        }

        return $this->request('POST', $url, $opts + ['body' => $body]);
    }

    /**
     * 通用入口：返回一条 Future<HttpResponse>。
     *
     * opts 与 `Http::request()` 完全同款（见那里），拼错的键同样当场抛。
     *
     * @param array<string, mixed> $opts
     */
    public function request(string $method, string $url, array $opts = []): Future
    {
        // 校验在分流之前：拼错的键与"走哪个后端"无关，门面统一挡下。名单只在 Http 一份。
        Http::assertOptsKeys($opts);
        // onProgress 只在 multipart 有意义（普通 body 是一次性发出的，没有中途观察点）。
        // 门面也挡：否则大 body 非 multipart 会 unset 掉回调、静默没有进度。
        if (isset($opts['onProgress']) && !isset($opts['fields']) && !isset($opts['files'])) {
            throw new \InvalidArgumentException('AsyncHttp：onProgress 只在 multipart（fields / files）时可用 —— 普通 body 没有中途进度');
        }

        $spec = new HttpRequest($method, $url, $opts);
        if ($this->middleware === []) {
            return $this->send($spec);
        }

        // 短路探针：中间件不调 next ⇒ send 不被调用 ⇒ 记一条 mock，不假装真的发了。
        $sent = false;
        $future = $this->runChain($spec, 0, function (HttpRequest $request) use (&$sent): Future {
            $sent = true;

            return $this->send($request);
        });
        if (!$sent) {
            $this->noteMock($spec, $future);
        }

        return $future;
    }

    /**
     * 追加中间件（同一实例；在途请求不受影响，只对之后提交的生效）。
     *
     * 不做"返回新实例"：PumpHost 在 attach 时缓存本实例，换实例会让 submit 与
     * pump 分属两个门面（请求永不结算）——与 setTransport 同一条约束。
     *
     * @api
     */
    public function useMiddleware(HttpMiddleware ...$middleware): self
    {
        foreach ($middleware as $one) {
            $this->middleware[] = $one;
        }

        return $this;
    }

    /** 洋葱模型：index 越界才真正发送；中间件不调 next 就是短路。 */
    private function runChain(HttpRequest $spec, int $index, callable $inner): Future
    {
        if ($index >= \count($this->middleware)) {
            return $inner($spec);
        }
        $next = function (HttpRequest $request) use ($index, $inner): Future {
            return $this->runChain($request, $index + 1, $inner);
        };

        return $this->middleware[$index]->handle($spec, $next);
    }

    /** 真正发送：录制、分流、结算观测 —— 原 request() 的其余部分。 */
    private function send(HttpRequest $request): Future
    {
        $method = $request->method;
        $url = $request->url;
        $opts = $request->opts;

        // 录制器未装时 tap 返回 0 —— 一次静态判断，热路径与三个 tap 同款。
        // ★ 挂在门面唯一入口而不是 HttpTransport 装饰器：worker 路径（multipart /
        //   body > 64KB）根本不走 transport，装饰器会漏掉最常出问题的一类请求。
        //   两条路径都从这里出去，用 Future 的结算观察钩子一次覆盖。
        $worker = $this->routing->needsWorker($opts);
        $requestId = Trace::networkStart($method, $url, $worker ? 'worker' : 'inline');
        // 报文是预算域：默认只记骨架，不读请求 / 响应正文。
        $captureBodies = Trace::subscribes('bodies');
        // 请求体摘要：callable 进不了证据，文件只留名字与字节数（不读上传内容）。
        $requestSummary = $captureBodies ? self::requestSummary($opts) : '';
        // 请求头只随报文一起采（bodies 预算）；脱敏在 NetworkBodyRecord 里做。
        $requestHeaders = $captureBodies ? self::headersArray($opts['headers'] ?? null) : [];

        try {
            $future = $worker
                ? $this->submitWorker($method, $url, $opts, $requestId)
                : $this->transport->submit($method, $url, $opts);
        } catch (\Throwable $error) {
            // submit 同步抛（prepare 期校验 / curl 起不来）时不产生 Future，也就没人会
            //   补 settle；记录已经开了条，这里必须收尾，否则网络面板里那条永远"在途"。
            if ($requestId > 0) {
                Trace::networkSettle($requestId, 0, 0, [], false);
            }

            throw $error;
        }

        if ($requestId > 0) {
            // onSettle 不派生 Future：onProgress 与 Fatal 判据都不受影响。
            // 观察者在 then() 之前跑 ⇒ 结算同帧的 setState 能被记成这条请求的落地。
            $future->onSettle(static function (bool $ok, mixed $payload) use ($requestId, $requestSummary, $captureBodies, $requestHeaders): void {
                if ($payload instanceof HttpResponse) {
                    Trace::networkSettle(
                        $requestId,
                        $payload->status(),
                        \strlen($payload->body()),
                        $payload->timing()->toArray(),
                        $ok,
                    );
                    if ($captureBodies) {
                        Trace::networkBody(
                            $requestId,
                            $requestSummary,
                            $payload->body(),
                            $requestHeaders,
                            $payload->headers(),
                        );
                    }

                    return;
                }
                // 失败路径：payload 是 \Throwable；不记 message（可能含隐私 / 瞬时主机名），
                // 只记"这条请求没成"——骨架要的是对齐，不是错误全文。正文按预算决定。
                Trace::networkSettle($requestId, 0, 0, [], false);
                if ($captureBodies) {
                    Trace::networkBody($requestId, $requestSummary, '', $requestHeaders);
                }
            });
        }

        return $future;
    }

    /**
     * 短路记录：`path` 标 `middleware`，`mock=true`。
     *
     * 不伪装成 inline / worker：回放会把 mock 当真实响应，重放结论就失真了。
     */
    private function noteMock(HttpRequest $request, Future $future): void
    {
        $requestId = Trace::networkStart($request->method, $request->url, 'middleware', true);
        if ($requestId <= 0) {
            return;
        }
        // 短路可能同步结算（Future::resolved），onSettle 会立刻补发。
        $future->onSettle(static function (bool $ok, mixed $payload) use ($requestId): void {
            if ($payload instanceof HttpResponse) {
                Trace::networkSettle($requestId, $payload->status(), \strlen($payload->body()), [], $ok);

                return;
            }
            Trace::networkSettle($requestId, 0, 0, [], false);
        });
    }

    /**
     * 换提交策略（AppScope::setTaskHost 转调）—— 更新**同一实例**。
     *
     * ★ 不换实例是硬约束：PumpHost 在 attach 时缓存门面引用，换实例会让
     *   "submit 走新后端、pump 走旧后端"分叉，Future 永不结算。
     */
    public function setDispatch(TaskDispatch $dispatch): void
    {
        $this->dispatch = $dispatch;
    }

    /**
     * 换传输后端（AppScope::setHttpTransport 转调）—— 同样只换**同一实例**内的后端。
     *
     * ★ 必须在无在途请求时换：旧 multi 里的请求只由旧后端 pump，换掉就挂死。
     */
    public function setTransport(HttpTransport $transport): void
    {
        if ($this->transport->inFlight() > 0) {
            throw new \LogicException('AsyncHttp：还有在途请求，不能换传输后端（旧后端的在途请求将无人 pump）');
        }
        $this->transport = $transport;
    }

    /** 当前传输后端（测试 / devtools 读在途数用） */
    public function transport(): HttpTransport
    {
        return $this->transport;
    }

    /** 每帧推进帧内请求 —— 由 PumpHost 在 PUMP_IO 段调用 */
    public function pump(): void
    {
        $this->transport->pump();
    }

    /** 帧内后端有没有在途请求（hasPolledAsync 用它保持帧时钟上膛） */
    public function inFlight(): int
    {
        return $this->transport->inFlight();
    }

    /**
     * 请求体摘要：进证据的只能是标量文本，不能是 callable / 文件句柄。
     *
     * - 普通 body 原样留下（NetworkBodyRecord 会做 JSON 脱敏与截断）；
     * - multipart 的 fields 留键与标量值，files 只留字段名、路径尾段与字节数——
     *   上传的图片内容不是证据该带的东西，但"上传了哪个文件、多大"是。
     *
     * @param array<string, mixed> $opts
     */
    private static function requestSummary(array $opts): string
    {
        $body = $opts['body'] ?? '';
        if (!isset($opts['fields']) && !isset($opts['files'])) {
            return \is_string($body) ? $body : '';
        }

        $lines = [];
        if (\is_array($opts['fields'] ?? null)) {
            foreach ($opts['fields'] as $key => $value) {
                $lines[] = 'field ' . (string) $key . '=' . (\is_scalar($value) ? (string) $value : '[' . \get_debug_type($value) . ']');
            }
        }
        if (\is_array($opts['files'] ?? null)) {
            foreach ($opts['files'] as $key => $path) {
                $safe = \is_string($path) ? \basename($path) : '[' . \get_debug_type($path) . ']';
                $size = \is_string($path) && \is_file($path) ? \filesize($path) : 0;
                $lines[] = 'file ' . (string) $key . '=' . $safe . ' (' . $size . ' bytes)';
            }
        }

        return \implode("\n", $lines);
    }

    /**
     * `opts['headers']` 拍平成 `string => string`（同名多值用 `, ` 合并）。
     *
     * `Http::prepare()` 允许值是 `list<string>`；证据只存标量文本，所以在这里归一，
     * 而不是让下游猜。
     *
     * @return array<string, string>
     */
    private static function headersArray(mixed $headers): array
    {
        if (!\is_array($headers)) {
            return [];
        }

        $out = [];
        foreach ($headers as $name => $value) {
            $name = (string) $name;
            if ($name === '') {
                continue;
            }
            $out[$name] = \is_array($value)
                ? \implode(', ', \array_map('\strval', $value))
                : (string) $value;
        }

        return $out;
    }

    /** 大请求走进程池，回传 wire 在 then 里重建 HttpResponse / HttpException */
    private function submitWorker(string $method, string $url, array $opts, int $requestId): Future
    {
        // 进度回调的 callable 进不了 args()：job 内部用 JobProgress，UI 侧经
        // Future::onProgress 消费；这里把门面上的回调转接到那条 Future。
        $onProgress = $opts['onProgress'] ?? null;
        unset($opts['onProgress']);

        $future = $this->dispatch->submit(new HttpRequestJob($method, $url, $opts, $this->routing->workerTimeoutMs($opts)));
        if (\is_callable($onProgress)) {
            $future->onProgress($onProgress);
        }
        // ★ 进度观察挂在**根任务**上：Future::onProgress 不沿 then() 传递，
        //   挂在派生 future 上只会得到 derived-chain 诊断且永远收不到进度。
        //   录制器未装时 requestId=0，跳过这次订阅。
        if ($requestId > 0) {
            $future->onProgress(static function (float $fraction) use ($requestId): void {
                Trace::networkProgress($requestId, $fraction);
            });
        }

        return $future->then(static function (mixed $wire): HttpResponse {
            if (!\is_array($wire)) {
                throw new \RuntimeException('HttpRequestJob 回传的不是数组（无法重建 HttpResponse）');
            }
            // HTTP 的失败是一条结论，不是"任务炸了"：job 用 failure 键把它带回来，
            //   这里重建成同一个类，调用方才不会因为 body 跨过阈值就换一种异常。
            if (\is_array($wire['failure'] ?? null)) {
                throw HttpException::fromWire($wire['failure']);
            }
            if (!\is_array($wire['response'] ?? null)) {
                throw new \RuntimeException('HttpRequestJob 回传既无 response 也无 failure（wire 形状与 toWire() 漂了）');
            }

            return HttpResponse::fromWire($wire['response']);
        });
    }
}
