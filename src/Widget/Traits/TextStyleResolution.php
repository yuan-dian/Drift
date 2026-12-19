<?php
declare(strict_types=1);

namespace Drift\Widget\Traits;

use Drift\Text\TextRole;
use Drift\Text\TextStyle;
use Drift\Widget\BuildContext;
use Drift\Widget\TextStyleSpec;

/**
 * 文本样式派生：把声明 + 主题解析成一份 `TextStyle`。
 *
 * ★ **全仓只有这一处**决定优先级（与 `docs/guides/text-and-theme.md` 一字不差）：
 *   基线（`base` 整份替换角色样式）→ 基线缺色时继承角色色 → `tone` → 逐轴覆盖
 *   （`TextStyleSpec::applyTo()`，`color` 排最后 ⇒ 与 `tone` 同给时它赢）。
 *   `Text` / `ReactiveText` / `LiveText` / `RichText` 共用；写成几份必漂移 ——
 *   判等说相同、实际样式不同 ⇒ 复用出旧样式且不报错。
 * ★ 两个主题查表都在这里做，**不由调用方递进来**：声明里已经有 `role` / `tone`，
 *   让调用方再解析一遍就是把同一个决定拆成两处 —— 漏传一次就静默掉颜色（A165）。
 *   这也是逐轴矩阵留在 `Widget`、`ThemeData` 只在这里出现的原因：`Widget` 不依赖
 *   `Theme`（§4.3），而 `BuildContext` 本就是那条缝。
 * ★ 与 `TextStyleSetters` 成对使用（它提供 `textStyleSpec()`）。
 *
 * @internal
 */
trait TextStyleResolution
{
    abstract public function textStyleSpec(): ?TextStyleSpec;

    private function resolvedStyle(BuildContext $context): TextStyle
    {
        $spec = $this->textStyleSpec();
        $theme = $context->theme();
        $role = $spec === null ? TextRole::Unset : ($spec->role ?? TextRole::Unset);
        $roleStyle = $theme->textStyle($role);

        $style = $spec === null ? $roleStyle : ($spec->base ?? $roleStyle);

        // 换字号不该把字变黑：基线没带色时继承角色的
        if ($style->argb === -1) {
            $style = $style->withArgb($roleStyle->argb);
        }

        if ($spec !== null && $spec->tone !== null) {
            $style = $style->withArgb($theme->color($spec->tone)->toArgb());
        }

        if ($spec !== null) {
            $style = $spec->applyTo($style);
        }

        return $spec === null || $spec->direction === null
            ? $style->withDirection($context->textDirection())
            : $style;
    }
}
