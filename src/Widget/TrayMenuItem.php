<?php
declare(strict_types=1);

namespace Drift\Widget;

/**
 * 托盘右键菜单的一项（应用侧描述，不是 Widget）。
 *
 * ```php
 * TrayMenuItem::make('显示主窗口')->onSelect(fn () => ...)
 * TrayMenuItem::make('静音')->checked(true)->onSelect(fn () => ...)
 * TrayMenuItem::separator()
 * ```
 *
 * ★ 与 `Menu\MenuItem` 分开：不是窗口内渲染树节点，而是下发给系统托盘的原生菜单
 *   数据 —— 文字/勾选/禁用由系统画、交互与可访问性由系统给，所以没有 role/chord。
 * ★ 链式不调 `mutate()`（同 `Snackbar`）：在 `setTrayMenu()` 时被消费，没有封存纪律。
 *
 * @api
 */
final class TrayMenuItem
{
    private bool $enabled = true;

    private bool $checked = false;

    private bool $separator = false;

    private ?\Closure $onSelect = null;

    private function __construct(private readonly string $label)
    {
    }

    public static function make(string $label): self
    {
        return new self($label);
    }

    /** 分隔线（占一个 id，不响应点击） */
    public static function separator(): self
    {
        $self = new self('');
        $self->separator = true;

        return $self;
    }

    /** 置为可用/禁用（`false` = 灰显、点不动） */
    public function enabled(bool $enabled = true): static
    {
        $this->enabled = $enabled;

        return $this;
    }

    /** 置为勾选/未勾选（`true` = 左侧打勾） */
    public function checked(bool $checked = true): static
    {
        $this->checked = $checked;

        return $this;
    }

    /**
     * 选中时的回调（在帧边界、由系统菜单事件回灌后调用；不绑 = 点击无动作，可作纯展示项）。
     *
     * ★ 回调存应用作用域（寿命 = 进程），不随页面卸载注销 —— 别依赖已卸载的页面状态。
     */
    public function onSelect(\Closure $handler): static
    {
        $this->onSelect = $handler;

        return $this;
    }

    public function labelValue(): string
    {
        return $this->label;
    }

    public function enabledValue(): bool
    {
        return $this->enabled;
    }

    public function checkedValue(): bool
    {
        return $this->checked;
    }

    public function separatorValue(): bool
    {
        return $this->separator;
    }

    public function handlerValue(): ?\Closure
    {
        return $this->onSelect;
    }
}
