<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Debug;

use Drift\DevTools\View\Network;
use PHPUnit\Framework\TestCase;

/**
 * 网络视图判据：投影层只展示查询层给的事实，不许自己改一个数。
 *
 * 这里防的是"看起来正常的假报告"：脱敏后把原文当原文印出来、裁剪了却不报、
 * 查不到时静默空输出——这些都不报错，但会让读者对错误的数据下结论。
 */
final class NetworkViewTest extends TestCase
{
    public function testSkeletonReportsWindowAndCuts(): void
    {
        $answer = [
            'window' => ['from' => 3, 'to' => 9, 'capacity' => 500],
            'total' => 7,
            'rows' => [
                [
                    'request' => 3, 'method' => 'POST', 'status' => 200, 'bytes' => 42,
                    'elapsedMs' => 18.2, 'startedAtFrame' => 1, 'settledAtFrame' => 2,
                    'path' => '/rows.php', 'initiator' => 'TablePage.php:31',
                ],
            ],
        ];
        $lines = Network::skeleton($answer);
        $text = \implode("\n", $lines);
        self::assertStringContainsString('7 条', $text);
        self::assertStringContainsString('窗口 3..9 / 容量 500', $text);
        self::assertStringContainsString('本次只列 1 条', $text);
        self::assertStringContainsString('#3', $text);
        self::assertStringContainsString('POST', $text);
        self::assertStringContainsString('TablePage.php:31', $text);
        self::assertSame($lines, Network::skeleton($answer), '同样的 answer 必须逐字节相同');
    }

    public function testSkeletonEmptySaysNoRequests(): void
    {
        $lines = Network::skeleton(['window' => [], 'total' => 0, 'rows' => []]);
        self::assertCount(2, $lines);
        self::assertStringContainsString('无请求', $lines[1]);
        self::assertStringNotContainsString('本次只列', $lines[0]);
    }

    public function testTwoKindsOfEmptyAreDifferentSentences(): void
    {
        // "采集开着但没请求"与"根本没采"对读者是相反的动作：一个去看应用，
        // 一个去开采集。都说成「无请求」就是让读者选错下一步。
        $none = Network::skeleton(['window' => ['captured' => true], 'total' => 0, 'rows' => []]);
        $off = Network::skeleton(['window' => ['captured' => false], 'total' => 0, 'rows' => []]);

        self::assertStringContainsString('采集开着', $none[1]);
        self::assertStringNotContainsString('未开启', $none[1]);
        self::assertStringContainsString('未开启网络采集', $off[1]);
        self::assertStringNotContainsString('采集开着', $off[1]);
    }

    public function testSkeletonMarksFailedRequestAsErr(): void
    {
        $lines = Network::skeleton([
            'window' => [], 'total' => 1,
            'rows' => [[
                'request' => 1, 'method' => 'GET', 'status' => 0, 'bytes' => 0,
                'elapsedMs' => 0.0, 'startedAtFrame' => 1, 'settledAtFrame' => 2,
                'path' => '/missing', 'initiator' => 'x',
            ]],
        ]);
        self::assertStringContainsString('ERR', \implode("\n", $lines));
    }

    public function testSkeletonMarksBottleneckColumn(): void
    {
        // 列表只答"慢在哪一段"：有分段就给段名，没有就是 '-'（不能编一个段名）。
        $timing = ['totalMs' => 39.91, 'dnsMs' => 0.2, 'connectMs' => 1.44, 'tlsMs' => 0.0,
            'sendMs' => 0.09, 'waitMs' => 37.89, 'downloadMs' => 0.29];
        $row = [
            'request' => 1, 'method' => 'GET', 'status' => 200, 'bytes' => 10,
            'elapsedMs' => 39.91, 'startedAtFrame' => 1, 'settledAtFrame' => 2,
            'path' => '/x', 'initiator' => 'a.php:1', 'timing' => $timing,
        ];
        $text = \implode("\n", Network::skeleton(['window' => [], 'total' => 1, 'rows' => [$row]]));
        self::assertStringContainsString('瓶颈', $text, '表头要有这一列，否则读者不知道数字是什么');
        self::assertStringContainsString('wait', $text);

        $without = $row;
        $without['timing'] = null;
        $text2 = \implode("\n", Network::skeleton(['window' => [], 'total' => 1, 'rows' => [$without]]));
        self::assertStringContainsString('-', $text2, '未分段不能显示成某个段名');
        self::assertStringNotContainsString('wait', $text2);
    }

    public function testTimingViewPrintsSegmentsAndNotesRedirectOverlap(): void
    {
        $answer = ['rows' => [[
            'request' => 3, 'elapsedMs' => 39.91,
            'timing' => [
                'totalMs' => 39.91, 'dnsMs' => 0.2, 'connectMs' => 1.44, 'tlsMs' => 0.0,
                'sendMs' => 0.09, 'waitMs' => 37.89, 'downloadMs' => 0.29,
                'redirects' => 2, 'redirectMs' => 4.42, 'connectionReused' => false,
                'protocol' => 'HTTP/1.1',
            ],
        ]]];
        $text = \implode("\n", Network::timing($answer));
        self::assertStringContainsString('请求 #3', $text);
        self::assertStringContainsString('39.91ms', $text);
        self::assertStringContainsString('HTTP/1.1', $text);
        self::assertStringContainsString('2 次重定向', $text);
        self::assertStringContainsString('37.89ms', $text, 'wait 段要如实印出来');
        self::assertStringContainsString('不参与分段加和', $text, '重定向是重叠项，必须写明');
        self::assertSame(Network::timing($answer), Network::timing($answer), '纯函数：同样输入逐字节相同');
    }

    public function testTimingViewSaysWhenSegmentsAreMissing(): void
    {
        // 未分段不是"各段都是 0"：那会让读者以为连接与等待都不耗时。
        $answer = ['rows' => [['request' => 7, 'elapsedMs' => 18.2, 'timing' => null]]];
        $lines = Network::timing($answer);
        self::assertCount(1, $lines);
        self::assertStringContainsString('未采集分段', $lines[0]);
        self::assertStringContainsString('18.20ms', $lines[0]);
    }

    public function testBodyShowsMetadataAndRedactedTextVerbatim(): void
    {
        $answer = [
            'found' => true,
            'request' => 5,
            'requestBody' => "{\n  \"user\": \"bob\",\n  \"password\": \"[REDACTED]\"\n}",
            'requestMeta' => ['bytes' => 41, 'truncated' => false, 'redacted' => 1, 'format' => 'json'],
            'responseBody' => '{"rows":[]}',
            'responseMeta' => ['bytes' => 11, 'truncated' => true, 'redacted' => 0, 'format' => 'json'],
            'window' => [],
        ];
        $text = \implode("\n", Network::body($answer));
        self::assertStringContainsString('已脱敏', $text);
        self::assertStringContainsString('json  41 字节  脱敏 1 处  完整', $text);
        self::assertStringContainsString('json  11 字节  脱敏 0 处  已截断', $text);
        self::assertStringContainsString('"user": "bob"', $text, '业务字段必须保留，否则定位不了数据错在哪');
        self::assertStringContainsString('"password": "[REDACTED]"', $text);
        self::assertStringContainsString('    {', $text, '多行 body 必须逐行缩进');
    }

    public function testBodyRespectsPartSelection(): void
    {
        $answer = [
            'found' => true,
            'request' => 5,
            'responseBody' => '{"rows":[]}',
            'responseMeta' => ['bytes' => 11, 'truncated' => false, 'redacted' => 0, 'format' => 'json'],
            'window' => [],
        ];
        $text = \implode("\n", Network::body($answer));
        self::assertStringContainsString('响应', $text);
        self::assertStringNotContainsString('  请求 ', $text);
        self::assertSame(Network::body($answer), Network::body($answer));
    }

    public function testBodyMissIsSpelledOutWithWindow(): void
    {
        foreach (['unknown-request', 'body-not-retained', 'outside-network-window'] as $miss) {
            $lines = Network::body([
                'found' => false, 'request' => 12, 'miss' => $miss,
                'window' => ['from' => 2, 'to' => 9, 'capacity' => 200, 'requests' => 8],
            ]);
            self::assertCount(1, $lines);
            $text = $lines[0];
            self::assertStringContainsString('#12 查不到：' . $miss, $text);
            self::assertStringContainsString('窗口 2..9 / 容量 200，已存 8 条', $text);
        }
    }
}
