<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Build;

use PHPUnit\Framework\TestCase;

/**
 * 构建参数只有一处真相：工程 yml（含它 include 的 base.yml）。
 *
 * `drift-build` 曾经往 tpc 命令行追加 `-O2 -m bin -j 1`，其中 `-j 1` 把并发钉死，
 * 全量构建从分钟级拖到十分钟级；改 yml 也不会生效，因为命令行在覆盖它。
 * 这里直接钉住"脚本只传 --project、可选的 --force，以及 Skia 的 -I / -L"，
 * 防止再开第二份配置源 —— 后者是**环境定位**（包在哪），不是编译策略。
 */
final class DriftBuildCommandTest extends TestCase
{
    public function testScriptDoesNotOverrideBuildFlagsFromYml(): void
    {
        $root = \dirname(__DIR__, 3);
        $src = (string) \file_get_contents($root . '/tools/drift-build.php');

        self::assertStringNotContainsString('--jobs', $src, '并发只归 yml，脚本不再收 --jobs');
        self::assertStringNotContainsString(
            'DRIFT_BUILD_JOBS',
            $src,
            '并发只归 yml，脚本不再用环境变量覆盖',
        );

        $matched = \preg_match('/\$command = \[(.*?)\];/s', $src, $parts);
        self::assertSame(1, $matched, '找不到 tpc 命令装配块');
        $args = (string) ($parts[1] ?? '');

        self::assertStringContainsString("'--project', \$project", $args, '工程文件仍要传给 tpc');
        self::assertStringNotContainsString("'-O", $args, '优化级别不进命令行');
        self::assertStringNotContainsString("'-m'", $args, '构建模式不进命令行');
        self::assertStringNotContainsString("'-j'", $args, '并发数不进命令行');
        self::assertStringContainsString(
            '...skiaArgs($root),',
            $args,
            'Skia 的 -I / -L 是唯一允许的追加：它定位外部包，不是编译策略',
        );
        self::assertStringContainsString(
            "\$command[] = '--force';",
            $src,
            '--full 仍要透传 --force',
        );
    }

    public function testBaseYmlOwnsModeAndJob(): void
    {
        $root = \dirname(__DIR__, 3);
        $base = (string) \file_get_contents($root . '/build/base.yml');

        self::assertMatchesRegularExpression('/^mode:\s*\S+/m', $base, 'base.yml 声明构建模式');
        self::assertMatchesRegularExpression('/^job:\s*\d+/m', $base, 'base.yml 声明并发数');
    }
}
