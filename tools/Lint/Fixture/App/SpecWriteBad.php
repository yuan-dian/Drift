<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\App;

use Drift\Widget\Text;

/**
 * 夹具：`spec-write` 的已知错误（A100）。
 *
 * 该响（2 条）：
 * - `$a->interaction()->tooltipText = 'x'` —— 经读侧入口写，绕过 clone；
 *   而且没声明过交互的控件拿到的是 `InteractionSpec::none()` 那个**静态共享实例**。
 * - `$b->semanticsSpec()->name = 'x'` —— 同一个口子在语义侧。
 *
 * 不该响（见 `SpecWriteGood.php`）：
 * - 一切**读**（`->tooltipText` / `?->name` / `!== null` 比较）
 * - 写侧方法（`->tooltip('x')` / `->semantics(...)`）—— 它们内部走 clone 副本
 */
final class SpecWriteBad
{
    public function build(Text $a, Text $b): void
    {
        $a->interaction()->tooltipText = 'x';
        $b->semanticsSpec()->name = 'x';
    }
}
