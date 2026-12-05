<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Rules;

use Drift\Dev\Lint\Diagnostic;
use Drift\Dev\Lint\Project;
use Drift\Dev\Lint\Rule;
use Drift\Dev\Lint\SourceQuery;

/**
 * `new X` / `X::` / `catch (X $e)` / `instanceof X` 的短名必须在本文件可见。
 *
 * ## 为什么这四处归一条规则
 *
 * 它们是**同一个判据的四个落点**：短名解析后指向一个不存在的类，而仓里确实有
 * 这个类 ⇒ 漏 `use`。区别只在"错了之后怎么表现"：
 *   - `new` / `X::` ⇒ 运行期 `class not found`（`X::class` 更糟：静默返回字符串）；
 *   - `catch (X)` ⇒ 连错都不抛，**这一条 catch 永远不命中**；
 *   - `instanceof X` ⇒ **恒 false**，分支永不执行。
 * 修法完全一样（补 `use` 或写全限定名）⇒ 一个判据一处实现，措辞按落点分。
 *
 * ## 真事故（2026-11-02）
 *
 * `WatermarkStore` 里有四行 `use App\Watermark\Jobs\*Job`，唯独漏了
 * `DownloadResultsJob` ⇒ `new DownloadResultsJob($urls)` 解析成
 * `App\Watermark\Store\DownloadResultsJob`。真机任务完成、点下载时报
 * `class ... is undefined`。**四道闸门全绿**：`php -l` 只查语法；lint 当时只查
 * `instanceof`；smoke / phpunit 走的是 `$host === null` 的降级分支。
 * 这正是本仓反复记录的同一类病：**未被消费的分支 = 未实现**，而"漏 use"是它
 * 最便宜的触发器。
 *
 * ## 判据（三条，缺一不可）
 *
 *   ① 位置是上述四处之一（`self`/`static`/`parent`/变量/匿名类不判）；
 *   ② 解析（use 别名 / 同命名空间回退）后的 FQN **不在**本仓符号表；
 *   ③ 但该短名在本仓**某个命名空间下确实存在**。
 * ⇒ ②③ 同时成立 = 类就在仓里、只是这个文件看不到它。
 *
 * ★ 诚实的边界：短名全仓都不存在（PHP 内建 / 第三方）⇒ **不报** ——
 *   静态无从区分"漏 use"与"就用全局类"，宁漏勿误（误报会训练人忽略规则）。
 */
final class ClassMissingUse implements Rule
{
    public function name(): string
    {
        return 'class-missing-use';
    }

    public function serves(): string
    {
        return 'G1';
    }

    public function summary(): string
    {
        return 'new / :: / catch / instanceof 的短名类必须在本文件可见（use / 同命名空间）—— 否则运行期找不到类、catch 静默不命中、instanceof 恒 false';
    }

    public function check(Project $project): array
    {
        $byShort = $project->symbolsByShortName();
        $found = [];

        foreach ($project->files() as $file) {
            $tokens = $file->tokens();
            $refs = SourceQuery::classNames($tokens);
            // instanceof 是同一判据的第四个落点：并入同一张表，措辞按 `among` 分
            foreach (SourceQuery::instanceofNames($tokens) as [$name, $line]) {
                $refs[] = ['name' => $name, 'line' => $line, 'among' => 'instanceof'];
            }

            foreach ($refs as $ref) {
                $name = $ref['name'];
                $resolved = str_starts_with($name, '\\')
                    ? ltrim($name, '\\')          // 写全了不会错 —— 但仍要存在，不存在是真错
                    : $file->resolveName($name);

                if ($project->symbolFqcn($resolved) !== null) {
                    continue; // use 过 / 同命名空间 / 全限定项目类
                }

                $split = strrpos($name, '\\');
                $short = strtolower($split === false ? $name : substr($name, $split + 1));
                $cands = $byShort[$short] ?? [];
                if ($cands === []) {
                    continue; // 内置 / 第三方 ⇒ 诚实的边界
                }

                $found[] = new Diagnostic(
                    $this->name(),
                    Diagnostic::ERROR,
                    $file->path(),
                    $ref['line'],
                    sprintf(
                        '%s %s %s —— 本仓有该类（%s），但本文件既没 use、也不在它的命名空间 ⇒ 解析落到 %s。补 use 或写全限定名',
                        match ($ref['among']) {
                            'new' => 'new',
                            'static' => '静态访问',
                            'catch' => 'catch',
                            default => 'instanceof',
                        },
                        $name,
                        match ($ref['among']) {
                            'new', 'static' => '运行期找不到类',
                            'catch' => '静默不命中',
                            default => '恒 false',
                        },
                        implode(' / ', $cands),
                        $resolved
                    )
                );
            }
        }

        return $found;
    }
}
