<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\Widget;

/**
 * @internal 夹具：能解析（`syntax` 不该响）。
 *
 * 钉住"没写 `use` 的箭头函数本身是合法的"—— 误报会立刻咬红这一条。
 */
final class SyntaxGood
{
    public function twice(int $x): int
    {
        return $x * 2;
    }
}
