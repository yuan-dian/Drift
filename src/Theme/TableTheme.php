<?php
declare(strict_types=1);

namespace Drift\Theme;

use Drift\Rendering\Color;
use Drift\Rendering\ColorToken;

/**
 * 表格的配色决策，集中一处。
 *
 * 字段全可空，`null` = 按全局主题推导。于是应用只覆盖关心的那一项：
 * `ThemeData::light()->withExtension(new TableTheme(selectedFill: $c))`，
 * 其余仍跟着主题走。
 *
 * ★ 解析方法收 `ThemeData` 而不是构造时持有：本类存在 `ThemeData` 里，
 *   构造时那个主题还没建成，谈不上持有。
 * ★ 只收业务参数（选中 / 悬停 / 斑马），不收 `TableSelectionBehavior` 这类
 *   Widget 层枚举 —— 主题层不该反向依赖控件层。
 *
 * @api
 */
final class TableTheme implements ThemeExtension
{
    /** 选中底：`Accent` 压到 36/255，够看出行被选中又不盖住文字。 */
    private const int SELECTED_ALPHA = 36;

    /**
     * @param ?Color $selectedFill 选中的行 / 格底
     * @param ?Color $hoverFill    指针悬停的行底
     * @param ?Color $stripedFill  斑马纹的奇数行底
     * @param ?Color $sortArrow    排序方向箭头
     * @param ?Color $divider      列右缘分割线
     * @param ?Color $activeDivider 指针停靠或正在拖动的分割线（"这里能拖"的事前提示）
     */
    public function __construct(
        private readonly ?Color $selectedFill = null,
        private readonly ?Color $hoverFill = null,
        private readonly ?Color $stripedFill = null,
        private readonly ?Color $sortArrow = null,
        private readonly ?Color $divider = null,
        private readonly ?Color $activeDivider = null,
    ) {
    }

    public function key(): string
    {
        return self::class;
    }

    /**
     * 选中行 / 格的底色。
     *
     * @api
     */
    public function selectedFill(ThemeData $theme): Color
    {
        return $this->selectedFill ?? $theme->color(ColorToken::Accent)->withAlpha(self::SELECTED_ALPHA);
    }

    /**
     * 指针悬停的行底。
     *
     * @api
     */
    public function hoverFill(ThemeData $theme): Color
    {
        return $this->hoverFill ?? $theme->color(ColorToken::Hover);
    }

    /**
     * 斑马纹的奇数行底。
     *
     * @api
     */
    public function stripedFill(ThemeData $theme): Color
    {
        return $this->stripedFill ?? $theme->color(ColorToken::Pane);
    }

    /**
     * 排序方向箭头。
     *
     * @api
     */
    public function sortArrow(ThemeData $theme): Color
    {
        return $this->sortArrow ?? $theme->color(ColorToken::Accent);
    }

    /**
     * 列右缘分割线（平时）。
     *
     * @api
     */
    public function divider(ThemeData $theme): Color
    {
        return $this->divider ?? $theme->color(ColorToken::Border);
    }

    /**
     * 指针停靠或正在拖动的分割线 —— "这里能拖"的事前提示。
     *
     * @api
     */
    public function activeDivider(ThemeData $theme): Color
    {
        return $this->activeDivider ?? $theme->color(ColorToken::Accent);
    }

    private static ?self $fallback = null;

    /**
     * 未挂扩展时的实例。
     *
     * ★ **必须驻留**：`selectedFill()` 每行调一次，每次 new 一个全空对象就是
     *   每行一次分配。字段全 readonly 且不变，共享同一个实例没有副作用。
     *
     * @internal
     */
    public static function fallback(): self
    {
        return self::$fallback ??= new self();
    }
}
