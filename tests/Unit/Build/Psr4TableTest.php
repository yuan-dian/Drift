<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Build;

use Drift\Dev\Psr4Table;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * 物理边界表：框架前缀住根清单，示例前缀住各示例自己的清单。
 *
 * 结构判据先于行为判据 —— 没有它，下一次“顺手把 App\ 加回根 composer.json”
 * 会让示例重新变成框架的一部分，而所有功能测试仍然绿。
 */
final class Psr4TableTest extends TestCase
{
    private static function root(): string
    {
        return \dirname(__DIR__, 3);
    }

    #[Test]
    public function testRootManifestDeclaresOnlyFrameworkPrefixes(): void
    {
        $composer = \json_decode(
            (string) \file_get_contents(self::root() . '/composer.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $psr4 = (array) ($composer['autoload']['psr-4'] ?? []);

        foreach (\array_keys($psr4) as $prefix) {
            self::assertStringStartsWith('Drift\\', $prefix, '根清单只许声明框架前缀，实得 ' . $prefix);
        }
        self::assertArrayNotHasKey('App\\Hello\\', $psr4);
    }

    #[Test]
    public function testEveryExampleDeclaresItsOwnManifest(): void
    {
        $manifests = \glob(self::root() . '/examples/*/composer.json') ?: [];
        self::assertCount(5, $manifests);

        foreach ($manifests as $manifest) {
            $dir = \basename(\dirname($manifest));
            $composer = \json_decode(
                (string) \file_get_contents($manifest),
                true,
                512,
                JSON_THROW_ON_ERROR
            );
            $psr4 = (array) ($composer['autoload']['psr-4'] ?? []);

            self::assertSame('project', $composer['type'] ?? null, $dir . ' 应是 project');
            self::assertArrayHasKey('yuan-dian/drift', (array) ($composer['require'] ?? []), $dir . ' 应依赖框架');
            self::assertCount(1, $psr4, $dir . ' 只声明自己的命名空间');
            self::assertArrayHasKey('App\\' . \ucfirst($dir) . '\\', $psr4, $dir . ' 的命名空间应与目录同名');
        }
    }

    #[Test]
    public function testAggregatorCoversEveryExampleNamespace(): void
    {
        $prefixes = Psr4Table::prefixes(self::root());

        foreach (['Hello', 'Showcase', 'Tutorial', 'Users', 'Watermark'] as $name) {
            $prefix = 'App\\' . $name . '\\';
            self::assertArrayHasKey($prefix, $prefixes, $prefix . ' 应进聚合表');
            self::assertContains(
                'examples/' . \strtolower($name) . '/src/',
                $prefixes[$prefix],
                $prefix . ' 应指向示例自己的 src/'
            );
        }

        self::assertContains('examples/hello/bin/', $prefixes['App\\Hello\\']);
        self::assertNotContains('examples/hello/bin/x11/', $prefixes['App\\Hello\\']);
        self::assertNotContains('examples/hello/bin/win32/', $prefixes['App\\Hello\\']);
        foreach ($prefixes as $prefix => $dirs) {
            foreach ($dirs as $dir) {
                self::assertStringNotContainsString('bin/macos/', $dir, $prefix . ' 不应再列不存在的 macos 目录');
            }
        }
    }

    #[Test]
    public function testByDirectoryInvertsTheTable(): void
    {
        $map = Psr4Table::byDirectory(self::root());

        self::assertSame('App\\Hello', $map['examples/hello/src/'] ?? null);
        self::assertSame('Drift\\Dev', $map['tools/'] ?? null);
        self::assertSame('Drift', $map['src/'] ?? null);
    }
}
