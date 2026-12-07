<?php
declare(strict_types=1);

namespace Drift\Widget\Traits;

use Drift\Widget\ScrollController;

/**
 * 外部句柄的绑定：挂载时登记、声明变了换绑、卸载时解绑。
 *
 * ★ **三个时刻都要调**（`initState` / `didUpdateWidget` / `dispose`）。少了中间那个
 *   就是"重建时换句柄静默失效"：新句柄的 `target` 从未登记（永远读到 0、命令石沉大海），
 *   旧句柄还在收通知。`bindScrollController()` 幂等，三处无脑调即可。
 * ★ 比对的是**上次登记的句柄**而不是旧 Widget：框架先落新描述再叫 `didUpdateWidget`，
 *   那时 `$this->widget` 已是新的，没有"旧值"可问。
 * ★ 宿主须声明 `private ?ScrollController $boundController`（本 trait 只读写、不声明），
 *   并实现 `ScrollMetrics` —— `attach()` / `sync()` 收的就是它。
 *
 * @internal
 */
trait ScrollControllerHost
{
    /** 声明在 Widget 上的句柄；没配 ⇒ `null` */
    abstract protected function scrollController(): ?ScrollController;

    /** 把绑定对齐到当前声明（幂等：同一份声明重复调是空操作） */
    protected function bindScrollController(): void
    {
        $next = $this->scrollController();
        if ($next === $this->boundController) {
            return;
        }

        $previous = $this->boundController;
        if ($previous !== null) {
            $previous->detach($this);
        }

        $this->boundController = $next;
        if ($next !== null) {
            $next->attach($this);
        }
    }

    /** 卸载即解绑：句柄留着死 State 会滚到虚空的盒上 */
    protected function unbindScrollController(): void
    {
        $previous = $this->boundController;
        $this->boundController = null;
        if ($previous !== null) {
            $previous->detach($this);
        }
    }

    /** 偏移可能变了 —— 写入口之后叫一声（去重由 `ScrollController::sync()` 负责） */
    protected function syncController(): void
    {
        $this->scrollController()?->sync();
    }
}
