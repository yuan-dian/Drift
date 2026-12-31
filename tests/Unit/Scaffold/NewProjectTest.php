<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Scaffold;

use Drift\Dev\Scaffold\NewProject;
use Drift\Dev\Tests\Support\SmokeTestCase;

/**
 * 脚手架 `NewProject`：模板展开、占位符替换、原子落盘与拒绝规则。
 *
 * 每条拒绝都同时断言"确实没建出东西"，否则一个"先建再报错"的实现也会全绿。
 */
final class NewProjectTest extends SmokeTestCase
{
    private string $root = '';

    /** @var list<string> */
    private array $bases = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = \dirname(__DIR__, 3);
    }

    protected function tearDown(): void
    {
        foreach ($this->bases as $base) {
            $this->removeTree($base);
        }
        parent::tearDown();
    }

    private function base(): string
    {
        $base = \sys_get_temp_dir() . '/drift-scaffold-' . \bin2hex(\random_bytes(4));
        \mkdir($base, 0777, true);
        $this->bases[] = $base;

        return $base;
    }

    public function testCreatesACompleteRunnableProjectOutsideTheRepo(): void
    {
        $base = $this->base();
        $target = $base . '/my-app';
        $files = NewProject::create($this->root, $target);

        $expected = ['.gitignore', 'README.md', 'bin/Bootstrap.php', 'composer.json', 'main.php', 'project.yml', 'src/Application.php'];
        \sort($expected);
        check('生成文件清单完整', $files === $expected, \implode(' ', $files));
        foreach ($files as $file) {
            check("生成 {$file}", \is_file($target . '/' . $file), $target . '/' . $file);
        }

        $version = \trim((string) \file_get_contents($this->root . '/VERSION'));
        foreach ($files as $file) {
            $text = (string) \file_get_contents($target . '/' . $file);
            check("{$file} 无残留占位符", \preg_match('/\{\{[A-Z][A-Z0-9_]*\}\}/', $text) !== 1, $text);
            check("{$file} 统一 LF 行尾", !\str_contains($text, "\r"), $file);
        }

        $main = (string) \file_get_contents($target . '/main.php');
        $bootstrap = (string) \file_get_contents($target . '/bin/Bootstrap.php');
        $application = (string) \file_get_contents($target . '/src/Application.php');
        check('入口走 App\\MyApp\\Bootstrap', \str_contains($main, 'new \App\MyApp\Bootstrap()'), $main);
        check('组合根命名空间替换', \str_contains($bootstrap, 'namespace App\\MyApp;'), $bootstrap);
        check('组合根 APP_NAME 替换', \str_contains($bootstrap, "APP_NAME = 'my-app'"), $bootstrap);
        check('应用命名空间替换', \str_contains($application, 'namespace App\\MyApp;'), $application);
        check('应用标题替换', \str_contains($application, "return 'my-app';"), $application);
        foreach (['main.php' => $main, 'bin/Bootstrap.php' => $bootstrap, 'src/Application.php' => $application] as $file => $code) {
            $valid = true;
            try {
                \token_get_all($code, \TOKEN_PARSE);
            } catch (\ParseError $error) {
                $valid = false;
            }
            check("{$file} 语法合法", $valid, $file);
        }

        $composer = \json_decode((string) \file_get_contents($target . '/composer.json'), true);
        check('composer.json 是合法 JSON', \is_array($composer), '');
        check('composer 包名', ($composer['name'] ?? '') === 'local/my-app', (string) ($composer['name'] ?? ''));
        check('composer 依赖框架', ($composer['require']['yuan-dian/drift'] ?? '') === 'dev-main', '');
        check('composer PSR-4', isset($composer['autoload']['psr-4']['App\\MyApp\\']), (string) \json_encode($composer['autoload'] ?? []));
        $url = (string) ($composer['repositories'][0]['url'] ?? '');
        $resolved = \str_starts_with($url, '/') || \preg_match('~^[A-Za-z]:/~', $url) === 1 ? $url : $base . '/' . $url;
        check('composer path 仓库指回框架根', \realpath($resolved) === \realpath($this->root), $url);

        $project = (string) \file_get_contents($target . '/project.yml');
        check('project.yml 应用名', \str_contains($project, "name: my-app\n"), $project);
        check('project.yml 版本来自 VERSION', \str_contains($project, "version: {$version}\n"), $project);
        check('project.yml include 框架 base.yml', \str_contains($project, 'include: vendor/yuan-dian/drift/build/base.yml'), $project);
        check('project.yml sources 含三平台条件', \substr_count($project, 'if: PHP_OS_FAMILY ==') === 3, $project);

        $leftovers = \glob($base . '/.*.drift-new-*') ?: [];
        check('落盘后不留临时目录', $leftovers === [], \implode(' ', $leftovers));
        $this->flushChecks();
    }

    public function testCustomNameAndTemplateDriveNamespace(): void
    {
        $base = $this->base();
        $target = $base . '/some-dir';
        NewProject::create($this->root, $target, 'my-app', 'hello');

        $bootstrap = (string) \file_get_contents($target . '/bin/Bootstrap.php');
        check('--name 决定命名空间', \str_contains($bootstrap, 'namespace App\\MyApp;'), $bootstrap);
        $composer = \json_decode((string) \file_get_contents($target . '/composer.json'), true);
        check('--name 决定 composer 包名', ($composer['name'] ?? '') === 'local/my-app', (string) ($composer['name'] ?? ''));
        $this->flushChecks();
    }

    public function testRefusesExistingTargetWithoutLeavingTemporaries(): void
    {
        $base = $this->base();
        $target = $base . '/my-app';
        \mkdir($target, 0777, true);
        \file_put_contents($target . '/keep.txt', 'keep');

        $error = '';
        try {
            NewProject::create($this->root, $target);
        } catch (\RuntimeException $e) {
            $error = $e->getMessage();
        }
        check('已存在目标被拒绝', \str_contains($error, '目标已存在'), $error);
        check('已存在目标未被改动', (string) \file_get_contents($target . '/keep.txt') === 'keep' && \glob($target . '/*') === [$target . '/keep.txt'], '');
        check('失败不留临时目录', (\glob($base . '/.*.drift-new-*') ?: []) === [], '');
        $this->flushChecks();
    }

    public function testRefusesTargetInsideFrameworkRepo(): void
    {
        $target = $this->root . '/build/drift-new-should-not-exist';
        $error = '';
        try {
            NewProject::create($this->root, $target);
        } catch (\RuntimeException $e) {
            $error = $e->getMessage();
        }
        check('仓库内目标被拒绝', \str_contains($error, '不能在框架仓库内'), $error);
        check('仓库内目标未创建', !\file_exists($target), $target);
        $this->flushChecks();
    }

    public function testRejectsInvalidNameAndUnknownTemplate(): void
    {
        $base = $this->base();

        $nameError = '';
        try {
            NewProject::create($this->root, $base . '/ok-dir', 'Bad Name');
        } catch (\InvalidArgumentException $e) {
            $nameError = $e->getMessage();
        }
        check('非法应用名被拒绝', \str_contains($nameError, '应用名不合法'), $nameError);
        check('非法应用名不落盘', !\file_exists($base . '/ok-dir'), '');

        $templateError = '';
        try {
            NewProject::create($this->root, $base . '/ok-dir', null, 'missing');
        } catch (\InvalidArgumentException $e) {
            $templateError = $e->getMessage();
        }
        check('未知模板被拒绝', \str_contains($templateError, '未知模板'), $templateError);
        check('未知模板不落盘', !\file_exists($base . '/ok-dir'), '');
        $this->flushChecks();
    }

    public function testRepositoryContainmentIsCaseInsensitive(): void
    {
        $probe = \PHP_OS_FAMILY === 'Windows' ? \strtolower(\str_replace('\\', '/', $this->root)) : $this->root;
        $target = $probe . '/build/drift-new-case-' . \bin2hex(\random_bytes(3));
        $error = '';
        try {
            NewProject::create($this->root, $target);
        } catch (\RuntimeException $e) {
            $error = $e->getMessage();
        } finally {
            $this->removeTree($target);
        }
        check('大小写不同的仓库内目标也被拒绝', \str_contains($error, '不能在框架仓库内'), $error);
        check('大小写不同的仓库内目标未创建', !\file_exists($target), $target);
        $this->flushChecks();
    }

    public function testCliResolvesTargetFromCallerCwdEvenWhenOptionsComeFirst(): void
    {
        $base = $this->base();
        $proc = \proc_open(
            [\PHP_BINARY, $this->root . '/bin/drift', 'new', '--name=opt-first', 'opt-first-app'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $base,
            null,
            ['bypass_shell' => true],
        );
        check('CLI 能启动', \is_resource($proc), 'proc_open 失败');
        if (!\is_resource($proc)) {
            return;
        }
        \fclose($pipes[0]);
        $out = (string) \stream_get_contents($pipes[1]);
        $err = (string) \stream_get_contents($pipes[2]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);
        $code = \proc_close($proc);

        check('CLI 选项在前仍按调用者 cwd 落盘', $code === 0 && \is_file($base . '/opt-first-app/project.yml'), $code . ' ' . $err . $out);
        check('CLI 没有把工程建在仓库内', !\file_exists($this->root . '/opt-first-app'), '');
        $this->flushChecks();
    }

    private function removeTree(string $path): void
    {
        if (!\is_dir($path)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item instanceof \SplFileInfo && $item->isDir()
                ? @\rmdir($item->getPathname())
                : @\unlink($item->getPathname());
        }
        @\rmdir($path);
    }
}
