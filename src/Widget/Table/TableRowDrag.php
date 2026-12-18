<?php
declare(strict_types=1);

namespace Drift\Widget\Table;

/**
 * 行区拖选（交互值对象）：按下起点 + 正在拖到的格 + 起判阈值。
 *
 * 锚点是**下标**（手势是"按下那一刻"），不是 key —— 与 `TableState::$anchor`
 * 的点击语义锚点（存 key、跟数据走）刻意分开。
 *
 * 拖动中刻意不逐帧上报：受控选区应用收到上报才会变，逐帧上报等于每帧
 * `setState`；高亮靠本对象的 `$to` 自画（`rowSpan()` / `cellRange()`）。
 *
 * @internal 应用只认 `Table`
 */
final class TableRowDrag
{
    /** 拖动起判阈值（逻辑像素）—— 手抖几像素不该把"点行"变成"选一片" */
    private const float SLOP = 4.0;

    /** @var array{row: int, col: int}|null 按下那一刻的格（`null` = 没按住） */
    private ?array $anchor = null;

    /** @var array{row: int, col: int}|null 正在拖到的格（`null` = 按住了但还没过阈值 ⇒ 仍是普通点击） */
    private ?array $to = null;

    /** 按下时的根坐标（判阈值用；拖动中不再需要） */
    private float $startX = 0.0;

    private float $startY = 0.0;

    /** @return array{row: int, col: int}|null */
    public function anchor(): ?array
    {
        return $this->anchor;
    }

    /** @return array{row: int, col: int}|null */
    public function to(): ?array
    {
        return $this->to;
    }

    public function active(): bool
    {
        return $this->anchor !== null;
    }

    public function dragging(): bool
    {
        return $this->to !== null;
    }

    public function begin(int $row, int $col, float $x, float $y): void
    {
        $this->anchor = ['row' => $row, 'col' => $col];
        $this->to = null;
        $this->startX = $x;
        $this->startY = $y;
    }

    /**
     * 推进拖动：过了阈值才置 `$to`。返回 `true` = `$to` 真的变了（调用方要标脏）。
     *
     * 阈值按**总位移**判（欧氏距离），不是单轴：格级选择的主手势是同一行内横拖，
     * 只看 y 会让它永远停在点击。
     */
    public function extend(int $row, int $col, float $x, float $y): bool
    {
        if ($this->anchor === null) {
            return false;
        }

        if ($this->to === null) {
            $dx = $x - $this->startX;
            $dy = $y - $this->startY;
            if ($dx * $dx + $dy * $dy < self::SLOP * self::SLOP) {
                return false;   // 还在"手抖"范围内：这一次仍然是点击
            }

            $this->to = ['row' => $row, 'col' => $col];

            return true;
        }

        if ($row === $this->to['row'] && $col === $this->to['col']) {
            return false;
        }

        $this->to = ['row' => $row, 'col' => $col];

        return true;
    }

    /**
     * 松手：清掉并交出 `[anchor, to]`（`to === null` ⇒ 只是点击，没有要擦的也没有要报的）。
     *
     * @return array{0: array{row: int, col: int}|null, 1: array{row: int, col: int}|null}
     */
    public function end(): array
    {
        $anchor = $this->anchor;
        $to = $this->to;

        $this->anchor = null;
        $this->to = null;
        $this->startX = 0.0;
        $this->startY = 0.0;

        return [$anchor, $to];
    }

    /** 失焦 / 取消：拖动收不到 up 时清干净，否则高亮一直挂到下一次点击 */
    public function cancel(): void
    {
        $this->anchor = null;
        $this->to = null;
        $this->startX = 0.0;
        $this->startY = 0.0;
    }

    /**
     * 拖动中的行区间（闭区间；`null` = 没在拖）—— 整行选择行为的底色用。
     *
     * @return array{0: int, 1: int}|null
     */
    public function rowSpan(): ?array
    {
        if ($this->anchor === null || $this->to === null) {
            return null;
        }

        return [
            \min($this->anchor['row'], $this->to['row']),
            \max($this->anchor['row'], $this->to['row']),
        ];
    }

    /**
     * 拖动中的格矩形（闭区间；`null` = 没在拖）—— 格级选择行为的底色用。
     *
     * @return array{rowLow: int, rowHigh: int, colLow: int, colHigh: int}|null
     */
    public function cellRange(): ?array
    {
        if ($this->anchor === null || $this->to === null) {
            return null;
        }

        return [
            'rowLow' => \min($this->anchor['row'], $this->to['row']),
            'rowHigh' => \max($this->anchor['row'], $this->to['row']),
            'colLow' => \min($this->anchor['col'], $this->to['col']),
            'colHigh' => \max($this->anchor['col'], $this->to['col']),
        ];
    }
}
