<?php
declare(strict_types=1);

namespace Drift\Widget;

/**
 * `EnvironmentScope` 的 Element：**只改环境，不改子层列表**。
 *
 * 照常走 `updateChildren()` —— 语境值换了子控件描述没换，diff 要复用同一批
 * Element，否则"切语言"会顺带重建整棵树，State 全丢。
 *
 * @api platform
 */
final class EnvironmentScopeElement extends StatelessElement
{
    #[\Override]
    protected function expand(): array
    {
        /** @var EnvironmentScope $widget */
        $widget = $this->widget;

        return [$widget->child()];
    }
}
