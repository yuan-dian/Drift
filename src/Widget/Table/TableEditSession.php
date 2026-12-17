<?php
declare(strict_types=1);

namespace Drift\Widget\Table;

use Drift\Text\TextDraft;

/**
 * 单元格编辑会话（交互值对象）：正在编辑的格 + 草稿 + 原文本 + 文字拖选开关。
 *
 * 编辑态必须住表上：行被虚拟化回收时草稿跟着蒸发。
 * 格身份存 **行 key + 列 key**（不存下标）：排序 / 过滤会在会话中途换行序，
 * 下标会把 A 的修改写进 B。
 * 文本 / 插入符 / 选区同源（`TextDraft`），分开存会出现"插入符与高亮不在同一处"。
 *
 * 本对象只管会话状态；`EditableText` 接口方法（`caretRect()` 等）与回调留在宿主。
 *
 * @internal 应用只认 `Table`
 */
final class TableEditSession
{
    /**
     * 正在编辑的格：**行 key + 列 key**（`null` = 没在编辑）。
     *
     * @var array{row: string|int, col: string}|null
     */
    private ?array $ref = null;

    /** 编辑中的草稿（`null` = 没在编辑） */
    private ?TextDraft $draft = null;

    /** 进入编辑时的原文本（判"值到底改没改"，同值不回调 —— G2：宁可少报） */
    private string $origin = '';

    /** 正在编辑格里拖选文字（`true` = 本次拖动手势归草稿，不框选格子） */
    private bool $textDragging = false;

    public function isEditing(): bool
    {
        return $this->ref !== null;
    }

    /** @return array{row: string|int, col: string}|null */
    public function ref(): ?array
    {
        return $this->ref;
    }

    public function draft(): ?TextDraft
    {
        return $this->draft;
    }

    public function textDragging(): bool
    {
        return $this->textDragging;
    }

    public function setTextDragging(bool $on): void
    {
        $this->textDragging = $on;
    }

    /**
     * 开一个会话。`$caret` 非 null ⇒ 插入符落到该偏移（指针双击进编辑时按指针位置算）。
     *
     * @param array{row: string|int, col: string} $ref
     */
    public function start(array $ref, string $seed, ?int $caret): void
    {
        $draft = new TextDraft($seed);
        if ($caret !== null) {
            $draft->moveCaret($caret);
        }

        $this->ref = $ref;
        $this->draft = $draft;
        $this->origin = $seed;
        $this->textDragging = false;
    }

    /**
     * 提交前取值（**不清会话**）：`[ref, 当前文本, 是否改过]`（`null` = 没会话）。
     *
     * @return array{0: array{row: string|int, col: string}, 1: string, 2: bool}|null
     */
    public function pending(): ?array
    {
        if ($this->ref === null || $this->draft === null) {
            return null;
        }

        $value = $this->draft->text();

        return [$this->ref, $value, $value !== $this->origin];
    }

    /** 结束会话（提交 / 取消共用）：清干净，不回调 */
    public function clear(): void
    {
        $this->ref = null;
        $this->draft = null;
        $this->origin = '';
        $this->textDragging = false;
    }

    /** 当前会话是不是**正好这一格**（按 key 比） */
    public function matches(string|int $rowKey, string $colKey): bool
    {
        return $this->ref !== null
            && $this->ref['row'] === $rowKey
            && $this->ref['col'] === $colKey;
    }
}
