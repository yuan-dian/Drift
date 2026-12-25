<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Verify;

use PHPUnit\Framework\TestCase;

require_once \dirname(__DIR__, 3) . '/tools/ci/budget-gate.php';

/**
 * 性能与包体预算门的判据自证（`tools/ci/budget-gate.php`）。
 *
 * ★ 每个变异用例回答「什么改动会让它报红」：不靠真的往 `src/` 塞大文件或改框架
 *   来触发，而是直接给纯比对函数注入变异值，确保判据不是空话。
 * ★ 最后一条把入库基线与真实采集对上，防止基线悄悄落后于实现、把门熬成失明。
 */
final class BudgetGateTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function cleanActual(): array
    {
        return [
            'version' => BUDGET_GATE_VERSION,
            'idle' => [
                'frames' => 12,
                'rebuiltDelta' => 0,
                'layoutDelta' => 0,
                'paintRunDelta' => 0,
                'settleRunDelta' => 0,
                'paintSkipDelta' => 12,
                'settleSkipDelta' => 12,
            ],
            'scenarios' => [
                'synthetic:10' => ['nodes' => 43, 'boxes' => 43, 'layoutRecount' => 42],
                'synthetic:40' => ['nodes' => 163, 'boxes' => 163, 'layoutRecount' => 162],
            ],
            'footprint' => [
                'srcPhpFiles' => 650,
                'srcPhpBytes' => 4375279,
                'cppSrcFiles' => 35,
                'cppSrcBytes' => 569778,
            ],
        ];
    }

    public function testCleanBaselinePasses(): void
    {
        $clean = self::cleanActual();
        self::assertSame([], budgetGateEvaluate($clean, $clean));
    }

    public function testIdleRebuildRegressionIsCaught(): void
    {
        $actual = self::cleanActual();
        $actual['idle']['rebuiltDelta'] = 1;
        $fail = budgetGateEvaluate($actual, self::cleanActual());
        self::assertContains('idle.rebuiltDelta 期望 0，实得 1 —— 空闲帧空转 / 空画 / 空推语义', $fail);
    }

    public function testIdleMissingPaintSkipIsCaught(): void
    {
        $actual = self::cleanActual();
        $actual['idle']['paintSkipDelta'] = 10;
        $fail = budgetGateEvaluate($actual, self::cleanActual());
        self::assertCount(1, $fail);
        self::assertStringContainsString('idle.paintSkipDelta 期望 12，实得 10', $fail[0]);
    }

    public function testScenarioNodeGrowthIsCaught(): void
    {
        $actual = self::cleanActual();
        $actual['scenarios']['synthetic:40']['nodes'] = 164;
        $fail = budgetGateEvaluate($actual, self::cleanActual());
        self::assertCount(1, $fail);
        self::assertStringContainsString('scenarios.synthetic:40.nodes 基线 163，实得 164', $fail[0]);
    }

    public function testScenarioLayoutRecountDropIsCaught(): void
    {
        $actual = self::cleanActual();
        $actual['scenarios']['synthetic:10']['layoutRecount'] = 1;
        $fail = budgetGateEvaluate($actual, self::cleanActual());
        self::assertCount(1, $fail);
        self::assertStringContainsString('scenarios.synthetic:10.layoutRecount', $fail[0]);
    }

    public function testScenarioRemovalIsCaught(): void
    {
        $actual = self::cleanActual();
        unset($actual['scenarios']['synthetic:40']);
        $fail = budgetGateEvaluate($actual, self::cleanActual());
        self::assertCount(3, $fail, '少一档场景时该档三个字段都应报漂移');
    }

    public function testFootprintByteGrowthIsCaught(): void
    {
        $actual = self::cleanActual();
        $actual['footprint']['srcPhpBytes'] += 1024;
        $fail = budgetGateEvaluate($actual, self::cleanActual());
        self::assertCount(1, $fail);
        self::assertStringContainsString('footprint.srcPhpBytes', $fail[0]);
    }

    public function testStaleBaselineVersionIsCaught(): void
    {
        $baseline = self::cleanActual();
        $baseline['version'] = BUDGET_GATE_VERSION - 1;
        self::assertStringContainsString('基线版本不匹配', budgetGateEvaluate(self::cleanActual(), $baseline)[0]);
    }

    /** 行尾归一：CRLF 与 LF 的同一份源码必须数出相同字节，三平台检出才不漂移。 */
    public function testFootprintNormalizesLineEndings(): void
    {
        $dir = \sys_get_temp_dir() . '/drift-budget-gate-' . \getmypid();
        \mkdir($dir, 0777, true);
        try {
            \file_put_contents($dir . '/a.php', "<?php\n\$a = 1;\n");
            \file_put_contents($dir . '/b.php', "<?php\r\n\$a = 1;\r\n");
            $foot = budgetGateFootprint($dir, ['php']);
            self::assertSame(2, $foot['files']);
            self::assertSame(2 * \strlen("<?php\n\$a = 1;\n"), $foot['bytes']);
        } finally {
            foreach (['a.php', 'b.php'] as $f) {
                @\unlink($dir . '/' . $f);
            }
            @\rmdir($dir);
        }
    }

    /** 入库基线必须与真实采集逐值一致（有意演进须 --update 重录并 review 差异）。 */
    public function testCommittedBaselineMatchesReality(): void
    {
        $root = \dirname(__DIR__, 3);
        $baseline = \json_decode((string) \file_get_contents(budgetGateBaselinePath()), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame([], budgetGateEvaluate(budgetGateCollect($root), $baseline));
    }
}
