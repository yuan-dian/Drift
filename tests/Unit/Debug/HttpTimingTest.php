<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Debug;

use Drift\App\Io\HttpTiming;
use PHPUnit\Framework\TestCase;

/**
 * 耗时分解判据。
 *
 * 核心是一条恒等式：六段加和 == 总时长。任何一段算错（例如把 TLS 算成
 * `appconnect` 而不是差值）都会让加和偏离，这里当场红 —— 这比逐段断言
 * 更能挡住"看起来对"的错误。
 *
 * fixture 取自真实 curl 读数（本地 HTTP / 公网 HTTPS / 两跳重定向），
 * 不是手编的整数：手编数据会掩盖真实世界里的取整与重叠。
 */
final class HttpTimingTest extends TestCase
{
    /** 本地 HTTP，无 TLS（实测） */
    private const LOCAL_HTTP = [
        'dns' => 0.05, 'connect' => 0.65, 'appconnect' => 0.0,
        'pretransfer' => 0.68, 'starttransfer' => 1.35, 'total' => 1.76,
        'redirect' => 0.0, 'redirects' => 0, 'numconnects' => 1,
        'protocol' => 'HTTP/1.1', 'ip' => '127.0.0.1',
    ];

    /** 公网 HTTPS，HTTP/2（实测） */
    private const HTTPS = [
        'dns' => 0.02, 'connect' => 15.86, 'appconnect' => 534.23,
        'pretransfer' => 534.32, 'starttransfer' => 1299.42, 'total' => 1299.46,
        'redirect' => 0.0, 'redirects' => 0, 'numconnects' => 1,
        'protocol' => 'HTTP/2', 'ip' => '93.184.216.34',
    ];

    /** 两跳重定向（实测）：redirect 4.42ms 已含在 total 39.91 内 */
    private const REDIRECTED = [
        'dns' => 0.2, 'connect' => 1.64, 'appconnect' => 0.0,
        'pretransfer' => 1.73, 'starttransfer' => 39.62, 'total' => 39.91,
        'redirect' => 4.42, 'redirects' => 2, 'numconnects' => 3,
        'protocol' => 'HTTP/1.1', 'ip' => '127.0.0.1',
    ];

    public function testSegmentsSumToTotal(): void
    {
        foreach ([self::LOCAL_HTTP, self::HTTPS, self::REDIRECTED] as $raw) {
            $timing = HttpTiming::fromCurl($raw);
            self::assertTrue($timing->balanced(), '六段加和必须等于总时长：' . \json_encode($timing->toArray()));
            self::assertEqualsWithDelta($raw['total'], $timing->sumMs(), 0.01);
        }
    }

    public function testTlsIsTheGapNotTheAbsolute(): void
    {
        // 最常见的算错：tls = appconnect（绝对量）。那样加和会多出一个 connect 段。
        $tls = HttpTiming::fromCurl(self::HTTPS);
        self::assertEqualsWithDelta(534.23 - 15.86, $tls->tlsMs, 0.01);
        self::assertEqualsWithDelta(15.86 - 0.02, $tls->connectMs, 0.01);
        self::assertGreaterThan(500.0, $tls->tlsMs, 'TLS 是这条请求的最大段，应被瓶颈识别出来');
    }

    public function testNonTlsHasZeroTlsSegment(): void
    {
        $plain = HttpTiming::fromCurl(self::LOCAL_HTTP);
        self::assertSame(0.0, $plain->tlsMs, 'appconnect 为 0 时 TLS 段必须是 0，不能是负数');
        self::assertTrue($plain->balanced());
    }

    public function testRedirectTimeIsOverlappingAndExcludedFromSum(): void
    {
        // 实测：含 redirect 的加和 44.33 > total 39.91。把它算进加和会让恒等式失效。
        $redirected = HttpTiming::fromCurl(self::REDIRECTED);
        self::assertSame(2, $redirected->redirects);
        self::assertEqualsWithDelta(4.42, $redirected->redirectMs, 0.01);
        self::assertTrue($redirected->balanced(), 'redirect 不得参与加和');
        self::assertGreaterThan(
            $redirected->totalMs,
            $redirected->sumMs() + $redirected->redirectMs,
            '把 redirect 再加一次会超过总时长 —— 这正是它不能进加和的原因',
        );
    }

    public function testConnectionReuseComesFromZeroNewConnects(): void
    {
        $reused = HttpTiming::fromCurl(['total' => 3.0, 'numconnects' => 0] + self::LOCAL_HTTP);
        self::assertTrue($reused->connectionReused);

        $fresh = HttpTiming::fromCurl(self::LOCAL_HTTP);
        self::assertFalse($fresh->connectionReused, 'numconnects=1 是新建连接');
    }

    public function testInvertedReadingsNeverProduceNegativeSegments(): void
    {
        // curl 在复用连接 / 异常中止时会给倒挂的累计值：段必须夹到 0 而不是负数。
        $timing = HttpTiming::fromCurl([
            'dns' => 20.0, 'connect' => 5.0, 'appconnect' => 3.0,
            'pretransfer' => 2.0, 'starttransfer' => 1.0, 'total' => 10.0,
            'numconnects' => 0,
        ]);
        foreach (['dnsMs', 'connectMs', 'tlsMs', 'sendMs', 'waitMs', 'downloadMs'] as $key) {
            self::assertGreaterThanOrEqual(0.0, $timing->{$key}, $key . ' 不得为负');
        }
    }

    public function testTotalOnlyIsNotTheSameAsAllZeroSegments(): void
    {
        // 未测分段与"各段都是 0"是相反的事实：前者 null，后者 0。
        $bare = HttpTiming::totalOnly(18.2);
        self::assertFalse($bare->segmented());
        self::assertNull($bare->dnsMs);
        self::assertSame(0.0, $bare->sumMs());
        self::assertFalse($bare->balanced(), '只有总时长时不能声称加和成立');
        self::assertNull($bare->ttfbMs());
        self::assertSame(18.2, $bare->totalMs);
    }

    public function testRoundTripKeepsNullsAndNumbers(): void
    {
        $timing = HttpTiming::fromCurl(self::REDIRECTED);
        $back = HttpTiming::fromArray($timing->toArray());
        self::assertSame($timing->toArray(), $back->toArray());

        $bare = HttpTiming::fromArray(HttpTiming::totalOnly(7.5)->toArray());
        self::assertFalse($bare->segmented());
        self::assertSame(7.5, $bare->totalMs);
    }

    public function testTtfbIsDerivedFromSumMinusDownload(): void
    {
        $timing = HttpTiming::fromCurl(self::HTTPS);
        self::assertEqualsWithDelta($timing->sumMs() - $timing->downloadMs, $timing->ttfbMs(), 0.001);
        self::assertEqualsWithDelta(1299.42, $timing->ttfbMs(), 0.01, '首字节应贴近 curl 的 starttransfer');
    }
}
