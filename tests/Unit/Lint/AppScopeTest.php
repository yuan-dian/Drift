<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Lint;

use Drift\Dev\Lint\ClassTable;
use Drift\Dev\Lint\Linter;
use Drift\Dev\Lint\Project;
use Drift\Dev\Tests\Support\SmokeTestCase;

/**
 * A132：静态判据的「世界 / 受检」双根。
 *
 * 这层判据守的是"外部工程也能被真判一次" —— 从前 `drift lint` 装成依赖后
 * 扫的是框架包自己，绿得毫无含义。四条断言各自钉住一处会静默失效的地方：
 *
 * | # | 断言 | 失效后的症状 |
 * |---|---|---|
 * | ① | 受检只含应用文件 | 应用工程跑 lint 会报框架的账（用户改不了） |
 * | ② | 世界含框架符号 | `descendsFrom()` 认不出基类 ⇒ `nonbox-decoration` 这类整体失效 |
 * | ③ | 应用 `src/` 不算框架 | `internal-leak` 把应用文件当框架豁免掉，泄漏静默放过 |
 * | ④ | 应用模式跳过 `RepoScope` | 分层矩阵 / 仓库自称按应用代码判 ⇒ 一片误报 |
 */
final class AppScopeTest extends SmokeTestCase
{
    private const APP = 'examples/hello';

    private static function root(): string
    {
        return \str_replace('\\', '/', \dirname(__DIR__, 3));
    }

    private static function project(): Project
    {
        return Project::forApp(self::root(), self::root() . '/' . self::APP);
    }

    public function testSubjectIsTheAppOnly(): void
    {
        $project = self::project();

        check('A132 · 认得出这是应用工程', $project->isApp());
        check(
            'A132 · 受检根 = 应用工程根',
            $project->subjectRoot() === self::root() . '/' . self::APP,
            (string) $project->subjectRoot(),
        );
        check('A132 · 受检文件非空', $project->files() !== [], '0 个文件');

        $outside = [];
        foreach ($project->files() as $file) {
            if (!\str_starts_with($file->path(), 'src/') && !\str_starts_with($file->path(), 'bin/')) {
                $outside[] = $file->path();
            }
        }
        check('A132 · 受检只含 src/ 与 bin/', $outside === [], \implode(', ', $outside));
    }

    public function testWorldSpansFrameworkAndApp(): void
    {
        $project = self::project();

        $hasFramework = false;
        $hasApp = false;
        foreach ($project->world() as $file) {
            if ($file->root() === self::root() && $file->path() === 'src/Widget/Stack.php') {
                $hasFramework = true;
            }
            if ($file->root() !== self::root()) {
                $hasApp = true;
            }
        }
        check('A132 · 世界含框架源码', $hasFramework);
        check('A132 · 世界含应用源码', $hasApp);

        // ② 的判据落在消费侧：类表看得见框架基类，否则 `descendsFrom()` 是空转。
        $table = ClassTable::fromProject($project);
        $all = $table->all();
        check('A132 · 类表含框架类', isset($all['Drift\\Widget\\Stack']), \count($all) . ' 个类');
        check('A132 · 类表含应用类', isset($all['App\\Hello\\HelloApplication']));
        check(
            'A132 · 应用类到框架基类的层级可判',
            $table->descendsFrom('App\\Hello\\HelloApplication', 'Drift\\App\\Application'),
        );
    }

    public function testAppFileIsNotFramework(): void
    {
        $project = self::project();

        $app = null;
        foreach ($project->world() as $file) {
            if ($file->root() !== self::root() && $file->path() === 'src/HelloApplication.php') {
                $app = $file;
            }
        }
        check('A132 · 找到应用文件', $app !== null);
        if ($app === null) {
            $this->flushChecks();

            return;
        }

        check('A132 · 应用 src/ 不算框架（相对路径与框架撞也不许）', !$project->isFramework($app));
        check(
            'A132 · 应用文件按自己的 PSR-4 表算命名空间',
            ($project->dirToPrefixFor($app)['src/'] ?? null) === 'App\\Hello',
            \var_export($project->dirToPrefixFor($app)['src/'] ?? null, true),
        );
    }

    public function testRepoScopeRulesAreSkipped(): void
    {
        $linter = Linter::defaultRules();
        $app = $linter->applicable(self::project());
        $repo = $linter->applicable(Project::scan(self::root(), ['tools/Lint/fixtures/']));

        $names = \array_map(static fn($rule): string => $rule->name(), $app);
        check('A132 · 应用模式少跑规则', \count($app) < \count($repo), \count($app) . ' / ' . \count($repo));
        check('A132 · 应用模式保留 nonbox-decoration', \in_array('nonbox-decoration', $names, true));
        check('A132 · 应用模式跳过 dependency-direction', !\in_array('dependency-direction', $names, true));

        // 反向：仓内模式不许跳过任何一条 —— 少跑就是漏判
        check(
            'A132 · 仓内模式跑全部规则',
            \count($repo) === \count($linter->rules()),
            \count($repo) . ' / ' . \count($linter->rules()),
        );
        check(
            'A132 · RepoScope 规则确实存在（否则上一条恒真）',
            \in_array('dependency-direction', \array_map(static fn($r): string => $r->name(), $linter->rules()), true),
        );

        $this->flushChecks();
    }

    public function testLocateAppRootWalksUpToTheManifest(): void
    {
        $root = self::root();

        check(
            'A132 · 从工程根认得自己',
            Project::locateAppRoot($root . '/' . self::APP, $root) === $root . '/' . self::APP,
        );
        check(
            'A132 · 从子目录向上找到工程根',
            Project::locateAppRoot($root . '/' . self::APP . '/src', $root) === $root . '/' . self::APP,
        );
        check(
            'A132 · 仓库根 = 全仓模式（不推断成某个应用）',
            Project::locateAppRoot($root, $root) === null,
        );
        check(
            'A132 · 框架源码树里的子目录不推断成应用',
            Project::locateAppRoot($root . '/src/Widget', $root) === null,
        );
    }

    public function testForAppRejectsDirectoryWithoutManifest(): void
    {
        $threw = false;
        try {
            Project::forApp(self::root(), self::root() . '/src');
        } catch (\RuntimeException $e) {
            $threw = \str_contains($e->getMessage(), 'composer.json');
        }

        check('A132 · 缺 composer.json 的目录响亮失败（不静默空扫）', $threw);

        $this->flushChecks();
    }
}
