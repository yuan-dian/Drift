<?php
declare(strict_types=1);

namespace Drift\Widget\Interaction;

use Drift\Widget\Menu\ContextMenu;

/**
 * 一个控件的**交互声明**：拖动 / 右键菜单 / 悬停 / 捕获 / 拖窗 / 文件投放 / 键盘 / 提示 / 浮层。
 *
 * 从 `Widget` 身上整块搬出来：这些槽的消费者只有输入路由与浮层管理，而每个
 * `Text` / `Row` 都要背着它们。搬出来之后没接过交互的控件一个槽都不付。
 *
 * ★ 字段公开是刻意的：读侧要哪个取哪个，配一堆访问器等于把搬走的样板搬回来。
 * 写侧只在 `WidgetInteraction` 里，且**每次先 `clone` 再改**（与 `Modifier` 同一条
 * 纪律）—— 所以 `clone $widget` 之后两个控件不会共用同一份声明。
 *
 * @internal 与 `Widget` 同生共死
 */
final class InteractionSpec
{
    /** `null` = 不可拖 */
    public ?Draggable $draggable = null;

    /** `null` = 不接受放置 */
    public ?DragTarget $dragTarget = null;

    /** `null` = 没有右键菜单 */
    public ?ContextMenu $contextMenu = null;

    /**
     * 悬停（"指针路过我"，只在目标变化时派发）与捕获（"指针被钉在我身上"，
     * 按下后到抬起不再命中测试）是两个槽，语义互不覆盖。
     *
     * @var \Closure(bool): void|null
     */
    public ?\Closure $hoverHandler = null;

    /** @var \Closure(mixed, Element): void|null */
    public ?\Closure $pointerHandler = null;

    /** `\Closure(float, float): void`（触发坐标）；长按 / 双击走竞技场，不另起定时器 */
    public ?\Closure $longPressHandler = null;

    /** 默认 500ms，与 `WidgetInteraction::onLongPress()` 缺省值一致（改须同改） */
    public float $longPressMs = 500.0;

    /** @var \Closure(float, float): void|null */
    public ?\Closure $doubleTapHandler = null;

    /**
     * 按下是否归本控件（跳过后面的激活，焦点照旧落上）。`Slider` 立的口子。
     */
    public bool $pointerOwnsPress = false;

    /** `\Closure(): void`；平台动作由组合根递进来，框架核心不认识 `WindowHost` */
    public ?\Closure $windowDragHandler = null;

    /** `\Closure(FilesDroppedEvent): void` */
    public ?\Closure $filesDropHandler = null;

    /** `\Closure(KeyEvent, Element): (bool|KeyResult)` */
    public ?\Closure $keyHandler = null;

    /** 空串 = 无提示。存文本不存 Widget：Tooltip 形体归框架，应用只声明"说什么" */
    public string $tooltipText = '';

    /**
     * 激活时浮出的面板**工厂**（不是 Widget）：面板要在开的那一刻才建得出来，
     * 且要收 `Application` 注入的 dismiss 闭包。
     *
     * @var \Closure(\Closure): Widget|null
     */
    public ?\Closure $overlayPanelFactory = null;

    /** 面板宽上限（逻辑像素）；`null` = 框架默认 */
    public ?float $overlayPanelMaxWidth = null;

    /** 面板内容签名（`\Closure(): string`）；`null` = 不声明（框架不传播受控值变化） */
    public ?\Closure $overlaySignature = null;

    /**
     * 共享的"什么都没声明"实例。本类所有写方法都是 clone 后改副本 ⇒ 共享读安全。
     */
    public static function none(): self
    {
        return self::$shared ??= new self();
    }

    private static ?self $shared = null;
}
