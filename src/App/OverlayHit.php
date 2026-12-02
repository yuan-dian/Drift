<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\Layout\RenderBox;

/**
 * 浮层栈的一次命中：哪一层、层内哪个盒。
 *
 * ★ `$box === null` = 落在这一层的**拦截区**，不是"没命中"（那由 `hitAt()` 返回 `null`）。
 *   合并这两种"没有盒"会让"被菜单挡住"与"点在空白处"走同一条分支，而前者要吞事件。
 */
final readonly class OverlayHit
{
    public function __construct(
        public OverlayEntry $entry,
        public ?RenderBox $box,
    ) {
    }
}
