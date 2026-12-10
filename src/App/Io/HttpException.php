<?php
declare(strict_types=1);

namespace Drift\App\Io;

/**
 * `Http` 的失败—— **传输失败**与**非 2xx** 共用一种异常。
 *
 * ```php
 * try {
 *     $data = Http::get($url)->json();
 * } catch (HttpException $e) {
 *     $e->status();   // 404 ⇒ 业务上"这一页没有"；null ⇒ 连不上/超时/证书
 *     $e->url();      // 打的是哪个地址（含 query，重定向后是最末一跳）
 * }
 * ```
 *
 * ## 为什么分成 `status === null` 与 `status !== null` 两档
 *
 * 这两种失败**该被区别对待**，而且区别不在于消息文字：
 *
 * | `status()` | 含义 | 通常怎么处理 |
 * |---|---|---|
 * | `null` | 传输层没拿到响应（DNS 失败 / 连不上 / 超时 / 证书） | 重试有意义；离线提示 |
 * | `404` | 拿到了响应，服务端说没有 | 重试没意义；显示"没有这一页" |
 * | `500` | 拿到了响应，服务端自己错了 | 重试可能有用；把 body 摘要带进日志 |
 *
 * 一个 `\RuntimeException` 就只能靠字符串匹配去分辨这三档 —— 那正是本类存在的理由。
 *
 * ★ **不继承 `Errors` 的任何东西**：`Errors::report()` 那条路是"框架级事故"（Fatal /
 *   Diagnostic），而一次请求失败是**业务常态**。把它报到那里会让真事故淹没在
 *   每页一次的 404 里。
 *
 * @api
 */
final class HttpException extends \RuntimeException
{
    /**
     * @param string $message 人话（含方法、URL、状态码、body 摘要）
     * @param string $url 打出去的地址（便于日志归因）
     * @param int|null $status 非 2xx 时是那个状态码；传输层失败是 `null`
     */
    public function __construct(
        string $message,
        private readonly string $url = '',
        private readonly ?int $status = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * 打出去的地址（跟随重定向时是最后一跳 —— 与 `HttpResponse::url()` 同一口径）
     *
     * @api
     */
    public function url(): string
    {
        return $this->url;
    }

    /**
     * 非 2xx 的状态码；`null` = 没拿到响应（传输层失败）
     *
     * @api
     */
    public function status(): ?int
    {
        return $this->status;
    }

    /**
     * 跨进程 wire —— 只有这三个字段能过 JSON（消息里已含方法/URL/状态码/摘要）。
     *
     * ★ 与 {@see self::fromWire()} 成对：HTTP 失败是**结论**，不是"任务炸了"，
     *   所以它自己带形状穿过 worker 边界，而不是被压成 `Failure`（那会丢掉类型与状态码，
     *   让 `instanceof HttpException` 随请求大小静默失效）。
     * @return array{message: string, url: string, status: null|int}
     * @internal 框架内用
     */
    public function toWire(): array
    {
        return [
            'message' => $this->getMessage(),
            'url' => $this->url,
            'status' => $this->status,
        ];
    }

    /**
     * @param array<string, mixed> $wire {@see self::toWire()} 的形状
     * @throws \RuntimeException 缺字段 / 类型不对（worker 与 UI 是同一份构建，漂了就该当场响）
     * @internal 框架内用
     */
    public static function fromWire(array $wire): self
    {
        foreach (['message', 'url', 'status'] as $key) {
            if (!\array_key_exists($key, $wire)) {
                throw new \RuntimeException('HttpException::fromWire：wire 缺 ' . $key . '（与 toWire() 的形状不再一致）');
            }
        }
        // `status` 合法取值是 `int` 或 `null`（传输层失败）；别的一律不兜底 ——
        //   兜成 null 会造出一条"假的传输失败"。
        $status = $wire['status'];
        if ($status !== null && !\is_int($status)) {
            throw new \RuntimeException('HttpException::fromWire：status 必须是 int 或 null（wire 形状与 toWire() 不一致）');
        }

        return new self(
            (string) $wire['message'],
            (string) $wire['url'],
            $status,
        );
    }
}
