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
 * ★ `sink` 给了就不在内存里攒 body（此时 `HttpResponse::body()` 为空串），写到同目录
 *   的临时文件 `<target>.part.<pid>.<rand>`；**传输成功由 `Http::finish()` 调 `commit()`
 *   原子替换目标文件**（同 QSaveFile 的临时文件 + commit 模型）。失败只删临时文件，
 *   目标路径不会出现半截内容、已有旧内容也不被截断。
 *
 * @internal 只被 {@see Http::prepare()} 建，`Http::finish()` / `CurlMultiTransport` 读。
 */
final class BodyCollector
{
    private string $body = '';

    /** @var resource|null */
    private $sink = null;

    /** 目标路径（`null` = 没给 sink） */
    private ?string $sinkTarget = null;

    /** 临时文件路径（commit 成功后清空；未提交时由 destructor 兜底删） */
    private ?string $sinkTemp = null;

    /** 是否已提交（成功后 destructor 不再删临时文件） */
    private bool $committed = false;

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
            $tmp = $sinkPath . '.part.' . \getmypid() . '.' . \bin2hex(\random_bytes(4));
            $handle = @\fopen($tmp, 'wb');
            if ($handle === false) {
                throw new \InvalidArgumentException('Http：sink 打不开写入目标：' . $sinkPath);
            }
            $this->sink = $handle;
            $this->sinkTemp = $tmp;
            $this->sinkTarget = $sinkPath;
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

    /** 关 sink 文件句柄（幂等；不删临时文件 —— 由 commit()/discard()/析构处理） */
    public function close(): void
    {
        if ($this->sink !== null) {
            @\fclose($this->sink);
            $this->sink = null;
        }
    }

    /**
     * 把临时文件提交到目标路径（原子替换）；返回 false = 落盘失败（无 sink 时恒 true）。
     *
     * ★ 由 `Http::finish()` 在传输成功（errno 0 且未超限/未写失败）后调用 —— 此时
     *   响应体完整，目标文件要么是旧内容、要么是完整新内容，不存在半截态。
     * ★ 调用前可能已经 `close()`（`Http::request()` 的 finally 提前关句柄）：rename
     *   不依赖句柄开着（Windows 上反而必须先关）。
     */
    public function commit(): bool
    {
        if ($this->sinkTarget === null || $this->committed) {
            return true;
        }
        if ($this->overflow || $this->writeFailed) {
            $this->discard();

            return false;
        }

        $this->close();
        $tmp = $this->sinkTemp;
        if ($tmp === null || !\is_file($tmp)) {
            $this->writeFailed = true;

            return false;
        }

        $ok = @\rename($tmp, $this->sinkTarget);
        if (!$ok && \is_file($this->sinkTarget)) {
            // Windows 上目标已存在可能挡住 rename：先删再换（非原子回退）
            @\unlink($this->sinkTarget);
            $ok = @\rename($tmp, $this->sinkTarget);
        }
        if (!$ok) {
            $this->writeFailed = true;
            $this->discard();

            return false;
        }
        $this->committed = true;
        $this->sinkTemp = null;

        return true;
    }

    /** 放弃落盘：关句柄并删临时文件（幂等；目标文件不留半截） */
    public function discard(): void
    {
        $this->close();
        if (!$this->committed && $this->sinkTemp !== null && \is_file($this->sinkTemp)) {
            @\unlink($this->sinkTemp);
        }
        $this->sinkTemp = null;
    }

    /** 未提交就析构（取消 / 提前失败 / 异常退出没走到 finish）⇒ 兜底删临时文件 */
    public function __destruct()
    {
        if (!$this->committed && $this->sinkTemp !== null) {
            $this->discard();
        }
    }
}
