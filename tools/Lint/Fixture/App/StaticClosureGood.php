<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\App;

/**
 * static-closure-this 的"不该响"夹具。
 *
 * 六种看着像、但都合法（或不该由本规则管）的写法：
 *   ① 普通闭包用 `$this` —— 绑当前对象，合法
 *   ② `public static function named()` —— **方法声明**，不是闭包
 *   ③ `static::class` —— 晚静态绑定
 *   ④ `static $n` —— 函数内静态变量
 *   ⑤ `static fn(): int => 42` —— 静态箭头函数，不用 `$this`
 *   ⑥ `static function () use ($label)` —— 静态闭包拿值，不碰 `$this`
 */
final class StaticClosureGood
{
    private string $label = 'x';

    public function plain(): callable
    {
        return function (): string {
            return $this->label;
        };
    }

    public static function named(): string
    {
        return static::class;
    }

    public function counter(): int
    {
        static $n = 0;
        ++$n;

        return $n;
    }

    public static function constant(): callable
    {
        return static fn(): int => 42;
    }

    public function byUse(): callable
    {
        $label = $this->label;

        return static function () use ($label): string {
            return $label;
        };
    }
}
