<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\Widget\Element;
use Drift\Widget\Modal;
use Drift\Widget\Widget;

/**
 * 一个浮层条目。
 *
 * ★ 普通 class，不是 Widget：条目要每帧被写（`x`/`y` 由定位算法算），放进 Widget
 *   会撞 `mutate()` 的封存守卫。
 * ★ 方向常量用 `int` + `===` 链而非 enum：tpc 对 `switch` 生成 C2440。
 */
final class OverlayEntry
{
    /** 锚下方（菜单 / 下拉） */
    public const int BELOW = 0;

    /** 锚上方 */
    public const int ABOVE = 1;

    /** 锚右侧（子菜单） */
    public const int RIGHT = 2;

    /** 锚左侧 */
    public const int LEFT = 3;

    /** 客户区居中（模态） */
    public const int CENTER = 4;

    /** 最近一次命中的指针位置（右键菜单） */
    public const int AT_POINTER = 5;

    /**
     * 锚下方、水平居中于锚点（Tooltip）。
     *
     * 不复用 `BELOW` + 应用侧算偏移：落位在 `originFor()`，应用拿不到夹紧后的 `maxW`。
     * 方向是语义，不是坐标。
     */
    public const int BELOW_CENTER = 6;

    /** 锚上方、水平居中于锚点（Tooltip 首选） */
    public const int ABOVE_CENTER = 7;

    /**
     * 客户区底部居中（Snackbar）。
     *
     * 与 `CENTER` 不同：`CENTER` 盖满客户区（子层自居中），本方向自尺寸 + 贴底。
     * 贴底留白走 `$inset`，不是面板 padding（后者改不了"离底多远"）。
     */
    public const int BOTTOM_CENTER = 8;

    private static int $nextId = 1;

    /** 进程内唯一，调试与 trace 用 */
    public int $id;

    /** 面板描述。★ 是 Widget 不是 Closure：StatefulWidget 自己订阅状态自己重建 */
    public Widget $panel;

    /**
     * 若本条目是模态，这里是那个 `Modal`（`null` = 不是模态）。
     *
     * 入栈时记一笔，不靠 `$panel instanceof Modal` 反查 —— "是不是模态"是入栈方的
     * 声明，其它控件（Sheet / Dialog）将来也可能以模态入栈，反查就得改判据。
     */
    public ?Modal $modal = null;

    /** 锚节点；null ⇒ 无锚（模态 / Toast） */
    public ?Element $anchor = null;

    /**
     * 点锚（客户区坐标）：非 null ⇒ 落位以这个点为准，不看 `$anchor` 的盒。
     *
     * 右键菜单要"弹在光标处"而非"弹在那一行盒下"。`$anchor` 仍要留着（owner 回收、
     * 锚点重建检测靠它），点只影响几何。
     */
    public ?float $atX = null;

    public ?float $atY = null;

    /** 首选方向，OverlayEntry::* 常量 */
    public int $prefer = self::BELOW;

    /**
     * 面板宽度上限（逻辑像素；`INF` = 不额外限宽）。
     *
     * 非居中层的约束无界，`RenderPopupPanel` 只在有界时夹宽 ⇒ 长 tooltip 会排出超客户区的宽，
     * 后续夹紧只挪 x 不改宽 ⇒ 右边溢出。限宽是内容语义，落位算法猜不了。
     */
    public float $maxWidth = \INF;

    /**
     * 贴边留白（逻辑像素；只有 `BOTTOM_CENTER` 用它）。
     *
     * 不是面板 padding —— 后者改不了"面板离底边多远"；落位算法只知道 maxH 和面板高，
     * 所以"离底多远"必须由条目告诉它。
     */
    public float $inset = 0.0;

    /**
     * 交互策略：拦不拦、关不关、管不管焦点（{@see OverlayPolicy} 的具名预设）。
     *
     * ★ 整块可替换、不可逐位改写：半套状态（"拦层外但点外不关"）没有合法用途，
     *   而整体换一个预设永远是自洽的。落位不在这里，见下方 `prefer` / `maxWidth` / `inset`。
     */
    public OverlayPolicy $policy;

    /** 归属者：它 unmount 时本条目自动 pop（§7 的结构性防线） */
    public ?Element $owner = null;

    /**
     * 上一次见过的锚点 Widget（身份比较 = "锚点重建过吗"）。
     *
     * 不存"脏"标志：`Widget` 不可变，State 一重建就是新实例，`===` 天然是判据且 O(1)。
     * 用途只有一个：锚点没重建 ⇒ 跳过签名求值（5000 项远程列表每帧拼签名是白烧 CPU）。
     */
    public ?Widget $seenAnchor = null;

    /**
     * 上一次的面板内容签名（见 `Widget::overlaySignature()`）。
     *
     * ★ 与 `$seenAnchor` 配套：`seenAnchor` 管"要不要算"，本字段管"算出来变没变"。
     *   两道闸分开是刻意的 —— 合并成一个"变了没"的布尔会把"锚点重建但内容没变"
     *   和"锚点没重建"混成一件事，而前者需要重算、后者连算都不用算。
     */
    public string $lastSignature = '';

    /** 挂载后的根 Element（框架写） */
    public ?Element $element = null;

    /** 面板左上角在客户区的落点（框架每帧写） */
    public float $x = 0.0;
    public float $y = 0.0;

    /** 关闭后焦点回到哪（`policy()->restoresFocusOnClose()` 为真时入栈快照，§6） */
    public ?Element $restoreFocus = null;

    // ── 进出场（`OverlayManager::fade()` 开启；`fadeMs == 0` ⇒ 硬切，行为与之前逐字节相同）──

    /** 本条目进出场时长（毫秒；入栈时从 manager 的默认值抄一份） */
    public float $fadeMs = 0.0;

    /** 进场剩余毫秒（框架每帧减到 0） */
    public float $enterMs = 0.0;

    /**
     * 出场剩余毫秒；`> 0` = **正在关闭**。
     *
     * ★ 这个状态必须与"还在栈里"分开：`closing` 的条目仍要被布局与绘制（否则没有
     *   淡出），但对交互、命中、焦点陷阱、`isMenuOpen()` 已经不存在了。
     */
    public float $exitMs = 0.0;

    /** 当前不透明度（框架每帧写，渲染时经 `RenderBox::setCompose()` 消费） */
    public float $opacity = 1.0;

    /**
     * 是否正在出场。
     *
     * ★ 独立布尔而不是 `exitMs > 0`：tick 把 `exitMs` 减到 0 之后还要**真摘**一次，
     *   那一刻若靠 `exitMs` 判，就会重新进入"延迟摘除"分支 ⇒ 永远摘不掉。
     */
    public bool $closing = false;

    /**
     * 动画基准是否已对齐（框架写）。
     *
     * ★ 入栈时刻没有时间戳，而帧是事件驱动的 —— 隔 5 秒才弹的菜单若把"上一帧到
     *   现在"的间隔整段记给淡入，进场会一帧跳完。所以第一次 tick 只记基准不走相位。
     */
    public bool $animStarted = false;

    public function isClosing(): bool
    {
        return $this->closing;
    }

    public function __construct(Widget $panel, OverlayPolicy $policy)
    {
        $this->id = self::$nextId++;
        $this->panel = $panel;
        $this->policy = $policy;
    }
}
