<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Debug;

use Drift\DevTools\Debug\NetworkBodyRecord;
use Drift\DevTools\Debug\Redactor;
use Drift\Dev\Tests\Support\SmokeTestCase;

/**
 * 报文头脱敏：按头名整值替换。
 *
 * 钉住一条真会漏的：body 的正则对 `Authorization: Bearer abc123` 只遮住
 * `Bearer`，真凭证留在后面；头必须整值替换。
 */
final class HeaderRedactionTest extends SmokeTestCase
{
    public function testSecretHeadersAreFullyRedacted(): void
    {
        $out = Redactor::scrubHeaders([
            'authorization' => 'Bearer abc123def456',
            'X-Api-Key' => 'k-999',
            'Content-Type' => 'application/json',
            'X-Request-Id' => 'r-1',
        ]);

        check(
            'Authorization 整值遮掉（不是只遮 Bearer）',
            ($out['headers']['authorization'] ?? '') === Redactor::REDACTED,
            (string) ($out['headers']['authorization'] ?? ''),
        );
        check(
            '带前缀的 X-Api-Key 也遮',
            ($out['headers']['X-Api-Key'] ?? '') === Redactor::REDACTED,
            (string) ($out['headers']['X-Api-Key'] ?? ''),
        );
        check(
            '普通头原样保留',
            ($out['headers']['Content-Type'] ?? '') === 'application/json'
            && ($out['headers']['X-Request-Id'] ?? '') === 'r-1',
            \json_encode($out['headers']),
        );
        check('换了 2 处', $out['count'] === 2, 'count=' . $out['count']);

        $this->flushChecks();
    }

    public function testBodyRecordCarriesRedactedHeaders(): void
    {
        $record = NetworkBodyRecord::capture(
            7,
            '{"rows":[]}',
            '{"ok":true}',
            NetworkBodyRecord::MAX_BYTES,
            true,
            ['authorization' => 'Bearer abc123def456', 'accept' => '*/*'],
            ['content-type' => 'application/json'],
        );

        $out = $record->select('both', NetworkBodyRecord::MAX_BYTES);
        check(
            '请求头带出且已脱敏',
            ($out['requestHeaders']['authorization'] ?? '') === Redactor::REDACTED
            && ($out['requestHeaders']['accept'] ?? '') === '*/*',
            \json_encode($out['requestHeaders'] ?? null),
        );
        check(
            '响应头带出',
            ($out['responseHeaders']['content-type'] ?? '') === 'application/json',
            \json_encode($out['responseHeaders'] ?? null),
        );
        check('body 仍按预算给', ($out['requestBody'] ?? '') === '{"rows":[]}', (string) ($out['requestBody'] ?? ''));

        $this->flushChecks();
    }
}
