<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Widget;

use Drift\Widget\Table\TableSpec;
use PHPUnit\Framework\TestCase;

/**
 * A268 分层守卫：渲染只认快照 + `TableHost`，快照里不带闭包。
 *
 * ★ 分支 review 发现这些边界没有任何判据（行为测试全绿但边界可以被悄悄破坏）。
 *   静态判据挡"TableBuilder 反向读状态机"与"快照塞回调"；
 *   反射判据挡"TableSpec 加 Closure 字段"（A268 的前提是快照只装数据）。
 */
final class TableLayeringTest extends TestCase
{
    public function testBuilderOnlyDependsOnSnapshotAndHost(): void
    {
        $code = self::phpCode(__DIR__ . '/../../../src/Widget/Table/TableBuilder.php');

        self::assertStringNotContainsString('TableState', $code);
        self::assertStringContainsString('TableHost', $code);
        self::assertStringContainsString('TableSpec', $code);
    }

    public function testTableHostHasSingleImplementer(): void
    {
        $impls = [];
        foreach (\glob(__DIR__ . '/../../../src/Widget/Table/*.php') ?: [] as $file) {
            $code = self::phpCode($file);
            if (\preg_match('/\bimplements\b[^{]*\bTableHost\b/', $code) === 1) {
                $impls[] = \basename($file);
            }
        }

        self::assertSame(['TableState.php'], $impls);
    }

    public function testSnapshotCarriesNoClosures(): void
    {
        $spec = new \ReflectionClass(TableSpec::class);
        foreach ($spec->getProperties() as $property) {
            $type = $property->getType();
            self::assertStringNotContainsString(
                'Closure',
                (string)($type?->getName() ?? ''),
                'TableSpec::$' . $property->getName() . ' 不应是回调（回调留在 TableHandlers）',
            );
        }
    }

    /** 剥掉注释后的源码（注释里提到 TableState 不算依赖） */
    private static function phpCode(string $file): string
    {
        $src = (string) \file_get_contents($file);
        $code = '';
        foreach (\token_get_all($src) as $token) {
            if (\is_array($token)) {
                if ($token[0] === \T_COMMENT || $token[0] === \T_DOC_COMMENT) {
                    continue;
                }
                $code .= $token[1];
                continue;
            }
            $code .= $token;
        }

        return $code;
    }
}
