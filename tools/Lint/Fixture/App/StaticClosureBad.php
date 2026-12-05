<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\App;

/**
 * static-closure-this 的"该响"夹具。
 *
 * 三种都只有 tpc 会拒（PHP 编译期全过）：
 *   ① 具名方法里的 `static function` 闭包
 *   ② `static fn` 箭头函数
 *   ③ 静态闭包里的**非 static** 嵌套闭包 —— 外层没有对象，内层同样没有 `$this`
 *   ④ 静态闭包里的 `static fn` —— 一个 `$this` 落在两层体里，只许报一次
 */
final class StaticClosureBad
{
    private string $label = 'x';

    public function viaClosure(): callable
    {
        return static function (): string {
            return $this->label;
        };
    }

    public function viaArrow(): callable
    {
        return static fn(): string => $this->label;
    }

    public function viaNested(): callable
    {
        return static function (): callable {
            return function (): string {
                return $this->label;
            };
        };
    }

    public function viaNestedArrow(): callable
    {
        return static function (): callable {
            return static fn(): string => $this->label;
        };
    }
}
