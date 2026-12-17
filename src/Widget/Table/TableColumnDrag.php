<?php
declare(strict_types=1);

namespace Drift\Widget\Table;

/**
 * 列宽拖拽 + 表头分割线高亮（交互值对象）。
 *
 * 拖动记"起点 + 增量"而不是指针位置：后者会让列宽在按下瞬间缩掉一个手柄宽。
 * 悬停与拖动拆两个 key：拖出表头后 hover 已为 false，但线仍该保持高亮。
 *
 * 宽度夹取（`clampWidth()`）与上报仍在宿主：本对象只存临时量、判"有没有真动过"。
 *
 * @internal 应用只认 `Table`
 */
final class TableColumnDrag
{
    /** 拖拽列宽的起点 x（`null` = 没在拖） */
    private ?float $startX = null;

    private float $startWidth = 0.0;

    /** 拖动中最后一次上报的宽度 —— 抬起/拖出窗口都报它（不回退，应用已采纳） */
    private float $lastWidth = 0.0;

    /** 真的动过没有（纯点一下手柄不算"用户改了列宽"，不产生上报） */
    private bool $moved = false;

    /** 悬停 / 正在拖的列分割线 key（`null` = 都没有）。只影响那条线的颜色，不影响布局 */
    private ?string $hoverKey = null;

    private ?string $dragKey = null;

    public function hoverKey(): ?string
    {
        return $this->hoverKey;
    }

    public function dragKey(): ?string
    {
        return $this->dragKey;
    }

    public function resizing(): bool
    {
        return $this->startX !== null;
    }

    public function startX(): ?float
    {
        return $this->startX;
    }

    public function startWidth(): float
    {
        return $this->startWidth;
    }

    public function lastWidth(): float
    {
        return $this->lastWidth;
    }

    public function moved(): bool
    {
        return $this->moved;
    }

    public function beginResize(string $key, float $startX, float $width): void
    {
        $this->startX = $startX;
        $this->startWidth = $width;
        $this->lastWidth = $width;
        $this->moved = false;
        $this->dragKey = $key;
    }

    /** 记一次已上报的宽度（夹取后变了才调） */
    public function noteWidth(float $width): void
    {
        $this->lastWidth = $width;
        $this->moved = true;
    }

    /**
     * 结束拖动：清掉临时量，交出最后宽度（没真动过 ⇒ `null`，不产生上报）。
     */
    public function endResize(): ?float
    {
        if ($this->startX === null) {
            return null;
        }

        $this->startX = null;
        $this->dragKey = null;

        if (!$this->moved) {
            return null;
        }

        $this->moved = false;

        return $this->lastWidth;
    }

    public function highlighted(string $key): bool
    {
        return $this->hoverKey === $key || $this->dragKey === $key;
    }

    /** 悬停进入 / 离开：只在目标真变了时返回 `true`（调用方据此 `setState`） */
    public function noteHover(string $key, bool $entered): bool
    {
        if ($entered) {
            if ($this->hoverKey === $key) {
                return false;
            }

            $this->hoverKey = $key;

            return true;
        }

        // 别的列的"离开"不该清掉当前悬停列（快速划过时顺序不保证）
        if ($this->hoverKey !== $key) {
            return false;
        }

        $this->hoverKey = null;

        return true;
    }
}
