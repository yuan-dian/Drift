<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\App;

use Drift\Widget\Each;
use Drift\Widget\Text;

/**
 * 夹具：`alias-mutate` 的已知错误（§16.6.3 #11 / A12）。
 *
 * 该响（2 条）：
 * - `children([$t->title(), $t->bold()])` —— 同一个 `$t` 用了两次，两处都带写链
 * - `children([$t, $t->bold()])` —— 一处裸用、一处写链：写链改的正是裸用那一份
 *
 * 不该响：
 * - `children([$t, $t])` —— 纯只读共享，`Widget::seal()` 明说合法（A100 收窄）
 * - `children([$t->title(), Text::make('y')])` —— 不同根
 * - `children([Each::make(fn(User $u) => $u->name())->items($users)])`
 *   —— `$u` / `$users` 都不在元素起点，不许误响
 * - `children([$this->pageA(), $this->pageB()])` —— `$this` 豁免：方法工厂每次 new 新 Widget
 */
final class AliasChildrenFixture
{
    public function build(): void
    {
        $t = Text::make('x');

        $this->row->children([$t->title(), $t->bold()]);
        $this->row->children([$t, $t->bold()]);
        $this->row->children([$t, $t]);
        $this->row->children([$t->title(), Text::make('y')]);
        $this->row->children([Each::make(fn(User $u) => $u->name())->items($users)]);

        $this->row->children([$this->pageA(), $this->pageB(), $this->pageC()]);
    }

    private function pageA()
    {
        return Text::make('a');
    }

    private function pageB()
    {
        return Text::make('b');
    }

    private function pageC()
    {
        return Text::make('c');
    }
}
