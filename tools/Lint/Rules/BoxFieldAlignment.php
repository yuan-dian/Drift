<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Rules;

use Drift\Dev\Lint\Diagnostic;
use Drift\Dev\Lint\Project;
use Drift\Dev\Lint\Rule;
use Drift\Dev\Lint\SourceQuery;
use Drift\Dev\Lint\WidgetShape;

/**
 * 盒控件的每个字段必须真的进盒（A9，弱形式）。
 *
 * "进了盒"有三条出路，任一条成立即算数：
 *   ① `createRenderObject()` 体里读它（最常见）；
 *   ② 某个 public 方法读它（对外暴露成查询/计算属性）；
 *   ③ `protected` 且被某个传递子类读（基类声明、子类消费，如 `$radioGroup`）。
 *
 * ★ 弱形式：不建"getter → 盒字段"的映射表。那需要按值流追踪，静态判不出来时
 *   只能猜 —— 宁可漏报，不可误报。`private` 子类看不见，所以第 ③ 条只对
 *   `protected` 生效；给 `private` 也放行就等于这条判据不存在。
 */
final class BoxFieldAlignment implements Rule
{
    public function name(): string
    {
        return 'box-field-alignment';
    }

    public function serves(): string
    {
        return 'A9';
    }

    public function summary(): string
    {
        return '盒控件字段必须被 createRenderObject 读、经 public 方法暴露、或被 protected 子类读';
    }

    public function check(Project $project): array
    {
        $shape = new WidgetShape($project);
        $found = [];

        foreach ($shape->classes() as $fqn => $decl) {
            $info = $decl['info'];
            $factory = $info['methods']['createrenderobject'] ?? null;
            if ($factory === null) {
                continue; // 不产盒的类（结构节点 / 有态无盒）不归这条管
            }

            $file = $decl['file'];
            $members = SourceQuery::memberVisibility($file, $info);
            $factoryReads = SourceQuery::thisReads($file, (int) $factory['start'], (int) $factory['end']);

            $publicReads = [];
            foreach ($info['methods'] as $method => $body) {
                if (($members['methods'][$method] ?? null) !== 'public') {
                    continue;
                }
                $publicReads += SourceQuery::thisReads($file, (int) $body['start'], (int) $body['end']);
            }

            $subclassReads = $shape->descendants($fqn) === [] ? [] : $shape->reads($fqn, true);

            foreach ($members['properties'] as $field => $declared) {
                if (isset($factoryReads[$field]) || isset($publicReads[$field])) {
                    continue;
                }
                if ($declared['visibility'] === 'protected' && isset($subclassReads[$field])) {
                    continue;
                }
                $found[] = new Diagnostic(
                    $this->name(),
                    Diagnostic::ERROR,
                    $file->path(),
                    $declared['line'],
                    sprintf(
                        '盒控件 %s 的字段 $%s 既没进 createRenderObject，也没经 public 方法暴露%s'
                            . ' ⇒ 声明了却不生效，改动它不会改变任何像素',
                        $info['name'],
                        $field,
                        $declared['visibility'] === 'protected' ? '，也没有子类读' : '',
                    ),
                );
            }
        }

        return $found;
    }
}
