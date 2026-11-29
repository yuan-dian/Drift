<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Docs;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\DevTools\Session\Query;

/**
 * 概念文档的闭合判据：`debug-model.md` 说的域，必须是 `Query` 真实持有的那些。
 *
 * 为什么不用"数量一致"：散文里的数字（"二十三个查询"）会在加查询时静默过期，
 * 而过期的数字比没有数字更糟——读者会以为漏读了一节。所以文档只列清单，
 * 判据让清单与代码对齐；数量交给 `drift debug capabilities` 自报。
 */
final class ModelDocTest extends SmokeTestCase
{
    private const string DOC = 'docs/concepts/debug-model.md';

    public function testDomainTableListsExactlyTheQueriesQueryHolds(): void
    {
        $doc = $this->read();

        // 从 Query 的属性声明取域类：这是"谁在读记录"的唯一事实。
        $declared = [];
        \preg_match_all('/private readonly (\w+Query) \$/', $doc ? $this->source() : '', $m);
        foreach ($m[1] as $class) {
            $declared[] = $class;
        }
        \sort($declared);
        check('确实从 Query 取到了域类', \count($declared) >= 5, \implode(',', $declared));

        // 文档表格里每一行第三列是域类，形如 `CausalQuery`。
        \preg_match_all('/^\| [^|]+ \| `(\w+Query)` \|/m', $doc, $rows);
        $listed = $rows[1];
        \sort($listed);

        check(
            'debug-model.md 的域表与 Query 持有的域一致',
            $listed === $declared,
            '文档缺: ' . \implode(',', \array_diff($declared, $listed))
            . ' | 文档多: ' . \implode(',', \array_diff($listed, $declared)),
        );
        $this->flushChecks();
    }

    public function testDocDoesNotHardcodeQueryCounts(): void
    {
        $doc = $this->read();

        // 数字一旦写进散文就会漂（曾经写"二十三个"，实际 29 个规格）。
        $hits = [];
        foreach (['二十三个', '二十三', '二十四个', '十个查询'] as $bad) {
            if (\str_contains($doc, $bad)) {
                $hits[] = $bad;
            }
        }
        check('概念文档不写死查询数量', $hits === [], \implode(' ', $hits));
        $this->flushChecks();
    }

    private function read(): string
    {
        $path = \dirname(__DIR__, 3) . '/' . self::DOC;
        $text = @\file_get_contents($path);
        self::assertIsString($text, self::DOC . ' 读不到');

        return $text;
    }

    private function source(): string
    {
        $file = (new \ReflectionClass(Query::class))->getFileName();
        self::assertIsString($file);
        $code = @\file_get_contents($file);
        self::assertIsString($code);

        return $code;
    }
}
