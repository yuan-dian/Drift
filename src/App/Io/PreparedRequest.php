<?php
declare(strict_types=1);

namespace Drift\App\Io;

/**
 * 一次 HTTP 请求"配置好、还没执行"的中间态。
 *
 * 把 `Http::request()` 拆成 prepare / execute / finish 三段后，本类携带
 * prepare 的成果：curl handle、头收集器、multipart 清理句柄，以及 finish
 * 需要的请求元数据（方法 / URL / expectOk）。阻塞路径与 curl_multi 异步路径
 * 共用同一个 prepare 与 finish —— HTTP 语义（校验 / TLS / 头解析 / 错误分类）
 * 只留在 `Http` 一处，异步壳不复制任何一个字节。
 *
 * @internal
 */
final class PreparedRequest
{
    /**
     * @param mixed $handle curl handle（PHP 8 的 \CurlHandle 对象；用 mixed 避免
     *        AOT 对扩展类名的解析，调用点就是 curl_* 系列）
     * @param bool $expectOk 非 2xx 是否抛
     * @param null|BodyCollector $body 设了 `maxBytes` / `sink` 才有；否则走 RETURNTRANSFER
     */
    public function __construct(
        public readonly mixed $handle,
        public readonly string $method,
        public readonly string $url,
        public readonly bool $expectOk,
        public readonly HeaderCollector $headers,
        public readonly ?MultipartBody $multipart,
        public readonly ?BodyCollector $body = null,
    ) {
    }

    /** 收尾：关 multipart 与 sink 文件句柄（幂等）—— 提前失败时句柄不会自己吐完 */
    public function close(): void
    {
        $this->multipart?->close();
        $this->body?->close();
    }
}
