<?php
declare(strict_types=1);

/**
 * drift-lint —— 构建期静态检查（六件套之一）。
 *
 * 用法：
 *   php tools/lint.php                  全仓检查（在仓库根调用）
 *   php tools/lint.php --project=<目录>  检查一个应用工程
 *   php tools/lint.php --list           打印规则清单（与文档的表对账）
 *   php tools/lint.php --api            打印 @api 面清单（按层分组，当文档用）
 *   php tools/lint.php --selftest       量具双向自检
 *
 * ★ 缺省作用域跟着"你站在哪"走（A132）：站在仓库根 = 全仓；站在应用工程里 =
 *   只判那个工程的应用代码。推断只负责选默认值，**结果必须印出来** ——
 *   从前装成依赖后 `vendor/bin/drift lint` 扫的是框架包自己，绿得毫无含义。
 */

use Drift\Dev\Lint\ApiSurface;
use Drift\Dev\Lint\Linter;
use Drift\Dev\Lint\Project;
use Drift\Dev\Lint\RepoScope;

require __DIR__ . '/autoload.php';

$root = dirname(__DIR__);
$linter = Linter::defaultRules();
$args = array_slice($argv, 1);

if (in_array('--list', $args, true)) {
    foreach ($linter->rules() as $rule) {
        printf(
            "%-24s %-6s %-5s %s\n",
            $rule->name(),
            $rule->serves(),
            $rule instanceof RepoScope ? 'repo' : 'any',
            $rule->summary(),
        );
    }
    exit(0);
}

if (in_array('--api', $args, true)) {
    echo ApiSurface::render(ApiSurface::scan($root)), "\n";
    exit(0);
}

if (in_array('--selftest', $args, true)) {
    require __DIR__ . '/selftest.php';
    $ok = drift_lint_selftest($root, $linter);
    try {
        ApiSurface::selftest();
    } catch (\RuntimeException $e) {
        fwrite(STDERR, '  FAIL  api-surface ' . $e->getMessage() . "\n");
        $ok = false;
    }
    exit($ok ? 0 : 1);
}

$projectOption = null;
foreach ($args as $arg) {
    if (str_starts_with($arg, '--project=')) {
        $projectOption = substr($arg, strlen('--project='));
    }
}

$appRoot = $projectOption === null
    ? Project::locateAppRoot((string) getcwd(), $root)
    : (realpath($projectOption) ?: $projectOption);

if ($appRoot === null) {
    // 夹具目录不进符号表，也不该按入口脚本的 namespace-mismatch 规则误报。
    $project = Project::scan($root, ['tools/Lint/fixtures/']);
} else {
    $project = Project::forApp($root, $appRoot);

    if ($project->files() === []) {
        // 空受检 = 没测到，不是通过（三态口径同 verify：2 与 1 不是一回事）。
        fwrite(STDERR, "受检文件 0 个 —— {$appRoot} 下没有 src/ 或 bin/，确认 --project 指向工程根。\n");
        exit(2);
    }
}

$diagnostics = $linter->run($project);

$errors = 0;
$warns = 0;
foreach ($diagnostics as $diagnostic) {
    echo $diagnostic->format(), "\n";
    if ($diagnostic->isError()) {
        $errors++;
    } else {
        $warns++;
    }
}

$scope = $project->isApp()
    ? sprintf('应用工程 %s（世界 = 框架 src + 工程）', (string) $project->subjectRoot())
    : '全仓';

printf(
    "\n--- %s · %d 个文件 · %d 条规则 · %d error · %d warn ---\n",
    $scope,
    count($project->files()),
    count($linter->applicable($project)),
    $errors,
    $warns,
);

exit($errors > 0 ? 1 : 0);
