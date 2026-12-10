<?php
declare(strict_types=1);

namespace Drift\Layout\Traits;

use Drift\Geometry\Rect;
use Drift\Geometry\Size;
use Drift\Rendering\BoxChrome;
use Drift\Rendering\BoxStyle;
use Drift\Rendering\Canvas;

/**
 * 自持 `BoxStyle` 的盒：底 / 边 / 圆角画在裁剪**之外**。
 *
 * ★ 三处曾逐字重复（顶条 / 单行输入 / 多行输入），且都抄了同一条理由：
 *   "描边跨在盒边界上，画进内容层会被自己切掉半边"。重复的不是几行代码，是那条
 *   理由 —— 漏一处就少半边描边，而 golden 只在四边各差一像素。
 * ★ 契约是**方法**不是字段：宿主答 `boxStyle()`（`mods` 那份已被 `Element` 剥掉，
 *   自绘控件声明 `paintsBoxChrome()`，A177）。靠隐式字段名的话，输错一个字母
 *   只有运行期 `Undefined property`，而 lint / 静态检查都看不见。
 *
 * @internal 只给自绘 chrome 的盒
 */
trait PaintsOwnBoxChrome
{
    abstract public function boxStyle(): BoxStyle;

    protected function paintOwnChrome(Canvas $canvas): void
    {
        $this->paintBoxChrome($canvas);
    }

    /** 只画底 / 边 / 圆角；要叠影子的盒（按钮悬停）在 `paintOwnChrome()` 里排层 */
    protected function paintBoxChrome(Canvas $canvas): void
    {
        $size = $this->size ?? new Size(0.0, 0.0);
        BoxChrome::paint($canvas, new Rect(0.0, 0.0, $size->width, $size->height), $this->boxStyle());
    }

    /** 自持 `BoxStyle`；`mods` 那份是 0（A177） */
    public function outlineRadius(): float
    {
        return $this->boxStyle()->radius;
    }
}
