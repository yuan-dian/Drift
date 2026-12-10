<?php
declare(strict_types=1);

namespace Drift\App\Io;

/**
 * 一次 HTTP 响应的**值**对象：状态码、头、体、耗时一起交出，
 * 成功判定交给 `ok()`，解析交给 `json()`。
 * 头名统一小写：HTTP 头名不区分大小写，构造时归一。
 * ★ 头**按值列表存**（`name → list<string>`），折叠只发生在 `headers()` 这个读口：
 *   RFC 7230 只允许"字段定义可合并"的头用 `, ` 拼接，`Set-Cookie` / `WWW-Authenticate`
 *   明确不行 —— 存的时候就合并，等于把一条 `Expires=Wed, 21 Oct…` 切成两半，且取不回来。
 * @api
 */
final class HttpResponse
{
    /**
     * 错误消息里"body 前 N 字"的默认长度。
     * 取 200：够看清服务端回的那句人话，又不让一条异常消息刷成一屏 HTML。
     */
    private const int SNIPPET_CHARS = 200;

    /** @var array<string, list<string>> 头名已小写；同名多值按**出现顺序**保留 */
    private readonly array $headers;

    /**
     * @param int $status HTTP 状态码（0 = 没拿到响应，只有传输层失败才会出现）
     * @param array<string, string|list<string>> $headers 原始头（大小写随便，构造时统一小写）
     * @param string $body 响应体（curl 已解压）
     * @param string $url **最终** URL（跟随重定向后是最后一跳；不跟随则等于入参）
     * @param HttpTiming $timing 耗时分解；只要总时长时用 `HttpTiming::totalOnly()`
     */
    public function __construct(
        private readonly int $status,
        array $headers,
        private readonly string $body,
        private readonly string $url,
        private readonly HttpTiming $timing,
    ) {
        $normalized = [];
        foreach ($headers as $name => $value) {
            $key = \strtolower(\trim((string) $name));
            if ($key === '') {
                continue;
            }
            // 值可以是数组：同名头重复出现是合法的（`Set-Cookie` 是常态）。
            foreach (\is_array($value) ? $value : [$value] as $one) {
                $normalized[$key][] = \trim((string) $one);
            }
        }
        $this->headers = $normalized;
    }

    /**
     * HTTP 状态码（2xx/3xx/4xx/5xx；`0` 只会出现在"自己没有响应"的失败上）
     * @api
     */
    public function status(): int
    {
        return $this->status;
    }

    /**
     * 2xx —— **唯一**该被当成"成功"的区间。
     * ★ 3xx 不算：`Http` 默认不跟随重定向，拿到 3xx 意味着"你要的东西在别处"。
     *   把它当成功会让调用方解析一段空 body 或一段 `<html>Moved</html>`。
     *   要么开 `followRedirects`，要么自己看 `header('location')`。
     * @api
     */
    public function ok(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /**
     * 按名字取头（大小写不敏感），多值按 `", "` 折叠；没有 ⇒ null（**不是**空串 —— 空串是合法值）
     * ★ 不可合并的字段（`Set-Cookie` / `WWW-Authenticate`）用 {@see self::headerAll()}。
     * @api
     */
    public function header(string $name): ?string
    {
        $values = $this->headers[\strtolower(\trim($name))] ?? [];

        return $values === [] ? null : \implode(', ', $values);
    }

    /**
     * 同名头的**全部**值（按出现顺序）。
     *
     * 折叠视图丢失的是"哪一段属于哪一条"：`Set-Cookie: a=1; Expires=Wed, 21 Oct…` 与
     * 第二条 `Set-Cookie: b=2` 合并后，逗号既是值内分隔符也是条目分隔符，解析不回来。
     * @return list<string> 没有该头 ⇒ `[]`
     * @api
     */
    public function headerAll(string $name): array
    {
        return $this->headers[\strtolower(\trim($name))] ?? [];
    }

    /**
     * 全部头（小写键，多值按 `", "` 折叠）—— 给"看一眼 / 记一条"的场合。
     * 要原文用 {@see self::headerAll()}。
     * @return array<string, string>
     * @api
     */
    public function headers(): array
    {
        $out = [];
        foreach ($this->headers as $name => $values) {
            $out[$name] = \implode(', ', $values);
        }

        return $out;
    }

    /**
     * 跨进程 wire（值只能是标量 / 标量数组）。
     *
     * ★ 与 {@see self::fromWire()} 是**一对**：形状只在这里一处声明，worker 与门面不各写一遍。
     * @return array{status: int, headers: array<string, list<string>>, body: string, url: string, timing: array<string, mixed>}
     * @internal 框架内用
     */
    public function toWire(): array
    {
        return [
            'status' => $this->status,
            'headers' => $this->headers,
            'body' => $this->body,
            'url' => $this->url,
            'timing' => $this->timing->toArray(),
        ];
    }

    /**
     * @param array<string, mixed> $wire {@see self::toWire()} 的形状
     * @throws \RuntimeException 缺字段（worker 与 UI 是同一份构建，缺键只可能是代码漂了）
     * @internal 框架内用
     */
    public static function fromWire(array $wire): self
    {
        foreach (['status', 'headers', 'body', 'url', 'timing'] as $key) {
            if (!\array_key_exists($key, $wire)) {
                throw new \RuntimeException('HttpResponse::fromWire：wire 缺 ' . $key . '（与 toWire() 的形状不再一致）');
            }
        }
        if (!\is_array($wire['headers']) || !\is_array($wire['timing'])) {
            // 类型不对也不降级成空头 / 零耗时：那会造出一个"200 空 body"的假响应。
            throw new \RuntimeException('HttpResponse::fromWire：headers / timing 必须是数组（wire 形状与 toWire() 不一致）');
        }

        return new self(
            (int) $wire['status'],
            $wire['headers'],
            (string) $wire['body'],
            (string) $wire['url'],
            HttpTiming::fromArray($wire['timing']),
        );
    }

    /**
     * 原始 body（curl 已解压；编码即服务端给的编码）
     * @api
     */
    public function body(): string
    {
        return $this->body;
    }

    /**
     * 最终 URL（跟随重定向后是最后一跳）—— 日志里要能看出"到底打到了哪"
     * @api
     */
    public function url(): string
    {
        return $this->url;
    }

    /**
     * 端到端毫秒（`CURLINFO_TOTAL_TIME`，由 curl 计）
     * @api
     */
    public function elapsedMs(): float
    {
        return $this->timing->totalMs;
    }

    /**
     * 耗时分解（dns / connect / tls / send / wait / download）。
     * 只有总时长时 `segmented()` 为 false —— 调用方据此区分「没测」与「都是 0」。
     * @api
     */
    public function timing(): HttpTiming
    {
        return $this->timing;
    }

    /**
     * 换 body，返回新值对象 —— 本类 readonly，中间件只能值替换，不能原地改。
     * @api
     */
    public function withBody(string $body): self
    {
        return new self($this->status, $this->headers, $body, $this->url, $this->timing);
    }

    /** @api */
    public function withStatus(int $status): self
    {
        return new self($status, $this->headers, $this->body, $this->url, $this->timing);
    }

    /**
     * 设一个响应头；同名（大小写不敏感）覆盖。
     * @api
     */
    public function withHeader(string $name, string $value): self
    {
        $headers = $this->headers;
        $headers[\strtolower(\trim($name))] = [\trim($value)];

        return new self($this->status, $headers, $this->body, $this->url, $this->timing);
    }

    /** @api */
    public function withUrl(string $url): self
    {
        return new self($this->status, $this->headers, $this->body, $url, $this->timing);
    }

    /** @api */
    public function withTiming(HttpTiming $timing): self
    {
        return new self($this->status, $this->headers, $this->body, $this->url, $timing);
    }

    /**
     * 解析 JSON（关联数组）—— **失败当场抛**，不返回 `null` 让你去猜。
     * ★ 合法的 `null`（body 就是 `null`）**不报错**：那是合法 JSON，只是没有内容。
     * @return mixed 解析结果（数组 / 标量 / null）
     * @throws HttpException body 不是合法 JSON（消息带状态码与前 200 字，够定位）
     * @api
     */
    public function json(): mixed
    {
        $decoded = \json_decode($this->body, true);
        if ($decoded === null && \json_last_error() !== JSON_ERROR_NONE) {
            throw new HttpException(
                \sprintf(
                    'HTTP %d 的响应不是合法 JSON（%s）：%s',
                    $this->status,
                    \json_last_error_msg(),
                    $this->snippet(),
                ),
                $this->url,
                $this->status,
            );
        }

        return $decoded;
    }

    /**
     * body 的一行摘要（压掉换行 + 截断）—— 错误消息里"看得见现场"的那一段。
     * 压换行是必须的：服务端回的 HTML 错误页有几百个换行，原样塞进异常消息
     * 会把日志切成一片一片，反而看不清是哪一条。
     * @api
     */
    public function snippet(int $max = self::SNIPPET_CHARS): string
    {
        $flat = \preg_replace('/\s+/u', ' ', $this->body) ?? $this->body;
        $flat = \trim($flat);
        if ($max <= 0 || \mb_strlen($flat, 'UTF-8') <= $max) {
            return $flat;
        }

        // ★ 按**字符**截断（`mb_substr`）：按字节截会把汉字劈成两半，而这条消息
        //   最终要进 `json_encode`（worker 错误回程）—— 非法 UTF-8 会让整条回复
        //   编码失败，症状是"任务失败"变成"encode failed"。
        return \mb_substr($flat, 0, $max, 'UTF-8') . '…';
    }
}
