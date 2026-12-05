<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\App;

use Drift\Widget\Text;

/**
 * 夹具：`spec-write` 的不该响（A100）。
 *
 * 一条都不该有 —— 它钉住三件"看着像写、其实是读或正当写"的形状：
 * - 读字段（`->tooltipText` / `?->name` / `?->role`）—— 40 余处生产用法全是这种；
 * - 比较（`!== ''` / `=== null`）—— 赋值号只认裸 `=`，`==` / `===` 是别的 token；
 * - 写侧方法（`->tooltip('x')` / `->semanticsRange(...)`）—— 内部走 clone 副本，合法。
 *
 * ★ 已知盲区（有意不判，见规则类注释）：经变量中转
 *   `$s = $w->interaction(); $s->x = 1;` 需要数据流分析，token 层判不了。
 *   所以这里**不**把它写成"正例" —— 它是缺陷，只是规则暂时看不见。
 */
final class SpecWriteGood
{
    /** @return list<mixed> */
    public function read(Text $a, Text $b): array
    {
        return [
            $a->interaction()->tooltipText,
            $a->interaction()->tooltipText !== '',
            $b->semanticsSpec()?->name,
            $b->semanticsSpec()?->role,
            $a->interaction()->pointerOwnsPress,
            $a->interaction()->keyHandler === null,
        ];
    }

    public function write(Text $a, Text $b): void
    {
        $a->tooltip('x');
        $b->semanticsRange(0.0, 1.0);
    }
}
