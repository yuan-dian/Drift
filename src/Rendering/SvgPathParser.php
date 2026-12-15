<?php
declare(strict_types=1);

namespace Drift\Rendering;

/**
 * SVG path `d` 子集解析器（`Path::fromSvg()` 的内部实现，不进公开面）。
 *
 * ★ 支持 `M/m L/l H/h V/v C/c S/s Q/q T/t A/a Z/z`：命令后多组参数按规范重复
 *   （`M` 的后续组是隐式 `L`/`l`），`Z` 之后的绘制从子路径起点隐式续起。
 * ★ 椭圆弧 `A/a` 按 SVG 1.1 F.6.5/F.6.6 转成圆心参数，再按每段 ≤ 90° 转成
 *   三次贝塞尔 —— `Path` 与两端后端只需要多认 `CUBIC` 一种命令。
 * ★ 语法错抛 `InvalidArgumentException`（带字节位置）：未知命令、缺参数、坏数字、
 *   弧标志不是 0/1、非 `M` 开头。空串 / 全空白是合法空路径。
 */
final class SvgPathParser
{
    private const float DEG_TO_RAD = 0.017453292519943295;
    private const float HALF_PI = 1.5707963267948966;
    private const float TWO_PI = 6.283185307179586;

    private int $pos = 0;
    private int $length = 0;

    /** 当前生效命令（重复参数组沿用；`M` 执行一组后变 `L`/`l`） */
    private string $cmd = '';

    /** 已见过 `M`（首命令必须是它） */
    private bool $started = false;

    /** 当前子路径未闭合（`Z` 后置 false） */
    private bool $open = false;

    private float $cx = 0.0;
    private float $cy = 0.0;

    /** 当前子路径起点（`Z` 后回到它） */
    private float $sx = 0.0;
    private float $sy = 0.0;

    /** 上一实际执行的绘制命令（大写；`S`/`T` 反射控制点用） */
    private string $prev = '';

    /** 上一曲线的末控制点（`C`/`S`/`Q`/`T` 后更新） */
    private float $ctrlX = 0.0;
    private float $ctrlY = 0.0;

    private function __construct(
        private readonly string $d,
        private readonly Path $path,
    ) {
        $this->length = \strlen($d);
    }

    public static function parse(string $d): Path
    {
        $parser = new self($d, Path::create());
        $parser->run();

        return $parser->path;
    }

    private function run(): void
    {
        while (true) {
            $this->skipSeparators();
            if ($this->pos >= $this->length) {
                return;
            }
            $ch = $this->d[$this->pos];
            if (($ch >= 'A' && $ch <= 'Z') || ($ch >= 'a' && $ch <= 'z')) {
                $this->pos++;
                if ($ch === 'Z' || $ch === 'z') {
                    // `closePath()` 对未开始的路径是空操作 ⇒ 不先挡住，`"Z"` 会被当成合法空路径
                    if (!$this->started) {
                        $this->fail('路径必须以 M/m 开头');
                    }
                    $this->closePath();
                    $this->cmd = '';
                    continue;
                }
                $this->cmd = $ch;
            } elseif ($this->cmd === '') {
                $this->fail('需要命令字母');
            }
            $this->step($this->cmd);
        }
    }

    private function step(string $cmd): void
    {
        $upper = \strtoupper($cmd);
        $rel = $upper !== $cmd;

        if ($upper === 'M') {
            $x = $this->readNumber();
            $y = $this->readNumber();
            if ($rel) {
                $x += $this->cx;
                $y += $this->cy;
            }
            $this->path->moveTo($x, $y);
            $this->cx = $x;
            $this->cy = $y;
            $this->sx = $x;
            $this->sy = $y;
            $this->started = true;
            $this->open = true;
            $this->prev = 'M';
            // 后续成对坐标是隐式 lineto
            $this->cmd = $rel ? 'l' : 'L';
            return;
        }

        if (!$this->started) {
            $this->fail('路径必须以 M/m 开头');
        }
        if (!$this->open) {
            // Z 之后直接接绘制命令：从子路径起点续起（SVG 1.1 8.3.3）
            $this->path->moveTo($this->sx, $this->sy);
            $this->open = true;
            $this->cx = $this->sx;
            $this->cy = $this->sy;
        }

        if ($upper === 'L') {
            $x = $this->readNumber();
            $y = $this->readNumber();
            if ($rel) {
                $x += $this->cx;
                $y += $this->cy;
            }
            $this->path->lineTo($x, $y);
            $this->cx = $x;
            $this->cy = $y;
            $this->prev = 'L';
            return;
        }

        if ($upper === 'H') {
            $x = $this->readNumber();
            if ($rel) {
                $x += $this->cx;
            }
            $this->path->lineTo($x, $this->cy);
            $this->cx = $x;
            $this->prev = 'H';
            return;
        }

        if ($upper === 'V') {
            $y = $this->readNumber();
            if ($rel) {
                $y += $this->cy;
            }
            $this->path->lineTo($this->cx, $y);
            $this->cy = $y;
            $this->prev = 'V';
            return;
        }

        if ($upper === 'C') {
            $x1 = $this->readNumber();
            $y1 = $this->readNumber();
            $x2 = $this->readNumber();
            $y2 = $this->readNumber();
            $x = $this->readNumber();
            $y = $this->readNumber();
            if ($rel) {
                $baseX = $this->cx;
                $baseY = $this->cy;
                $x1 += $baseX;
                $y1 += $baseY;
                $x2 += $baseX;
                $y2 += $baseY;
                $x += $baseX;
                $y += $baseY;
            }
            $this->path->cubicTo($x1, $y1, $x2, $y2, $x, $y);
            $this->ctrlX = $x2;
            $this->ctrlY = $y2;
            $this->cx = $x;
            $this->cy = $y;
            $this->prev = 'C';
            return;
        }

        if ($upper === 'S') {
            $x2 = $this->readNumber();
            $y2 = $this->readNumber();
            $x = $this->readNumber();
            $y = $this->readNumber();
            if ($rel) {
                $baseX = $this->cx;
                $baseY = $this->cy;
                $x2 += $baseX;
                $y2 += $baseY;
                $x += $baseX;
                $y += $baseY;
            }
            if ($this->prev === 'C' || $this->prev === 'S') {
                $x1 = 2.0 * $this->cx - $this->ctrlX;
                $y1 = 2.0 * $this->cy - $this->ctrlY;
            } else {
                $x1 = $this->cx;
                $y1 = $this->cy;
            }
            $this->path->cubicTo($x1, $y1, $x2, $y2, $x, $y);
            $this->ctrlX = $x2;
            $this->ctrlY = $y2;
            $this->cx = $x;
            $this->cy = $y;
            $this->prev = 'S';
            return;
        }

        if ($upper === 'Q') {
            $x1 = $this->readNumber();
            $y1 = $this->readNumber();
            $x = $this->readNumber();
            $y = $this->readNumber();
            if ($rel) {
                $baseX = $this->cx;
                $baseY = $this->cy;
                $x1 += $baseX;
                $y1 += $baseY;
                $x += $baseX;
                $y += $baseY;
            }
            $this->path->quadTo($x1, $y1, $x, $y);
            $this->ctrlX = $x1;
            $this->ctrlY = $y1;
            $this->cx = $x;
            $this->cy = $y;
            $this->prev = 'Q';
            return;
        }

        if ($upper === 'T') {
            $x = $this->readNumber();
            $y = $this->readNumber();
            if ($rel) {
                $x += $this->cx;
                $y += $this->cy;
            }
            if ($this->prev === 'Q' || $this->prev === 'T') {
                $x1 = 2.0 * $this->cx - $this->ctrlX;
                $y1 = 2.0 * $this->cy - $this->ctrlY;
            } else {
                $x1 = $this->cx;
                $y1 = $this->cy;
            }
            $this->path->quadTo($x1, $y1, $x, $y);
            $this->ctrlX = $x1;
            $this->ctrlY = $y1;
            $this->cx = $x;
            $this->cy = $y;
            $this->prev = 'T';
            return;
        }

        if ($upper === 'A') {
            $rx = $this->readNumber();
            $ry = $this->readNumber();
            $rotation = $this->readNumber();
            $large = $this->readFlag();
            $sweep = $this->readFlag();
            $x = $this->readNumber();
            $y = $this->readNumber();
            if ($rel) {
                $x += $this->cx;
                $y += $this->cy;
            }
            $this->arcTo($rx, $ry, $rotation, $large, $sweep, $x, $y);
            $this->prev = 'A';
            return;
        }

        $this->fail('不支持的命令 ' . $cmd);
    }

    private function closePath(): void
    {
        if (!$this->open) {
            return;
        }
        $this->path->close();
        $this->open = false;
        $this->cx = $this->sx;
        $this->cy = $this->sy;
        $this->prev = 'Z';
    }

    /**
     * 椭圆弧 → 三次贝塞尔串（SVG 1.1 F.6.5 端点→圆心参数，F.6.6 弧长切分）。
     * 半径为 0 或端点重合的退化分支按规范：前者直线、后者整段略去。
     */
    private function arcTo(float $rx, float $ry, float $rotDeg, bool $large, bool $sweep, float $x, float $y): void
    {
        $x1 = $this->cx;
        $y1 = $this->cy;
        if ($x1 === $x && $y1 === $y) {
            return;
        }
        $rx = \abs($rx);
        $ry = \abs($ry);
        if ($rx === 0.0 || $ry === 0.0) {
            $this->path->lineTo($x, $y);
            $this->cx = $x;
            $this->cy = $y;
            return;
        }

        $phi = $rotDeg * self::DEG_TO_RAD;
        $cosPhi = \cos($phi);
        $sinPhi = \sin($phi);
        $dx = ($x1 - $x) / 2.0;
        $dy = ($y1 - $y) / 2.0;
        $x1p = $cosPhi * $dx + $sinPhi * $dy;
        $y1p = -$sinPhi * $dx + $cosPhi * $dy;

        // 半径不足以连接两端点时等比放大
        $lambda = ($x1p * $x1p) / ($rx * $rx) + ($y1p * $y1p) / ($ry * $ry);
        if ($lambda > 1.0) {
            $scale = \sqrt($lambda);
            $rx *= $scale;
            $ry *= $scale;
        }

        $rx2 = $rx * $rx;
        $ry2 = $ry * $ry;
        $x1p2 = $x1p * $x1p;
        $y1p2 = $y1p * $y1p;
        $num = $rx2 * $ry2 - $rx2 * $y1p2 - $ry2 * $x1p2;
        $den = $rx2 * $y1p2 + $ry2 * $x1p2;
        $coef = 0.0;
        if ($den > 0.0 && $num > 0.0) {
            $coef = \sqrt($num / $den);
        }
        if ($large === $sweep) {
            $coef = -$coef;
        }
        $cxp = $coef * $rx * $y1p / $ry;
        $cyp = -$coef * $ry * $x1p / $rx;
        $ccx = $cosPhi * $cxp - $sinPhi * $cyp + ($x1 + $x) / 2.0;
        $ccy = $sinPhi * $cxp + $cosPhi * $cyp + ($y1 + $y) / 2.0;

        $ux = ($x1p - $cxp) / $rx;
        $uy = ($y1p - $cyp) / $ry;
        $vx = (-$x1p - $cxp) / $rx;
        $vy = (-$y1p - $cyp) / $ry;
        $theta = \atan2($uy, $ux);
        $delta = \atan2($ux * $vy - $uy * $vx, $ux * $vx + $uy * $vy);
        if (!$sweep && $delta > 0.0) {
            $delta -= self::TWO_PI;
        } elseif ($sweep && $delta < 0.0) {
            $delta += self::TWO_PI;
        }

        $segments = (int) \ceil(\abs($delta) / self::HALF_PI);
        if ($segments < 1) {
            $segments = 1;
        }
        $step = $delta / (float) $segments;
        // 单段弧的三次贝塞尔控制点系数（≤ 90° 时误差 < 1e-4）
        $alpha = (4.0 / 3.0) * \tan($step / 4.0);

        for ($i = 0; $i < $segments; $i++) {
            $t1 = $theta + (float) $i * $step;
            $t2 = $t1 + $step;
            $sin1 = \sin($t1);
            $cos1 = \cos($t1);
            $sin2 = \sin($t2);
            $cos2 = \cos($t2);

            // 椭圆局部坐标（rx·cos, ry·sin）与其切向导数（−rx·sin, ry·cos）
            $lx1 = $rx * $cos1;
            $ly1 = $ry * $sin1;
            $lx2 = $rx * $cos2;
            $ly2 = $ry * $sin2;
            $ldx1 = -$rx * $sin1;
            $ldy1 = $ry * $cos1;
            $ldx2 = -$rx * $sin2;
            $ldy2 = $ry * $cos2;

            // 局部 → 用户空间：点旋转后平移圆心，导数只旋转
            $p1x = $cosPhi * $lx1 - $sinPhi * $ly1 + $ccx;
            $p1y = $sinPhi * $lx1 + $cosPhi * $ly1 + $ccy;
            $p2x = $cosPhi * $lx2 - $sinPhi * $ly2 + $ccx;
            $p2y = $sinPhi * $lx2 + $cosPhi * $ly2 + $ccy;
            $d1x = $cosPhi * $ldx1 - $sinPhi * $ldy1;
            $d1y = $sinPhi * $ldx1 + $cosPhi * $ldy1;
            $d2x = $cosPhi * $ldx2 - $sinPhi * $ldy2;
            $d2y = $sinPhi * $ldx2 + $cosPhi * $ldy2;

            $ex = $p2x;
            $ey = $p2y;
            if ($i === $segments - 1) {
                // 末段终点钉在精确目标点，避免累积误差
                $ex = $x;
                $ey = $y;
            }
            $this->path->cubicTo(
                $p1x + $alpha * $d1x,
                $p1y + $alpha * $d1y,
                $p2x - $alpha * $d2x,
                $p2y - $alpha * $d2y,
                $ex,
                $ey,
            );
        }
        $this->cx = $x;
        $this->cy = $y;
    }

    private function skipSeparators(): void
    {
        while ($this->pos < $this->length) {
            $ch = $this->d[$this->pos];
            if ($ch === ' ' || $ch === "\t" || $ch === "\n" || $ch === "\r" || $ch === "\f" || $ch === ',') {
                $this->pos++;
                continue;
            }
            return;
        }
    }

    private function readNumber(): float
    {
        $this->skipSeparators();
        $start = $this->pos;
        $p = $start;
        $len = $this->length;
        if ($p < $len) {
            $ch = $this->d[$p];
            if ($ch === '+' || $ch === '-') {
                $p++;
            }
        }
        $digits = 0;
        while ($p < $len && $this->d[$p] >= '0' && $this->d[$p] <= '9') {
            $p++;
            $digits++;
        }
        if ($p < $len && $this->d[$p] === '.') {
            $p++;
            while ($p < $len && $this->d[$p] >= '0' && $this->d[$p] <= '9') {
                $p++;
                $digits++;
            }
        }
        if ($digits === 0) {
            $this->fail('需要数字');
        }
        if ($p < $len && ($this->d[$p] === 'e' || $this->d[$p] === 'E')) {
            $q = $p + 1;
            if ($q < $len && ($this->d[$q] === '+' || $this->d[$q] === '-')) {
                $q++;
            }
            $expDigits = 0;
            while ($q < $len && $this->d[$q] >= '0' && $this->d[$q] <= '9') {
                $q++;
                $expDigits++;
            }
            if ($expDigits === 0) {
                $this->fail('指数缺少数字');
            }
            $p = $q;
        }
        $this->pos = $p;
        $raw = \substr($this->d, $start, $p - $start);

        return (float) $raw;
    }

    private function readFlag(): bool
    {
        $this->skipSeparators();
        if ($this->pos >= $this->length) {
            $this->fail('缺少弧标志位');
        }
        $ch = $this->d[$this->pos];
        if ($ch !== '0' && $ch !== '1') {
            $this->fail('弧标志位必须是 0 或 1');
        }
        $this->pos++;

        return $ch === '1';
    }

    private function fail(string $message): never
    {
        throw new \InvalidArgumentException('SVG path 第 ' . $this->pos . ' 字节：' . $message);
    }
}
