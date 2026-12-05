<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Rules;

use Drift\Dev\Lint\Diagnostic;
use Drift\Dev\Lint\Project;
use Drift\Dev\Lint\Rule;
use Drift\Dev\Lint\SourceQuery;
use Drift\Dev\Lint\WidgetShape;

/**
 * `src/Widget` 内声明了就必须被读（A1）：私有/受保护字段没人读 = 死声明。
 *
 * 读点按可见性取范围，这是本规则唯一容易判错的地方：
 *   `private`   → 本类体 ∪ 本类特征（递归）
 *   `protected` → 再加所有传递子类 ∪ 它们的特征
 * 范围取窄，`Widget` 那 22 个"被特征消费"的字段会整片报死；取宽（按字段名
 * 全仓收集读点），同名的死字段会被活的那个救活 —— 两头都有夹具钉着。
 *
 * ★ 只判非 public：public 字段是值对象的 API 面，由调用方读；"全仓没人读的
 *   public 字段"要跨仓库分析，是另一条判据的活，这条不假装能判。
 *
 * ★ **产盒的类不归这条**（见 `BoxFieldAlignment`）：那边判的是"读点是否真
 *   影响像素"（进 `createRenderObject` / 经 public 暴露 / 被 protected 子类读），
 *   严格强于这里的"有读点" ⇒ 对同一字段再判一遍只会对"完全没读"的出第二条
 *   同义诊断。按形状划管辖：**不产盒的类归这条，产盒的归那条**，每个字段只判一次。
 */
final class DeadWidgetProperty implements Rule
{
    public function name(): string
    {
        return 'dead-widget-property';
    }

    public function serves(): string
    {
        return 'A1';
    }

    public function summary(): string
    {
        return 'src/Widget 内不产盒的类：private/protected 字段必须有可达读点（本类 ∪ 特征 ∪ 传递子类）';
    }

    public function check(Project $project): array
    {
        $shape = new WidgetShape($project);
        $found = [];

        foreach ($shape->classes() as $fqn => $decl) {
            $file = $decl['file'];
            $info = $decl['info'];
            // 产盒的类归 `box-field-alignment` —— 它判得更严，重复判只会出同义诊断
            if (($info['methods']['createrenderobject'] ?? null) !== null) {
                continue;
            }
            $members = SourceQuery::memberVisibility($file, $info);
            if ($members['properties'] === []) {
                continue;
            }

            $ownReads = null;
            $wideReads = null;

            foreach ($members['properties'] as $field => $declared) {
                if ($declared['visibility'] === 'public') {
                    continue;
                }
                if ($declared['visibility'] === 'protected') {
                    $wideReads ??= $shape->reads($fqn, true);
                    $pool = $wideReads;
                } else {
                    $ownReads ??= $shape->reads($fqn, false);
                    $pool = $ownReads;
                }
                if (isset($pool[$field])) {
                    continue;
                }

                $found[] = new Diagnostic(
                    $this->name(),
                    Diagnostic::ERROR,
                    $file->path(),
                    $declared['line'],
                    sprintf(
                        '死属性：%s::$%s 是 %s，但%s没有任何读点 ⇒ 声明了却没人用',
                        $info['name'],
                        $field,
                        $declared['visibility'],
                        $declared['visibility'] === 'protected' ? '本类、特征与传递子类都' : '本类与特征',
                    ),
                );
            }
        }

        return $found;
    }
}
