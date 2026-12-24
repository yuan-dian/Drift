<?php
declare(strict_types=1);

namespace Drift\App\Io;

/**
 * 响应体收集器（`Http` 的 `maxBytes` / `sink` 两个选项共用）。
 *
 * ★ 两个选项都没给时不建本对象：既有路径继续 `CURLOPT_RETURNTRANSFER` +
 *   `curl_multi_getcontent`，逐字节不变（不为新选项改热路径）。
 * ★ 给了任一项就走 `CURLOPT_WRITEFUNCTION` 分块收：超 `maxBytes` 时返回 0 让 curl
 *   **当场中止传输**（不是收完整段再判），`overflowed()` 交给 `Http::finish()` 报明确错误。
 * ★ `sink` 给了就边收边写文件，不在内存里攒 body；此时 `HttpResponse::body()` 为空串。
 *
 * @internal 只被 {@see Http::prepare()} 建，`Http::finish()` / `CurlMultiTransport` 读。
 */
final class BodyCollector
{
    private string $body = '';

    /** @var resource|null */
    private $sink = null;

    private int $bytes = 0;

    private bool $overflow = false;

    private bool $writeFailed = false;

    /**
     * @param int $maxBytes 0 = 不限
     * @throws \InvalidArgumentException sink 打不开
     */
    public function __construct(private readonly int $maxBytes, ?string $sinkPath)
    {
        if ($sinkPath !== null) {
            $handle = @\fopen($sinkPath, 'wb');
            if ($handle === false) {
                throw new \InvalidArgumentException('Http：sink 打不开写入目标：' . $sinkPath);
            }
            $this->sink = $handle;
        }
    }

    /**
     * `CURLOPT_WRITEFUNCTION` 的回调体：返回消费掉的字节数；返回 0 让 curl 中止传输。
     *
     * @internal
     */
    public function ingest(string $chunk): int
    {
        $length = \strlen($chunk);
        $this->bytes += $length;

        if ($this->maxBytes > 0 && $this->bytes > $this->maxBytes) {
            $this->overflow = true;

            return 0;
        }

        if ($this->sink !== null) {
            $written = @\fwrite($this->sink, $chunk);
            if ($written === false || $written !== $length) {
                $this->writeFailed = true;

                return 0;   // 落盘失败 ⇒ 中止（不静默丢字节）
            }

            return $length;
        }

        $this->body .= $chunk;

        return $length;
    }

    public function overflowed(): bool
    {
        return $this->overflow;
    }

    public function writeFailed(): bool
    {
        return $this->writeFailed;
    }

    public function maxBytes(): int
    {
        return $this->maxBytes;
    }

    /** 已收到的字节数（含触发超限的那一块） */
    public function bytes(): int
    {
        return $this->bytes;
    }

    public function body(): string
    {
        return $this->body;
    }

    /** 关 sink 文件句柄（幂等） */
    public function close(): void
    {
        if ($this->sink !== null) {
            @\fclose($this->sink);
            $this->sink = null;
        }
    }
}
