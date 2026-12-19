<?php
declare(strict_types=1);

namespace Drift\Rendering;

use Drift\Geometry\Rect;

/**
 * 矢量路径（`PATH` / `CLIP_PATH` 的载体，Extended 层）。
 *
 * **为什么不是不可变值对象**：路径在 `CustomPainter::paint()` 里**逐段构造**
 * （fluent `moveTo()->lineTo()...`），每段都返回新实例 = 每段一次全量拷贝，
 * 而一条路径只有几到几十段 —— 用不可变换来的"值语义"没有消费者，只换来
 * 分配。等真实用法证明需要共享/比较路径时，再收成 builder + immutable
 * snapshot（与 `DisplayList` 同思路：先用扁平数组）。
 *
 * ★ 它是**几何数据**，不是命令缓冲：没有 save/restore，没有变换 —— 画布上的
 *   位移在 `translate()`，而"归一化图形 → 目标尺寸"是**构造期**的坐标换算
 *   （{@see self::scaled()}）：`Canvas` 没有 `scale`，缩放只能在这里一次做完。
 * ★ 裁剪路径（`pushClipPath`）复用同一个类型：填充路径与裁剪路径的几何表达
 *   完全一致，差别只在画布怎么用它。
 * ★ 两条构造入口：fluent 构造（`moveTo()` / `cubicTo()` …）与 `fromSvg()`（标准
 *   SVG path `d` 数据，内部解析成同一张命令表）；下游只认命令表，不关心来源。
 *
 * @api
 */
final class Path
{
    public const int CMD_MOVE = 1;
    public const int CMD_LINE = 2;
    public const int CMD_QUAD = 3;
    public const int CMD_CLOSE = 4;
    public const int CMD_CUBIC = 5;

    /**
     * 扁平命令表：`[cmd, x1, y1, x2, y2, x3, y3]` 每项七槽。
     * MOVE/LINE 用 x1,y1；QUAD 用控制点 x1,y1 与终点 x2,y2；CUBIC 用两个控制点
     * x1,y1 / x2,y2 与终点 x3,y3；未用的槽与 CLOSE 的参数一律 0。
     *
     * @var list<array{int, float, float, float, float, float, float}>
     */
    private array $commands = [];

    private ?string $signature = null;

    public static function create(): self
    {
        return new self();
    }

    /**
     * SVG path `d` 串 → 路径（支持的命令与容错见 `SvgPathParser`）。
     *
     * ★ 坐标按 SVG 用户单位原样收下（不猜 viewBox）；要落到 0..1 方格再
     *   `scaled(1.0 / $viewBox)`（`Icon::svg()` 就是这么做的）。
     * ★ 语法错抛 `InvalidArgumentException`（消息带字节位置），不静默跳过坏段。
     */
    public static function fromSvg(string $d): self
    {
        return SvgPathParser::parse($d);
    }

    public function moveTo(float $x, float $y): self
    {
        $this->commands[] = [self::CMD_MOVE, $x, $y, 0.0, 0.0, 0.0, 0.0];
        $this->signature = null;

        return $this;
    }

    public function lineTo(float $x, float $y): self
    {
        $this->commands[] = [self::CMD_LINE, $x, $y, 0.0, 0.0, 0.0, 0.0];
        $this->signature = null;

        return $this;
    }

    /** 二次贝塞尔：控制点 (cx,cy)，终点 (x,y) */
    public function quadTo(float $cx, float $cy, float $x, float $y): self
    {
        $this->commands[] = [self::CMD_QUAD, $cx, $cy, $x, $y, 0.0, 0.0];
        $this->signature = null;

        return $this;
    }

    /** 三次贝塞尔：控制点 (c1x,c1y) / (c2x,c2y)，终点 (x,y) */
    public function cubicTo(float $c1x, float $c1y, float $c2x, float $c2y, float $x, float $y): self
    {
        $this->commands[] = [self::CMD_CUBIC, $c1x, $c1y, $c2x, $c2y, $x, $y];
        $this->signature = null;

        return $this;
    }

    public function close(): self
    {
        $this->commands[] = [self::CMD_CLOSE, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0];
        $this->signature = null;

        return $this;
    }

    /**
     * 便捷：四条边的矩形路径（闭合）。
     *
     * ★ 只加直角矩形：圆角矩形交给 `drawRect(rect, paint, radius)`（已有的
     *   `ROUND_RECT` op），不在这里复制一份圆角几何。
     */
    public function addRect(Rect $rect): self
    {
        $this->moveTo($rect->left, $rect->top);
        $this->lineTo($rect->right(), $rect->top);
        $this->lineTo($rect->right(), $rect->bottom());
        $this->lineTo($rect->left, $rect->bottom());
        $this->close();
        return $this;
    }

    public function isEmpty(): bool
    {
        return $this->commands === [];
    }

    /**
     * 所有坐标乘以 `$factor`（就地，与其余构造方法同一条"builder 可变"约定）。
     *
     * ★ 这是**构造期**的几何换算，不是画布变换：`Canvas` 没有 `scale`，归一化的
     *   图形（0..1 方格）只能在建路径时一次乘到目标尺寸（{@see \Drift\Widget\IconSet}）。
     * ★ 线宽不在此列 —— 它由消费方按最终尺寸另给（`RenderIcon` / `RenderButton`）。
     * ★ 就地改 ⇒ 同一份归一化路径要画两个尺寸时必须先 `clone`。
     */
    public function scaled(float $factor): self
    {
        $out = [];
        foreach ($this->commands as $cmd) {
            $out[] = [
                $cmd[0],
                $cmd[1] * $factor,
                $cmd[2] * $factor,
                $cmd[3] * $factor,
                $cmd[4] * $factor,
                $cmd[5] * $factor,
                $cmd[6] * $factor,
            ];
        }
        $this->commands = $out;
        $this->signature = null;

        return $this;
    }

    /**
     * 命令表指纹：几何不变则稳定，任何改动后重算。缓存键用。
     *
     * @internal
     */
    public function signature(): string
    {
        if ($this->signature !== null) {
            return $this->signature;
        }
        $parts = [];
        foreach ($this->commands as $cmd) {
            $parts[] = \pack(
                'Nd6',
                (int) $cmd[0],
                (float) $cmd[1],
                (float) $cmd[2],
                (float) $cmd[3],
                (float) $cmd[4],
                (float) $cmd[5],
                (float) $cmd[6],
            );
        }
        $this->signature = \implode('', $parts);

        return $this->signature;
    }

    public function commandCount(): int
    {
        return count($this->commands);
    }

    /**
     * 命令表副本（PHP 数组 COW：调用方不写就不拷贝）。
     *
     * @return list<array{int, float, float, float, float, float, float}>
     */
    public function commands(): array
    {
        return $this->commands;
    }
}
