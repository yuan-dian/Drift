<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Verify;

use PHPUnit\Framework\TestCase;

/** verify --report：完整 JSON 落盘，stdout 保持可读摘要（CI 日志不再糊成单行）。 */
final class ReportModeTest extends TestCase
{
    public function testReportWritesMachineJsonAndPrintsReadableSummary(): void
    {
        $root = \dirname(__DIR__, 3);
        $file = \tempnam(\sys_get_temp_dir(), 'drift-verify-report-');
        self::assertNotFalse($file);
        try {
            $proc = \proc_open(
                [\PHP_BINARY, $root . '/tests/Verify/verify.php', '--step=theme', '--report=' . $file],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                $root,
                null,
                ['bypass_shell' => true],
            );
            self::assertIsResource($proc);
            \fclose($pipes[0]);
            $out = (string) \stream_get_contents($pipes[1]);
            $err = (string) \stream_get_contents($pipes[2]);
            \fclose($pipes[1]);
            \fclose($pipes[2]);
            self::assertSame(0, \proc_close($proc), $err);

            $data = \json_decode((string) \file_get_contents($file), true);
            self::assertIsArray($data);
            self::assertTrue($data['ok']);
            self::assertCount(1, $data['items']);
            self::assertSame('theme', $data['items'][0]['id']);

            self::assertStringContainsString('ok    theme', $out);
            self::assertStringContainsString($file, $out);
            self::assertStringNotContainsString('"items"', $out);
        } finally {
            @\unlink($file);
        }
    }
}
