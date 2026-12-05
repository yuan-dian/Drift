<?php
declare(strict_types=1);

namespace Drift\App\Io;

/**
 * 一次 HTTP 往返的耗时分解。
 *
 * curl 只给「从开始到某事件」的累计量，本类相减成**互斥六段**，加和等于总时长
 * （`balanced()` 自检）。段名与 HAR 的 dns/connect/send/wait/receive 同构，
 * 多一个 `tls`：HAR 把 TLS 藏在 connect 里是历史包袱，而实测 TLS 常是最大头。
 *
 * `redirectMs` 是**重叠项** —— 它已含在 total 内（实测含它加和会超出 total），
 * 只作参考，不参与加和。
 *
 * 分段可空：worker 回传、旧证据包、测试桩都可能只有总时长。此时五段为 `null`
 * 而非 `0` —— `0` 会被读成「这段不耗时」，`null` 才是「没测」。
 *
 * @api
 */
final readonly class HttpTiming
{
    public function __construct(
        public float $totalMs,
        public ?float $dnsMs = null,
        public ?float $connectMs = null,
        public ?float $tlsMs = null,
        public ?float $sendMs = null,
        public ?float $waitMs = null,
        public ?float $downloadMs = null,
        public int $redirects = 0,
        public float $redirectMs = 0.0,
        public bool $connectionReused = false,
        public string $protocol = '',
        public string $remoteIp = '',
    ) {
    }

    /** 只有总时长（未采集分段 / 旧包 / 测试桩） */
    public static function totalOnly(float $totalMs): self
    {
        return new self($totalMs);
    }

    /**
     * 从 curl 的毫秒读数构造。
     *
     * 输入键：dns / connect / appconnect / pretransfer / starttransfer / total /
     * redirect / redirects / numconnects / protocol / ip。
     *
     * 每个差都夹到 0：连接复用、非 TLS、异常中止时 curl 会给倒挂的累计值。
     *
     * @param array<string, mixed> $ms
     */
    public static function fromCurl(array $ms): self
    {
        $dns = (float) ($ms['dns'] ?? 0.0);
        $connect = (float) ($ms['connect'] ?? 0.0);
        $appconnect = (float) ($ms['appconnect'] ?? 0.0);
        $pretransfer = (float) ($ms['pretransfer'] ?? 0.0);
        $starttransfer = (float) ($ms['starttransfer'] ?? 0.0);
        $total = (float) ($ms['total'] ?? 0.0);
        // 非 TLS 时 appconnect 为 0：此时 TLS 段为 0，send 从 connect 起算。
        $handshakeEnd = $appconnect > 0.0 ? $appconnect : $connect;

        return new self(
            totalMs: $total,
            dnsMs: \max(0.0, $dns),
            connectMs: \max(0.0, $connect - $dns),
            tlsMs: $appconnect > 0.0 ? \max(0.0, $appconnect - $connect) : 0.0,
            sendMs: \max(0.0, $pretransfer - $handshakeEnd),
            waitMs: \max(0.0, $starttransfer - $pretransfer),
            downloadMs: \max(0.0, $total - $starttransfer),
            redirects: (int) ($ms['redirects'] ?? 0),
            redirectMs: \max(0.0, (float) ($ms['redirect'] ?? 0.0)),
            connectionReused: (int) ($ms['numconnects'] ?? 1) === 0,
            protocol: (string) ($ms['protocol'] ?? ''),
            remoteIp: (string) ($ms['ip'] ?? ''),
        );
    }

    /** 六段是否都有值（只有总时长的对象为 false） */
    public function segmented(): bool
    {
        return $this->dnsMs !== null;
    }

    /** 六段加和；未分段时为 0 */
    public function sumMs(): float
    {
        if ($this->dnsMs === null || $this->connectMs === null || $this->tlsMs === null
            || $this->sendMs === null || $this->waitMs === null || $this->downloadMs === null) {
            return 0.0;
        }

        return $this->dnsMs + $this->connectMs + $this->tlsMs
            + $this->sendMs + $this->waitMs + $this->downloadMs;
    }

    /** 加和与总时长是否一致（容差吸收浮点与 curl 取整） */
    public function balanced(float $toleranceMs = 0.5): bool
    {
        return $this->segmented() && \abs($this->sumMs() - $this->totalMs) <= $toleranceMs;
    }

    /** 首字节累计（派生量，不存） */
    public function ttfbMs(): ?float
    {
        if (!$this->segmented()) {
            return null;
        }

        return $this->sumMs() - (float) $this->downloadMs;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'totalMs' => $this->totalMs,
            'dnsMs' => $this->dnsMs,
            'connectMs' => $this->connectMs,
            'tlsMs' => $this->tlsMs,
            'sendMs' => $this->sendMs,
            'waitMs' => $this->waitMs,
            'downloadMs' => $this->downloadMs,
            'redirects' => $this->redirects,
            'redirectMs' => $this->redirectMs,
            'connectionReused' => $this->connectionReused,
            'protocol' => $this->protocol,
            'remoteIp' => $this->remoteIp,
        ];
    }

    /** @param array<string, mixed> $raw */
    public static function fromArray(array $raw): self
    {
        $opt = static function (string $key) use ($raw): ?float {
            $value = $raw[$key] ?? null;

            return \is_numeric($value) ? (float) $value : null;
        };

        return new self(
            totalMs: (float) ($raw['totalMs'] ?? 0.0),
            dnsMs: $opt('dnsMs'),
            connectMs: $opt('connectMs'),
            tlsMs: $opt('tlsMs'),
            sendMs: $opt('sendMs'),
            waitMs: $opt('waitMs'),
            downloadMs: $opt('downloadMs'),
            redirects: (int) ($raw['redirects'] ?? 0),
            redirectMs: (float) ($raw['redirectMs'] ?? 0.0),
            connectionReused: (bool) ($raw['connectionReused'] ?? false),
            protocol: (string) ($raw['protocol'] ?? ''),
            remoteIp: (string) ($raw['remoteIp'] ?? ''),
        );
    }
}
