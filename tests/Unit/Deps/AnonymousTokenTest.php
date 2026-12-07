<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Deps;

use Drift\Dev\Tests\Support\SmokeTestCase;

require_once dirname(__DIR__, 3) . '/tools/deps-common.php';

/**
 * 取包没有任何 token 路径：仓库公开，`fetch-deps.php` 只走匿名直链，
 * `--token=` / `--anonymous` 都是未知参数（多一条路就多一处假绿）。
 * 发 release 的 `depsWriteToken()` 另算：写权限必须有 token。
 */
final class AnonymousTokenTest extends SmokeTestCase
{
    /** @var array<string, string|false> */
    private array $saved = [];
    private string $home = '';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['GITHUB_TOKEN', 'GH_TOKEN', 'HOME', 'USERPROFILE'] as $name) {
            $this->saved[$name] = getenv($name);
        }
        $this->home = sys_get_temp_dir() . '/drift-deps-anon-' . bin2hex(random_bytes(4));
        mkdir($this->home, 0700, true);
        file_put_contents($this->home . '/.git-credentials', "https://user:from-file@github.com\n");
        putenv('HOME=' . $this->home);
        putenv('USERPROFILE=' . $this->home);
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $name => $value) {
            if ($value === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }
        }
        @unlink($this->home . '/.git-credentials');
        @rmdir($this->home);
        parent::tearDown();
    }

    /** @return array{0:string,1:int} */
    private function fetch(string $flag): array
    {
        $script = dirname(__DIR__, 3) . '/tools/fetch-deps.php';
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' ' . $flag . ' 2>&1';
        $out = [];
        $code = 1;
        exec($cmd, $out, $code);

        return [implode("\n", $out), $code];
    }

    public function testFetchHasNoTokenFlag(): void
    {
        [$text, $code] = $this->fetch('--token=from-cli');

        check('--token= 直接被拒（不是静默忽略）', $code !== 0, 'exit=' . $code);
        check('报错点名未知参数', str_contains($text, '未知参数 --token'), $text);
        $this->flushChecks();
    }

    public function testFetchHasNoAnonymousFlag(): void
    {
        [$text, $code] = $this->fetch('--anonymous');

        check('--anonymous 也删掉了（默认就匿名，不需要声明开关）', $code !== 0, 'exit=' . $code);
        check('报错点名未知参数', str_contains($text, '未知参数 --anonymous'), $text);
        $this->flushChecks();
    }

    public function testPublishingTokenStillReadsCredentials(): void
    {
        putenv('GITHUB_TOKEN=from-env');
        putenv('GH_TOKEN');

        check('发 release 仍从环境变量取写 token', depsWriteToken(null) === 'from-env');
        check('发 release 的显式参数优先', depsWriteToken('from-cli') === 'from-cli');
        putenv('GITHUB_TOKEN');
        check('发 release 仍认凭据文件兜底', depsWriteToken(null) === 'from-file');
        $this->flushChecks();
    }
}
