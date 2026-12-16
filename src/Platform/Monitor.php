<?php
declare(strict_types=1);

namespace Drift\Platform;

use Drift\Geometry\Rect;

/**
 * 一块显示器：整屏矩形 + 可用区（去掉任务栏）+ 该屏缩放。
 *
 * ★ **物理像素**（与桥 ABI 一致）：`scale` 是这块屏的 DPI / 96，需要逻辑值的地方
 *   自己除。两个矩形都给：全屏覆盖 `bounds`，"最大化 / 记住窗口位置"夹取用
 *   `workArea` —— 只给一个，另一个就得靠调用方猜任务栏在哪。
 * ★ **macOS 混合缩放例外**：Cocoa 只有一份全局点空间，桥按主屏 factor 统一折成
 *   像素（各屏位置才在同一空间），`scale` 仍报本屏真实 factor ⇒ 主副屏缩放不同
 *   时副屏 `bounds.width / scale` 不等于逻辑宽；逻辑尺寸要按主屏那块 `scale` 折算。
 *   当前 `src/` 没有 `Monitor` 消费者，规则先写在这里；出现消费者时按需改为
 *   分开「全局坐标空间」与「每屏物理尺寸」。
 * ★ 不可变：显示器布局变化是**新的一次枚举**，不是改老对象（否则要配失效通知）。
 *
 * @api platform
 */
final readonly class Monitor
{
    public function __construct(
        public Rect $bounds,
        public Rect $workArea,
        public float $scale,
        public bool $primary,
    ) {
    }
}
