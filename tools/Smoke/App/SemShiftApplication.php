<?php
declare(strict_types=1);

namespace Drift\Dev\Smoke\App;

use Drift\App\Application;
use Drift\Widget\BuildContext;
use Drift\Widget\Button;
use Drift\Widget\Column;
use Drift\Widget\State;
use Drift\Widget\StatefulWidget;
use Drift\Widget\Widget;

/**
 * 语义节点 id 夹具：在最前面插 / 撤一个按钮 —— 后面所有节点的**下标**整体挪一格，
 * 而**节点 id 不变**。
 *
 * ★ 按钮都带 Key，因为 Element 身份 = (类型, Key, 位置)：不带 Key 时插入会让兄弟
 *   **位置**整体挪一格，旧 Element 被重新贴上另一个标签 —— 那时"同一个控件"在框架
 *   里根本不存在，任何 id 方案都救不了（Flutter 对列表重排也是同一条要求）。
 *   所以本夹具判的是"带 Key 时 id 正确"，不是"id 能猜出你的意图"。
 *
 * @internal 测试夹具
 */
final class SemShiftApplication extends Application
{
    /** 观测面：host State（测试用它改结构） */
    public ?SemShiftState $host = null;

    public function buildRoot(): Widget
    {
        return SemShiftHost::make(function (SemShiftState $state): void {
            $this->host = $state;
        });
    }
}

final class SemShiftHost extends StatefulWidget
{
    /** @param \Closure(SemShiftState): void $onReady */
    public function __construct(private \Closure $onReady)
    {
        parent::__construct();
    }

    /** @param \Closure(SemShiftState): void $onReady */
    public static function make(\Closure $onReady): self
    {
        return new self($onReady);
    }

    public function onReady(): \Closure
    {
        return $this->onReady;
    }

    public function createState(): State
    {
        return new SemShiftState($this->onReady);
    }
}

final class SemShiftState extends State
{
    /** @var list<string> 被激活的按钮（判据落在效果上，不是"方法返回 true"） */
    public array $pressed = [];

    /** 是否在最前面插一个按钮 */
    public bool $extra = false;

    /** @param \Closure(SemShiftState): void $onReady */
    public function __construct(private \Closure $onReady)
    {
    }

    public function initState(): void
    {
        ($this->onReady)($this);
    }

    /** 测试入口：插 / 撤第一个按钮并标脏（下一帧 settle 时重建子树） */
    public function setExtra(bool $on): void
    {
        $this->setState(function () use ($on): void {
            $this->extra = $on;
        });
    }

    public function build(BuildContext $ctx): Widget
    {
        $children = [];
        if ($this->extra) {
            // ★ 插**两个**：一个的话 id 恰好等于新下标，"按 id 当下标用"的实现会蒙对
            //   （首轮发号是 1,2,3，插一个之后 确定 的 id 2 正好落在下标 2）。
            $children[] = $this->button('插队甲', 'extra-a');
            $children[] = $this->button('插队乙', 'extra-b');
        }
        $children[] = $this->button('取消', 'cancel');
        $children[] = $this->button('确定', 'ok');

        return Column::make()->children($children);
    }

    private function button(string $label, string $key): Button
    {
        return Button::make($label)
            ->key($key)
            ->onPressed(function () use ($key): void {
                $this->pressed[] = $key;
            });
    }
}
