<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Verify;

use Drift\Dev\Tests\Verify\MutationWitness;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once \dirname(__DIR__, 3) . '/tests/Verify/MutationWitness.php';

/**
 * 变异自证 runner 的自证：killed / survived / error / diagnostic / unclassified 三态，
 * 以及「撤掉机制仍绿 ⇒ 审计红」「未分类会被列出」。
 */
final class MutationWitnessTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = \sys_get_temp_dir() . '/drift-mutation-' . \bin2hex(\random_bytes(4));
        \mkdir($this->root . '/src', 0777, true);
        \mkdir($this->root . '/tests/Demo', 0777, true);
        \file_put_contents($this->root . '/src/Mech.php', "<?php\nreturn 'on';\n");
        \file_put_contents($this->root . '/tests/Demo/MechTest.php', <<<'PHP'
<?php
declare(strict_types=1);

namespace Demo\Tests;

final class MechTest extends \PHPUnit\Framework\TestCase
{
    public function testOn(): void
    {
    }

    public function testBeta(): void
    {
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function handleViaAttribute(): void
    {
    }

    private function helper(): void
    {
    }
}

PHP
        );
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
        parent::tearDown();
    }

    #[Test]
    public function testKilledMutationRestoresSourceAndListsUnclassified(): void
    {
        $calls = [];
        $registry = [
            'files' => ['tests/Demo/MechTest.php'],
            'entries' => [
                [
                    'test' => 'Demo\Tests\MechTest::testOn',
                    'edits' => [['file' => 'src/Mech.php', 'from' => "return 'on';", 'to' => "return 'off';"]],
                ],
                [
                    'test' => 'Demo\Tests\MechTest::testBeta',
                    'diagnostic' => '纯数据表，无源码机制可撤',
                ],
            ],
        ];
        $executor = function (string $id) use (&$calls): int {
            $calls[] = $id;

            return \str_contains((string) \file_get_contents($this->root . '/src/Mech.php'), "'off'") ? 1 : 0;
        };

        $report = MutationWitness::audit($this->root, $registry, $executor);

        self::assertTrue($report['ok'], \implode(' | ', $report['errors']));
        self::assertSame(['Demo\Tests\MechTest::testOn'], $calls, 'diagnostic 不该被执行');
        self::assertSame(['Demo\Tests\MechTest::handleViaAttribute'], $report['unclassified']);
        self::assertSame(1, $report['counts']['killed']);
        self::assertSame(1, $report['counts']['diagnostic']);
        self::assertSame(1, $report['counts']['unclassified']);
        self::assertSame("<?php\nreturn 'on';\n", \file_get_contents($this->root . '/src/Mech.php'), '变异必须还原');
    }

    #[Test]
    public function testSurvivedAndBrokenAnchorFailTheAudit(): void
    {
        $registry = [
            'files' => ['tests/Demo/MechTest.php'],
            'entries' => [
                // 撤掉机制后判据仍绿 ⇒ survived
                [
                    'test' => 'Demo\Tests\MechTest::testOn',
                    'edits' => [['file' => 'src/Mech.php', 'from' => "return 'on';", 'to' => "return 'off';"]],
                ],
                // 锚点找不到 ⇒ error（不能静默跳过）
                [
                    'test' => 'Demo\Tests\MechTest::testBeta',
                    'edits' => [['file' => 'src/Mech.php', 'from' => 'does-not-exist', 'to' => 'x']],
                ],
            ],
        ];

        $report = MutationWitness::audit($this->root, $registry, static fn (string $id): int => 0);

        self::assertFalse($report['ok']);
        self::assertSame('survived', $report['rows'][0]['state']);
        self::assertSame('error', $report['rows'][1]['state']);
        self::assertStringContainsString('锚点出现 0 次', $report['rows'][1]['detail'] ?? '');
        self::assertSame("<?php\nreturn 'on';\n", \file_get_contents($this->root . '/src/Mech.php'));
    }

    #[Test]
    public function testInfraExitCodesAreErrorsNotKills(): void
    {
        $edit = [['file' => 'src/Mech.php', 'from' => "return 'on';", 'to' => "return 'off';"]];
        $registry = [
            'files' => ['tests/Demo/MechTest.php'],
            'entries' => [
                ['test' => 'Demo\Tests\MechTest::testOn', 'edits' => $edit],
                ['test' => 'Demo\Tests\MechTest::testBeta', 'edits' => $edit],
                ['test' => 'Demo\Tests\MechTest::handleViaAttribute', 'edits' => $edit],
            ],
        ];
        $codes = [
            'Demo\Tests\MechTest::testOn' => 124,
            'Demo\Tests\MechTest::testBeta' => 127,
            'Demo\Tests\MechTest::handleViaAttribute' => 2,
        ];

        $report = MutationWitness::audit($this->root, $registry, static fn (string $id): int => $codes[$id]);

        self::assertFalse($report['ok']);
        self::assertSame(1, $report['counts']['killed'], 'PHPUnit 的 2=测试异常，是有效 killed');
        self::assertSame(2, $report['counts']['error'], '超时 / 起不来不能算 killed');
        self::assertSame('error', $report['rows'][0]['state']);
        self::assertSame('error', $report['rows'][1]['state']);
        self::assertSame('killed', $report['rows'][2]['state']);
        foreach (\array_slice($report['rows'], 0, 2) as $row) {
            self::assertStringContainsString('没跑起来', $row['detail'] ?? '');
        }
        self::assertSame("<?php\nreturn 'on';\n", \file_get_contents($this->root . '/src/Mech.php'));
    }

    #[Test]
    public function testMalformedRegistryIsRejectedBeforeAnyMutation(): void
    {
        $touched = false;
        $registry = [
            'files' => ['tests/Demo/MechTest.php'],
            'entries' => [
                [
                    'test' => 'Demo\Tests\MechTest::testOn',
                    'edits' => [['file' => 'outside/Mech.php', 'from' => 'a', 'to' => 'b']],
                ],
                [
                    'test' => 'Demo\Tests\MechTest::testOn',
                    'diagnostic' => '重复登记',
                ],
                [
                    'test' => 'Demo\Tests\MechTest::testBeta',
                    'edits' => [['file' => 'src/Mech.php', 'from' => "return 'on';", 'to' => "return 'off';"]],
                    'diagnostic' => '两者不能同时有',
                ],
                [
                    'test' => 'Demo\Tests\MechTest::testGone',
                    'diagnostic' => '不在受检文件',
                ],
            ],
        ];

        $report = MutationWitness::audit($this->root, $registry, static function (string $id) use (&$touched): int {
            $touched = true;

            return 1;
        });

        self::assertFalse($report['ok']);
        self::assertFalse($touched, '注册表畸形时不该执行任何变异');
        self::assertSame("<?php\nreturn 'on';\n", \file_get_contents($this->root . '/src/Mech.php'));
        self::assertNotSame([], $report['errors']);
        self::assertStringContainsString('Demo\Tests\MechTest::testBeta', \implode(' | ', $report['errors']));
    }

    #[Test]
    public function testMissingEntryForWatchedMethodShowsInUnclassifiedNotFailure(): void
    {
        $registry = ['files' => ['tests/Demo/MechTest.php'], 'entries' => []];
        $report = MutationWitness::audit($this->root, $registry, static fn (string $id): int => 1);

        self::assertTrue($report['ok'], '未分类只列出，默认不算失败（--strict 才收紧）');
        self::assertCount(3, $report['unclassified']);
    }

    private function removeTree(string $dir): void
    {
        if ($dir === '' || !\is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            $file->isDir() ? \rmdir($file->getPathname()) : \unlink($file->getPathname());
        }
        \rmdir($dir);
    }
}
