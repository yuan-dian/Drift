<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Verify;

use Drift\Dev\Tests\Verify\KnownRed;
use PHPUnit\Framework\TestCase;

require_once \dirname(__DIR__, 3) . '/tests/Verify/KnownRed.php';

/**
 * 已知红注册表的判据自证（纯函数 + verify 子进程 fail-closed）。
 */
final class KnownRedTest extends TestCase
{
    private const string JUNIT = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<testsuites>
  <testsuite name="CLI" tests="3">
    <testcase name="testPass" class="Demo\Case"/>
    <testcase name="testFail" class="Demo\Case"><failure type="ExpectationFailedException">boom</failure></testcase>
    <testcase name="testError" class="Demo\Case"><error type="Throwable">oops</error></testcase>
  </testsuite>
</testsuites>
XML;

    public function testRegistryReadsDefaultAndPlatformSections(): void
    {
        $file = $this->writeRegistry(
            "[default]\nDemo\\Case::testFail # 墙钟抖动 [card: w-1]\n"
            . "[linux]\nDemo\\Case::testError # Linux _ONLY [card: w-2]\n"
            . "[windows]\nDemo\\Case::testPass # Windows only [card: w-3]\n",
        );
        try {
            $linux = KnownRed::registry($file, 'Linux');
            self::assertSame(['Demo\Case::testFail', 'Demo\Case::testError'], \array_keys($linux));
            self::assertSame('w-2', $linux['Demo\Case::testError']['card']);

            $windows = KnownRed::registry($file, 'Windows');
            self::assertSame(['Demo\Case::testFail', 'Demo\Case::testPass'], \array_keys($windows));
            self::assertSame('Linux _ONLY', $linux['Demo\Case::testError']['reason']);
        } finally {
            @\unlink($file);
        }
    }

    public function testRegistryRejectsMalformedEntries(): void
    {
        $bad = [
            'Demo\Case::testFail # 无卡',
            'Demo\Case::testFail # 无追踪卡 [card: ]',
            'Demo\Case::testFail',
            'not_a_test # 少 :: [card: w-1]',
            "[unknown]\nDemo\\Case::testFail # 未知段 [card: w-1]",
            "Demo\\Case::testFail # 重复 [card: w-1]\nDemo\\Case::testFail # 重复2 [card: w-2]",
            "[default]\nDemo\\Case::testFail # 跨段 [card: w-1]\n[linux]\nDemo\\Case::testFail # 跨段2 [card: w-2]",
        ];
        foreach ($bad as $case) {
            $file = $this->writeRegistry($case . "\n");
            try {
                KnownRed::registry($file, 'Linux');
                self::fail('应拒绝畸形条目：' . $case);
            } catch (\InvalidArgumentException) {
                // 预期：每条畸形都必须 fail-closed
                $this->addToAssertionCount(1);
            } finally {
                @\unlink($file);
            }
        }
        // 跨段重复与当前 OS 无关：Windows 上同样拒绝（[default] 与 [linux] 重叠）
        $file = $this->writeRegistry(
            "[default]\nDemo\\Case::testFail # a [card: w-1]\n[linux]\nDemo\\Case::testFail # b [card: w-2]\n",
        );
        try {
            KnownRed::registry($file, 'Windows');
            self::fail('跨段重复应拒绝');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        } finally {
            @\unlink($file);
        }
    }

    public function testParseJUnitDistinguishesFailureErrorAndPass(): void
    {
        $parsed = KnownRed::parseJUnit(self::JUNIT);
        self::assertSame(['Demo\Case::testFail', 'Demo\Case::testError'], $parsed['failed']);
        self::assertSame(['Demo\Case::testPass'], $parsed['passed']);
        self::assertSame(3, $parsed['total']);
    }

    public function testParseJUnitRejectsEmptyOrMalformed(): void
    {
        foreach (['', '<not-junit/>', '<testsuites><testcase/></testsuites>', '<<<broken'] as $xml) {
            try {
                KnownRed::parseJUnit($xml);
                self::fail('应拒绝畸形 JUnit XML：' . $xml);
            } catch (\InvalidArgumentException) {
                // 预期：畸形 XML 不豁免
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testJudgeAllowsOnlyRegisteredFailures(): void
    {
        $allowed = [
            'Demo\Case::testFail' => ['reason' => '墙钟', 'card' => 'w-1'],
            'Demo\Case::testError' => ['reason' => '墙钟', 'card' => 'w-2'],
        ];
        $failed = ['Demo\Case::testFail', 'Demo\Case::testError'];
        $passed = ['Demo\Case::testPass'];

        $ok = KnownRed::judge($failed, $passed, $allowed, true);
        self::assertTrue($ok['ok']);
        self::assertSame($failed, $ok['knownRed']);
        self::assertSame([], $ok['unexpected']);
        self::assertSame([], $ok['nowGreen']);

        $partial = KnownRed::judge(['Demo\Case::testFail'], $passed, $allowed, false);
        self::assertTrue($partial['ok']);
        self::assertSame([], $partial['nowGreen']);

        $nowGreen = KnownRed::judge([], ['Demo\Case::testPass', 'Demo\Case::testError'], $allowed, true);
        self::assertSame(['Demo\Case::testError'], $nowGreen['nowGreen']);

        // 登记条目根本没跑到 ⇒ 不算已绿（与 SKIP≠通过同源）
        $notRun = KnownRed::judge([], ['Demo\Case::testPass'], $allowed, true);
        self::assertSame([], $notRun['nowGreen']);

        $unexpected = KnownRed::judge(['Demo\Case::testPass'], $passed, $allowed, false);
        self::assertFalse($unexpected['ok']);
        self::assertSame(['Demo\Case::testPass'], $unexpected['unexpected']);
    }

    public function testVerifyRejectsMalformedRegistryFailClosed(): void
    {
        $file = $this->writeRegistry("Demo\\Case::testFail # 缺卡\n");
        try {
            $run = $this->runVerify(['--shard=unit:Logging'], $file);
            self::assertSame(1, $run['code']);
            self::assertStringContainsString('拒绝豁免', $run['out']);
        } finally {
            @\unlink($file);
        }
    }

    public function testVerifyReportsNowGreenForRegisteredPassingTest(): void
    {
        $file = $this->writeRegistry(
            "Drift\\Dev\\Tests\\Unit\\Logging\\LogTest::testThresholdSuppressesBelowLevel # 墙钟 [card: w-1]\n",
        );
        try {
            $run = $this->runVerify(['--shard=unit:Logging', '--full'], $file);
            self::assertSame(0, $run['code']);
            self::assertStringContainsString('NOW GREEN: 删除注册表条目', $run['out']);
        } finally {
            @\unlink($file);
        }
    }

    public function testVerifyJsonUnchangedWhenRegistryEmpty(): void
    {
        $run = $this->runVerify(['--shard=unit:Logging', '--json']);
        self::assertSame(0, $run['code']);
        $data = \json_decode($run['out'], true);
        self::assertIsArray($data);
        self::assertArrayNotHasKey('knownRedNotes', $data);
        self::assertTrue($data['ok']);
    }

    /** 子进程判据固定跑 unit:Logging：跑 unit:Verify 会重新拉起本测试 ⇒ 无限递归 */
    /** @return array{code: int, out: string} */
    private function runVerify(array $args, ?string $redFile = null): array
    {
        $root = \dirname(__DIR__, 3);
        $cmd = [\PHP_BINARY, $root . '/tests/Verify/verify.php', ...$args];
        // ★ Windows 上把 $_ENV + $_SERVER 拼成数组传给 proc_open 会让子 PHP 丢 SYSTEMROOT 等
        //   环境项、curl 扩展启动失败（exit -2）；env=null 继承父进程环境块，仅用 putenv 传覆盖项。
        $previous = \getenv('DRIFT_KNOWN_RED_FILE');
        $set = $redFile !== null;
        if ($set) {
            \putenv('DRIFT_KNOWN_RED_FILE=' . $redFile);
        } else {
            \putenv('DRIFT_KNOWN_RED_FILE');
        }
        try {
            $proc = \proc_open($cmd,
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes, $root, null, ['bypass_shell' => true]);
            \fclose($pipes[0]);
            $out = (string) \stream_get_contents($pipes[1]);
            $err = (string) \stream_get_contents($pipes[2]);
            \fclose($pipes[1]);
            \fclose($pipes[2]);

            return ['code' => \proc_close($proc), 'out' => $out . $err];
        } finally {
            if ($previous === false) {
                \putenv('DRIFT_KNOWN_RED_FILE');
            } else {
                \putenv('DRIFT_KNOWN_RED_FILE=' . $previous);
            }
        }
    }

    private function writeRegistry(string $content): string
    {
        $file = \tempnam(\sys_get_temp_dir(), 'drift-known-red-');
        self::assertNotFalse($file);
        \file_put_contents($file, $content);

        return $file;
    }
}
