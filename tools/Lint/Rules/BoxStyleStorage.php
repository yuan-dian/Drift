<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Rules;

use Drift\Dev\Lint\Diagnostic;
use Drift\Dev\Lint\Project;
use Drift\Dev\Lint\Rule;
use Drift\Dev\Lint\SourceQuery;
use Drift\Dev\Lint\WidgetShape;

/**
 * 产盒 Widget 不得声明 BoxStyle 字段（S1：样式唯一存储是 `$mods`）。
 *
 * 判的是**存储形状**，不是字段可达性：字段就算被 `createRenderObject` 读了，
 * `box-field-alignment` 放行，这条仍要报 —— 双轨写入绕过的正是只看 `$mods` 的守卫。
 * 与 `dead-widget-property` 不重叠（它已排除产盒类）。
 *
 * ★ 覆盖全部产盒类而非白名单：S1 的 bug 复活方式是"新控件顺手写了 `$style`"，
 *   白名单追不上新增。类型走 `info['properties']` 的 FQN，可空 / 限定名都归一。
 */
final class BoxStyleStorage implements Rule
{
    private const STYLE = 'Drift\Rendering\BoxStyle';

    public function name(): string
    {
        return 'box-style-storage';
    }

    public function serves(): string
    {
        return 'S1';
    }

    public function summary(): string
    {
        return '产盒 Widget 不得声明 BoxStyle 字段（样式唯一存储是 $mods）';
    }

    public function check(Project $project): array
    {
        $shape = new WidgetShape($project);
        $found = [];

        foreach ($shape->classes() as $decl) {
            $info = $decl['info'];
            // 两条工厂路径都算产盒（同 WidgetShape::FACTORIES）；射程已由 WidgetShape 限在 src/Widget
            if (($info['methods']['createrenderobject'] ?? null) === null
                && ($info['methods']['createrenderobjectfromstate'] ?? null) === null) {
                continue;
            }

            // 类型表只有 FQN，且键已小写；visibility 表有原始名与行号。合并两张表指到字段本身。
            $declared = [];
            foreach (SourceQuery::memberVisibility($decl['file'], $info)['properties'] as $name => $meta) {
                $declared[strtolower($name)] = ['name' => $name, 'line' => $meta['line']];
            }

            foreach ($info['properties'] as $field => $type) {
                if ($type !== self::STYLE) {
                    continue;
                }
                $found[] = new Diagnostic(
                    $this->name(),
                    Diagnostic::ERROR,
                    $decl['file']->path(),
                    $declared[$field]['line'] ?? (int) $info['line'],
                    sprintf(
                        '产盒控件 %s 声明了 BoxStyle 字段 $%s ⇒ 样式有第二份存储，'
                            . 'Element::syncBox() 只看 $mods，写这个字段不会生效',
                        $info['name'],
                        $declared[$field]['name'] ?? $field,
                    ),
                );
            }
        }

        return $found;
    }
}
