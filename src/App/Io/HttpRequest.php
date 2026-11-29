<?php
declare(strict_types=1);

namespace Drift\App\Io;

/**
 * 一次待发请求的描述 —— 中间件的输入与输出。
 *
 * 为什么不直接传 (method, url, opts)：中间件通常只改一处（加一个头、换 URL），
 * 值对象 + `with*` 让它不必知道其余字段。只有 headers 有便捷方法，其余键走
 * `withOpt`，不替调用方猜语义。
 *
 * @api
 */
final readonly class HttpRequest
{
    /** @param array<string, mixed> $opts 与 `Http::request()` 同款 */
    public function __construct(
        public string $method,
        public string $url,
        public array $opts = [],
    ) {
    }

    /** @api */
    public function withMethod(string $method): self
    {
        return new self($method, $this->url, $this->opts);
    }

    /** @api */
    public function withUrl(string $url): self
    {
        return new self($this->method, $url, $this->opts);
    }

    /**
     * 改一个 opts 键（键名仍由 `Http::assertOptsKeys()` 校验）。
     * @api
     */
    public function withOpt(string $key, mixed $value): self
    {
        $opts = $this->opts;
        $opts[$key] = $value;

        return new self($this->method, $this->url, $opts);
    }

    /**
     * 设一个请求头，同名（大小写不敏感）覆盖。
     * @api
     */
    public function withHeader(string $name, string $value): self
    {
        $headers = $this->headersWithout($name);
        $headers[$name] = $value;

        return $this->withOpt('headers', $headers);
    }

    /**
     * 删一个请求头（大小写不敏感）。
     * @api
     */
    public function withoutHeader(string $name): self
    {
        return $this->withOpt('headers', $this->headersWithout($name));
    }

    /** @return array<string, mixed> */
    private function headersWithout(string $name): array
    {
        $headers = $this->opts['headers'] ?? [];
        if (!\is_array($headers)) {
            return [];
        }

        $out = [];
        foreach ($headers as $key => $value) {
            if (\strcasecmp((string) $key, $name) !== 0) {
                $out[$key] = $value;
            }
        }

        return $out;
    }
}
