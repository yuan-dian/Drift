<?php
declare(strict_types=1);

namespace Drift\Layout;

/**
 * 一串"长度可变段"的**一次构建几何索引**。
 *
 * `ExtentWindow` 只回答"窗口在哪"，但 `Table` 还要反复问"第 j 列从哪开始"、
 * "这点 x 落在哪列"、"窗口内这段有多长"。这些原先各自从 0 累加，列一多就
 * 每帧扫好几遍。本类把起点 / 段长做成前缀索引：建一次，后面都走二分。
 *
 * ★ 索引是**不可变值对象**，生命周期就是一帧几何快照（`TableGeometry`）。
 *   不跨帧缓存、不放盒里、不持脏标记 —— 列宽来自 Widget / 主题 / 拖拽覆盖，
 *   缓存跨帧就要再维护一个失效源，而失效漏一次就是"画面对、点错列"的静默 bug。
 *
 * ★ 坐标系与 `ExtentWindow` 完全一致：`starts[i]` 是第 i 段起点（含前面所有 gap），
 *   `contentWidth()` 只含**内部** gap（末尾那一截不算内容宽）。命中区间把尾部 gap
 *   归左段，所以 `indexAt()` 用的是 `start + extent + gap`，不是 `start + extent`。
 *
 * @api 内部使用
 */
final readonly class ExtentIndex
{
    /** @var list<float> */
    private array $extents;

    /** @var list<float> 长度 = 段数 + 1，末项是哨兵（最后一段的尾端） */
    private array $starts;

    private int $count;

    private float $gap;

    private float $total;

    /**
     * @param list<float> $extents
     * @param list<float> $starts
     */
    private function __construct(array $extents, array $starts, float $gap, float $total)
    {
        $this->extents = $extents;
        $this->starts = $starts;
        $this->gap = $gap;
        $this->total = $total;
        $this->count = \count($extents);
    }

    /** @param list<float> $extents */
    public static function of(array $extents, float $gap): self
    {
        $starts = [];
        $pos = 0.0;
        foreach ($extents as $extent) {
            $starts[] = $pos;
            $pos += $extent + $gap;
        }
        $starts[] = $pos;

        $count = \count($extents);
        // $pos 含每一段之后的 gap；内容宽只含内部 gap ⇒ 末段那一截退回去。
        $total = $count === 0 ? 0.0 : $pos - $gap;

        return new self(\array_values($extents), $starts, $gap, $total);
    }

    public function count(): int
    {
        return $this->count;
    }

    /** 内部 gap 算进去、末尾 gap 不算的内容总长 */
    public function contentWidth(): float
    {
        return $this->total;
    }

    /** 第 `$index` 段的起点；越界回 `null`（调用方自己决定怎么报） */
    public function startAt(int $index): ?float
    {
        if ($index < 0 || $index >= $this->count) {
            return null;
        }

        return $this->starts[$index];
    }

    /**
     * 内容坐标 x ⇒ 段下标（尾部 gap 归左段）。
     *
     * 用 `start + extent + gap` 而不是 `start + extent`：`TableGeometry::colAt()`
     * 的契约是"缝隙归左格"，最后一格的尾部 gap 也属于最后一格。
     */
    public function indexAt(float $contentX): ?int
    {
        $lo = 0;
        $hi = $this->count;
        while ($lo < $hi) {
            $mid = $lo + \intdiv($hi - $lo, 2);
            $edge = $this->starts[$mid] + $this->extents[$mid] + $this->gap;
            if ($edge > $contentX) {
                $hi = $mid;
            } else {
                $lo = $mid + 1;
            }
        }

        return $lo < $this->count ? $lo : null;
    }

    /**
     * 可见窗口 `[first, end)` + 第一段的内容坐标起点。
     *
     * ★ `end` 先算，`first` 只在 `[0, end)` 里找：原 `ExtentWindow` 在
     *   `pos >= to` 时先 break，哪怕后面的段更长也不算可见。这保住零长段与
     *   `to <= 0` 的退化语义（回 `[0, n, 0]`），不是"省一次二分"的改写。
     *
     * @return array{0: int, 1: int, 2: float}
     */
    public function visible(float $offset, float $viewport, float $cache): array
    {
        if ($this->count === 0) {
            return [0, 0, 0.0];
        }

        $from = \max(0.0, $offset - $cache);
        $to = $offset + $viewport + $cache;

        $end = $this->lowerStart($to);
        if ($end === 0) {
            return [0, $this->count, 0.0];
        }

        $first = $this->firstEndAfter($from, $end);
        if ($first === null) {
            return [0, $this->count, 0.0];
        }

        return [$first, $end, $this->starts[$first]];
    }

    /** `[first, end)` 占的内容长度（含内部 gap，不含两端 gap） */
    public function extentOf(int $first, int $end): float
    {
        if ($end <= $first) {
            return 0.0;
        }

        return $this->starts[$end] - $this->starts[$first] - $this->gap;
    }

    /** 第一个起点 ≥ `$value` 的下标；没有就回段数 */
    private function lowerStart(float $value): int
    {
        $lo = 0;
        $hi = $this->count;
        while ($lo < $hi) {
            $mid = $lo + \intdiv($hi - $lo, 2);
            if ($this->starts[$mid] >= $value) {
                $hi = $mid;
            } else {
                $lo = $mid + 1;
            }
        }

        return $lo;
    }

    /** `[0, $limit)` 里第一个"段尾 > `$value`"的下标；没有回 `null` */
    private function firstEndAfter(float $value, int $limit): ?int
    {
        $lo = 0;
        $hi = $limit;
        while ($lo < $hi) {
            $mid = $lo + \intdiv($hi - $lo, 2);
            if ($this->starts[$mid] + $this->extents[$mid] > $value) {
                $hi = $mid;
            } else {
                $lo = $mid + 1;
            }
        }

        return $lo < $limit ? $lo : null;
    }
}
