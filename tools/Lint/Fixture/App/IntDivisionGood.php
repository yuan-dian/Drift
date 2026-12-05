<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\App;

/**
 * int-literal-division 的"不该响"夹具。
 *
 * 五种看着像、但都没有 AOT 分歧的写法：
 *   ① `8 / 4`      除尽 ⇒ 两侧都是 int 2
 *   ② `16.0 / 9`   浮点字面量 ⇒ 截断不发生
 *   ③ `intdiv()`   显式整数除法 ⇒ 意图本来就是截断
 *   ④ `16 / 0`     除零 ⇒ 运行期就该炸，不是静默语义
 *   ⑤ `(16) / 9`   带括号 ⇒ token 层不追，漏报优于误报
 *   ⑥ `340.0 * 2 / 3` 乘除链中间项 ⇒ 值域由浮点链首决定，无分歧
 */
final class IntDivisionGood
{
    public function even(): float
    {
        return 8 / 4;
    }

    public function floatLiteral(): float
    {
        return 16.0 / 9;
    }

    public function explicit(int $a, int $b): int
    {
        return intdiv($a, $b);
    }

    public function byZero(): float
    {
        return 16 / 0;
    }

    public function parenthesized(): float
    {
        return (16) / 9;
    }

    public function chain(float $total): float
    {
        return $total * 2 / 3;
    }
}
