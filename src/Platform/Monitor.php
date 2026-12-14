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
