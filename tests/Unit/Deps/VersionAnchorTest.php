<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Deps;

use Drift\Dev\Tests\Support\SmokeTestCase;

require_once \dirname(__DIR__, 3) . '/tools/version.php';

/**
 * `driftVersionCheck()` 的 Skia 锚点对账。
 *
 * `provenance` 是 `skiaRevision` 的函数，两处各存一份就是为了能对账：
 * 只改一边（比如 pin 了 commit 却留着 `legacy`）等于谎报来源，
 * 而此刻版本、tag、SHA256 那些判据全都是绿的。
 */
final class VersionAnchorTest extends SmokeTestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = \sys_get_temp_dir() . '/drift-version-' . \bin2hex(\random_bytes(4));
        \mkdir($this->root . '/src/Core', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (['VERSION', 'DEPS_VERSION', 'SKIA_REVISION', 'deps.lock.json', 'CHANGELOG.md', 'README.md', 'src/Core/Version.php'] as $f) {
            @\unlink($this->root . '/' . $f);
        }
        @\rmdir($this->root . '/src/Core');
        @\rmdir($this->root . '/src');
        @\rmdir($this->root);
        parent::tearDown();
    }

    /** 造一棵最小的锚点树：只包含 `driftVersionCheck()` 会读的文件 */
    private function seed(string $rev, string $provenance): void
    {
        $version = '0.1.0-preview.1';
        $hash = \str_repeat('a', 64);

        \file_put_contents($this->root . '/VERSION', $version . "\n");
        \file_put_contents($this->root . '/DEPS_VERSION', "deps-v1\n");
        \file_put_contents($this->root . '/SKIA_REVISION', $rev . "\n");
        \file_put_contents($this->root . '/CHANGELOG.md', "## v{$version}\n");
        \file_put_contents(
            $this->root . '/README.md',
            "| [`VERSION`](VERSION) | 框架版本 | `{$version}` |\n"
                . "| [`DEPS_VERSION`](DEPS_VERSION) | 配套二进制依赖包 tag | `deps-v1` |\n" . $hash . "\n",
        );
        \file_put_contents(
            $this->root . '/src/Core/Version.php',
            "<?php\npublic const string VERSION = '{$version}';\npublic const string DEPS_TAG = 'deps-v1';\n",
        );
        \file_put_contents($this->root . '/deps.lock.json', (string) \json_encode([
            'driftVersion' => $version,
            'depsTag' => 'deps-v1',
            'skiaRevision' => $rev,
            'provenance' => $provenance,
            'sha256' => $hash,
        ]));
    }

    /** @return string 全部错误拼成一行，方便断言目标错误在不在 */
    private function errors(): string
    {
        return \implode("\n", \driftVersionCheck($this->root)['errors']);
    }

    public function testPinnedRevisionRejectsLegacyProvenance(): void
    {
        $this->seed(\str_repeat('a', 40), 'legacy');

        check(
            '版本锚点 · pin 了 commit 却标 legacy 要报红（等于谎报来源）',
            \str_contains($this->errors(), 'provenance 应为 ci'),
            $this->errors(),
        );
        $this->flushChecks();
    }

    public function testUnpinnedRejectsCiProvenance(): void
    {
        $this->seed('unpinned', 'ci');

        check(
            '版本锚点 · unpinned 却标 ci 要报红（没有 commit 就没有 ci 重建）',
            \str_contains($this->errors(), 'provenance 应为 legacy'),
            $this->errors(),
        );
        $this->flushChecks();
    }

    public function testMultiPlatformLockRejectsMissingPlatform(): void
    {
        $this->seed(\str_repeat('a', 40), 'ci');
        \file_put_contents($this->root . '/DEPS_VERSION', "deps-v2\n");
        \file_put_contents(
            $this->root . '/src/Core/Version.php',
            \str_replace("DEPS_TAG = 'deps-v1'", "DEPS_TAG = 'deps-v2'", (string) \file_get_contents($this->root . '/src/Core/Version.php')),
        );
        // README 的哈希块按「# <平台 id> + 哈希」成对解析（sync-lock-anchors 整段重写的那段）。
        \file_put_contents(
            $this->root . '/README.md',
            "| [`VERSION`](VERSION) | 框架版本 | `0.1.0-preview.1` |\n"
                . "| [`DEPS_VERSION`](DEPS_VERSION) | 配套二进制依赖包 tag | `deps-v2` |\n"
                . "```text\n# win-x64\n" . \str_repeat('a', 64) . "\n```\n",
        );
        \file_put_contents($this->root . '/deps.lock.json', (string) \json_encode([
            'driftVersion' => '0.1.0-preview.1',
            'depsTag' => 'deps-v2',
            'skiaRevision' => \str_repeat('a', 40),
            'provenance' => 'ci',
            'schema' => 2,
            'sha256' => \str_repeat('a', 64),
            'platforms' => [
                'win-x64' => [
                    'asset' => 'drift-deps-win-x64.zip',
                    'sha256' => \str_repeat('a', 64),
                ],
            ],
        ]));

        $errors = $this->errors();
        check(
            '版本锚点 · deps-v2 缺 linux-x64 资产必须报红（半份锁不能发版）',
            \str_contains($errors, '缺平台 linux-x64'),
            $errors,
        );
        $this->flushChecks();
    }

    /**
     * 同一份「缺 macOS」的锁：deps-v2 下合法，deps-v3 下必须红。
     *
     * 平台表里 macOS 早就有一行，但它自 deps-v3 起才随包发布 —— 若判据按
     * "表里全部平台"算，这条锁在 deps-v2 下也会红（发不出去）；若按"锁里有什么"
     * 算，deps-v3 少一个平台也不响（半份锁照样发）。两个方向都得咬。
     */
    public function testMacosJoinsAssetSetAtDepsV3(): void
    {
        $this->seed(\str_repeat('a', 40), 'ci');
        $hash = \str_repeat('a', 64);
        $lock = static fn (string $tag): string => (string) \json_encode([
            'driftVersion' => '0.1.0-preview.1',
            'depsTag' => $tag,
            'skiaRevision' => \str_repeat('a', 40),
            'provenance' => 'ci',
            'schema' => 2,
            'sha256' => $hash,
            'platforms' => [
                'linux-x64' => ['asset' => 'drift-deps-linux-x64.zip', 'sha256' => $hash],
                'win-x64' => ['asset' => 'drift-deps-win-x64.zip', 'sha256' => $hash],
            ],
        ]);

        $use = function (string $tag) use ($hash): void {
            \file_put_contents($this->root . '/DEPS_VERSION', $tag . "\n");
            \file_put_contents(
                $this->root . '/src/Core/Version.php',
                "<?php\npublic const string VERSION = '0.1.0-preview.1';\npublic const string DEPS_TAG = '{$tag}';\n",
            );
            \file_put_contents(
                $this->root . '/README.md',
                "| [`VERSION`](VERSION) | 框架版本 | `0.1.0-preview.1` |\n"
                    . "| [`DEPS_VERSION`](DEPS_VERSION) | 配套二进制依赖包 tag | `{$tag}` |\n"
                    . "```text\n# win-x64\n{$hash}\n# linux-x64\n{$hash}\n```\n",
            );
        };

        $use('deps-v2');
        \file_put_contents($this->root . '/deps.lock.json', $lock('deps-v2'));
        $v2 = $this->errors();
        check(
            '版本锚点 · deps-v2 的锁没有 macOS 不算缺口（那时它还没随包发布）',
            !\str_contains($v2, 'macos-arm64'),
            $v2,
        );

        $use('deps-v3');
        \file_put_contents($this->root . '/deps.lock.json', $lock('deps-v3'));
        $v3 = $this->errors();
        check(
            '版本锚点 · 升到 deps-v3 后同一份锁必须报缺 macOS（半份锁不许发）',
            \str_contains($v3, '缺平台 macos-arm64'),
            $v3,
        );

        $this->flushChecks();
    }
    public function testReadmeVersionRowMustMatch(): void
    {
        $this->seed(\str_repeat('a', 40), 'ci');
        \file_put_contents(
            $this->root . '/README.md',
            "| [`VERSION`](VERSION) | 框架版本 | `0.1.0-preview.1` |\n"
                . "| [`DEPS_VERSION`](DEPS_VERSION) | 配套二进制依赖包 tag | `deps-v2` |\n" . \str_repeat('a', 64) . "\n",
        );

        $errors = $this->errors();
        check(
            '版本锚点 · README 版本表写错 deps tag 必须报红（哈希块绿也不算）',
            \str_contains($errors, 'README.md 版本表的 DEPS_VERSION 是 deps-v2'),
            $errors,
        );
        $this->flushChecks();
    }

    public function testReadmeFrameworkVersionRowMustMatch(): void
    {
        $this->seed(\str_repeat('a', 40), 'ci');
        \file_put_contents(
            $this->root . '/README.md',
            "| [`VERSION`](VERSION) | 框架版本 | `0.0.9` |\n"
                . "| [`DEPS_VERSION`](DEPS_VERSION) | 配套二进制依赖包 tag | `deps-v1` |\n" . \str_repeat('a', 64) . "\n",
        );

        $errors = $this->errors();
        check(
            '版本锚点 · README 版本表写错框架版本必须报红（deps tag 与哈希块绿也不算）',
            \str_contains($errors, 'README.md 版本表的 VERSION 是 0.0.9'),
            $errors,
        );
        $this->flushChecks();
    }

    public function testConsistentAnchorsPass(): void
    {
        $this->seed(\str_repeat('a', 40), 'ci');

        check(
            '版本锚点 · 一致的锚点树全绿（上面两条不是在报无关错误）',
            \driftVersionCheck($this->root)['ok'],
            $this->errors(),
        );
        $this->flushChecks();
    }
}
