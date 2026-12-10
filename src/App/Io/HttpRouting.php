<?php
declare(strict_types=1);

namespace Drift\App\Io;

/**
 * 一条请求走哪个后端的**策略**：帧内 curl_multi，还是进程池里的 `HttpRequestJob`。
 *
 * ★ 单独一个值对象，不散在门面里：阈值（多大算大）、判据（multipart 一律走池）、
 *   墙钟余量（worker 启动/收尾）是同一条策略的三面，分开写就会各自漂
 *   （门面里曾用字面量 `10.0` 复写 `Http::DEFAULT_TIMEOUT_S`，改默认值不生效）。
 * ★ 也为了让测试能把阈值调到 0：原来的 `AsyncHttp::INLINE_BODY_LIMIT` 是 `const`，
 *   看着像旋钮、其实拧不动，验"大请求路径"只能造 64KB 的 body。
 *
 * @api
 */
final readonly class HttpRouting
{
    /** 默认阈值（64KB：帧内只放得下小 JSON） */
    public const int DEFAULT_INLINE_LIMIT = 64 * 1024;

    /**
     * worker 墙钟比 HTTP 超时多出的余量（毫秒）：进程启动 + 收尾 + 回程。
     * 与上传类 Job 的 `TIMEOUT_MARGIN` 同口径 —— 用户设 `timeout=60` 时不能被默认 30s 误杀。
     */
    public const int WORKER_TIMEOUT_MARGIN_MS = 10_000;

    public function __construct(private int $inlineLimit = self::DEFAULT_INLINE_LIMIT)
    {
    }

    /**
     * multipart 或 body 超过阈值 ⇒ 走进程池。
     *
     * @param array<string, mixed> $opts `Http::request()` 的 opts
     */
    public function needsWorker(array $opts): bool
    {
        if (isset($opts['fields']) || isset($opts['files'])) {
            return true;
        }
        $body = $opts['body'] ?? '';

        return \is_string($body) && \strlen($body) > $this->inlineLimit;
    }

    /**
     * 这条请求在进程池里的墙钟上限（毫秒）。
     *
     * @param array<string, mixed> $opts `Http::request()` 的 opts
     */
    public function workerTimeoutMs(array $opts): int
    {
        $timeout = (float) ($opts['timeout'] ?? Http::DEFAULT_TIMEOUT_S);

        return (int) \ceil($timeout * 1000.0) + self::WORKER_TIMEOUT_MARGIN_MS;
    }
}
