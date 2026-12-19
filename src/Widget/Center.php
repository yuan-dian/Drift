<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Geometry\Alignment;
use Drift\Geometry\AlignmentDirectional;

/**
 * 把唯一的孩子摆在容器正中 —— `Align` 的 0 号特例。
 *
 * ```php
 * Center::make($content);
 * ```
 *
 * ★ 居中是**字段**（`mods.align = Alignment::center()`），不是盒子里的开关 ——
 *   `RenderCenter` 在 M2-4 删除，由 `RenderBox::layout()` 的 ③（松下界）与
 *   ⑦（按锚点算偏移）施加。所以本类**没有自己的布局代码**，与
 *   `Align::make($x, Alignment::center())` 是同一个东西。
 *
 * ★ 是 `Align` 的子类，不独立重抄子槽管线（`make` / `child` / `expandChildren` / …）：
 *   抄漏一处就是"内容不显示、也不报错"，收敛后只有一份。
 *
 * @api
 */
final class Center extends Align
{
    public function __construct()
    {
        parent::__construct(Alignment::center());
    }

    /**
     * @param ?Alignment $alignment **忽略**：`Center` 恒为居中。参数保留是因为
     *   PHP 不允许子类方法比父类少参数（`Declaration must be compatible`，
     *   已实测 Fatal）—— 想换锚点请直接用 `Align`。
     */
    public static function make(?Widget $child = null, Alignment|AlignmentDirectional|null $alignment = null): self
    {
        $self = new self();
        if ($child !== null) {
            // 子槽在基类（`protected $child`）⇒ 构造期直接落字段。
            $self->child = $child;
        }

        return $self;
    }
}
