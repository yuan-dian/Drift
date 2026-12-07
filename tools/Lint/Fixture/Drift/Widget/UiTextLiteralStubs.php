<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\Widget;

/**
 * `ui-text-literal` 的落点载体（一个文件一类，`Bad` / `Good` 共用）。
 *
 * ★ 标 `@api`：`Drift\` 前缀默认算非公共面，不标的话 `apps/` 的夹具引用它会
 *   被 `internal-leak` 报 error（那是另一条规则的正例）。
 */
final class Text
{
    public static function make(string $text): self
    {
        return new self();
    }
}
