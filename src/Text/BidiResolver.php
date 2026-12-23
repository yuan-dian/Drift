<?php
declare(strict_types=1);

namespace Drift\Text;

use Drift\Geometry\TextDirection;
use Drift\Text\Unicode\Data\BidiData;
use Drift\Text\Unicode\UnicodeData;

/**
 * UAX #9 双向文本算法（Unicode 16.0，默认规则集）。
 *
 * ★ 单段落输入（`B` 段落分隔符按 X8 结束显式状态、按 L1 重置级别；段落基础方向由
 *   `$base` 给或 `null` 走 P2/P3）。输出每码位最终级别（X9 删除字符为 `-1`）与
 *   视觉顺序；镜像（L4）与整形归调用方（{@see UnicodeData::bidiMirror()}）。
 * ★ 规则逐条对应 P2/P3、X1–X10、W1–W7、N0–N2、I1–I2、L1–L2；顺序即规范顺序。
 *
 * @api
 */
final class BidiResolver
{
    private const int MAX_DEPTH = 125;
    private const int OV_NEUTRAL = 0;
    private const int OV_L = 1;
    private const int OV_R = 2;

    /** @var list<int> */
    private array $orig = [];

    /** @var list<int> */
    private array $types = [];

    /** @var list<int> */
    private array $levels = [];

    /** @var list<bool> */
    private array $removed = [];

    /** @var list<int> */
    private array $codepoints = [];

    /** @var list<int> */
    private array $offsets = [];

    /** @var array<int, int> 隔离起始符下标 → 匹配 PDI 下标 */
    private array $matchingPdi = [];

    private int $n = 0;

    private int $baseLevel = 0;

    private function __construct()
    {
    }

    /**
     * @param TextDirection|null $base 段落基础方向；`null` = 按 P2/P3 由首强字符推断
     */
    public static function resolve(string $text, ?TextDirection $base = null): BidiResult
    {
        if ($text === '') {
            return new BidiResult($base !== null && $base->isRtl() ? 1 : 0, [], [], []);
        }

        if ($base === null || !$base->isRtl()) {
            $plain = self::plainLtr($text);
            if ($plain !== null) {
                return $plain;
            }
        }

        return (new self())->run($text, $base);
    }

    /**
     * 纯 LTR 快路：只有 L / EN / ES / ET / CS / WS / ON 且段落方向为 LTR ⇒
     * 全 0 级、逻辑序即视觉序（W7、N1/N2、I1/I2 的直出结果）；其余类落回完整算法。
     */
    private static function plainLtr(string $text): ?BidiResult
    {
        $offsets = [];
        foreach (Utf8::decode($text) as [$codepoint, $offset]) {
            $class = UnicodeData::bidiClass($codepoint);
            if ($class !== BidiData::L && $class !== BidiData::EN && $class !== BidiData::ES
                && $class !== BidiData::ET && $class !== BidiData::CS && $class !== BidiData::WS
                && $class !== BidiData::ON) {
                return null;
            }
            $offsets[] = $offset;
        }
        $n = \count($offsets);
        if ($n === 0) {
            return null;
        }

        return new BidiResult(0, \array_fill(0, $n, 0), $offsets, \range(0, $n - 1));
    }

    private function run(string $text, ?TextDirection $base): BidiResult
    {
        $chars = Utf8::decode($text);
        $this->n = \count($chars);
        foreach ($chars as $i => [$cp, $offset]) {
            $this->codepoints[$i] = $cp;
            $this->offsets[$i] = $offset;
            $this->orig[$i] = UnicodeData::bidiClass($cp);
        }
        $this->types = $this->orig;

        // 预计算隔离起始符与匹配 PDI（X5c 的 FSI 与 BD13 都用它）
        $stack = [];
        for ($i = 0; $i < $this->n; $i++) {
            $t = $this->orig[$i];
            if ($t === BidiData::LRI || $t === BidiData::RLI || $t === BidiData::FSI) {
                $stack[] = $i;
            } elseif ($t === BidiData::PDI && $stack !== []) {
                $init = \array_pop($stack);
                $this->matchingPdi[$init] = $i;
            }
        }

        $this->baseLevel = $base === null
            ? $this->firstStrongLevel(0, $this->n - 1)
            : ($base->isRtl() ? 1 : 0);
        $this->levels = \array_fill(0, $this->n, $this->baseLevel);
        $this->removed = \array_fill(0, $this->n, false);

        $this->explicitLevels();
        $this->resolveImplicit();

        return new BidiResult($this->baseLevel, $this->levels, $this->offsets, $this->visualOrder());
    }

    /**
     * P2/P3：范围内首个强字符（L / R / AL）的方向（1 = RTL）；跳过隔离内容。
     */
    private function firstStrongLevel(int $from, int $to): int
    {
        for ($i = $from; $i <= $to; $i++) {
            $t = $this->orig[$i];
            if ($t === BidiData::L) {
                return 0;
            }
            if ($t === BidiData::R || $t === BidiData::AL) {
                return 1;
            }
            if ($t === BidiData::LRI || $t === BidiData::RLI || $t === BidiData::FSI) {
                if (isset($this->matchingPdi[$i])) {
                    $i = $this->matchingPdi[$i];
                } else {
                    return 0;
                }
            }
        }

        return 0;
    }

    /** X1–X8：显式嵌入 / 覆盖 / 隔离 */
    private function explicitLevels(): void
    {
        $stackLevel = [$this->baseLevel];
        $stackOverride = [self::OV_NEUTRAL];
        $stackIsolate = [false];
        $top = 0;
        $overflowIsolate = 0;
        $overflowEmbedding = 0;
        $validIsolate = 0;

        for ($i = 0; $i < $this->n; $i++) {
            $t = $this->orig[$i];

            if ($t === BidiData::RLE || $t === BidiData::LRE
                || $t === BidiData::RLO || $t === BidiData::LRO) {
                $this->levels[$i] = $stackLevel[$top];
                $this->removed[$i] = true;
                $cur = $stackLevel[$top];
                $odd = $t === BidiData::RLE || $t === BidiData::RLO;
                $newLevel = $odd ? (($cur + 1) | 1) : (($cur + 2) & ~1);
                if ($newLevel <= self::MAX_DEPTH && $overflowIsolate === 0 && $overflowEmbedding === 0) {
                    $stackLevel[] = $newLevel;
                    $stackOverride[] = $t === BidiData::RLO
                        ? self::OV_R
                        : ($t === BidiData::LRO ? self::OV_L : self::OV_NEUTRAL);
                    $stackIsolate[] = false;
                    $top++;
                } elseif ($overflowIsolate === 0) {
                    $overflowEmbedding++;
                }
                continue;
            }

            if ($t === BidiData::RLI || $t === BidiData::LRI || $t === BidiData::FSI) {
                $this->levels[$i] = $stackLevel[$top];
                $ov = $stackOverride[$top];
                if ($ov !== self::OV_NEUTRAL) {
                    $this->types[$i] = $ov === self::OV_L ? BidiData::L : BidiData::R;
                }
                $rtl = $t === BidiData::RLI;
                if ($t === BidiData::FSI) {
                    $end = isset($this->matchingPdi[$i]) ? $this->matchingPdi[$i] - 1 : $this->n - 1;
                    $rtl = $this->firstStrongLevel($i + 1, $end) === 1;
                }
                $cur = $stackLevel[$top];
                $newLevel = $rtl ? (($cur + 1) | 1) : (($cur + 2) & ~1);
                if ($newLevel <= self::MAX_DEPTH && $overflowIsolate === 0 && $overflowEmbedding === 0) {
                    $validIsolate++;
                    $stackLevel[] = $newLevel;
                    $stackOverride[] = self::OV_NEUTRAL;
                    $stackIsolate[] = true;
                    $top++;
                } else {
                    $overflowIsolate++;
                }
                continue;
            }

            if ($t === BidiData::PDI) {
                if ($overflowIsolate > 0) {
                    $overflowIsolate--;
                } elseif ($validIsolate > 0) {
                    $overflowEmbedding = 0;
                    while (!$stackIsolate[$top]) {
                        \array_pop($stackLevel);
                        \array_pop($stackOverride);
                        \array_pop($stackIsolate);
                        $top--;
                    }
                    \array_pop($stackLevel);
                    \array_pop($stackOverride);
                    \array_pop($stackIsolate);
                    $top--;
                    $validIsolate--;
                }
                $this->levels[$i] = $stackLevel[$top];
                $ov = $stackOverride[$top];
                if ($ov !== self::OV_NEUTRAL) {
                    $this->types[$i] = $ov === self::OV_L ? BidiData::L : BidiData::R;
                }
                continue;
            }

            if ($t === BidiData::PDF) {
                $this->levels[$i] = $stackLevel[$top];
                $this->removed[$i] = true;
                if ($overflowIsolate > 0) {
                    // 落在溢出隔离内：忽略
                } elseif ($overflowEmbedding > 0) {
                    $overflowEmbedding--;
                } elseif (!$stackIsolate[$top] && $top >= 1) {
                    \array_pop($stackLevel);
                    \array_pop($stackOverride);
                    \array_pop($stackIsolate);
                    $top--;
                }
                continue;
            }

            if ($t === BidiData::B) {
                // X8：段落分隔符归段落基础级别，显式状态全部终止
                $this->levels[$i] = $this->baseLevel;
                $stackLevel = [$this->baseLevel];
                $stackOverride = [self::OV_NEUTRAL];
                $stackIsolate = [false];
                $top = 0;
                $overflowIsolate = 0;
                $overflowEmbedding = 0;
                $validIsolate = 0;
                continue;
            }

            if ($t === BidiData::BN) {
                $this->levels[$i] = $stackLevel[$top];
                $this->removed[$i] = true;
                continue;
            }

            // X6
            $this->levels[$i] = $stackLevel[$top];
            $ov = $stackOverride[$top];
            if ($ov !== self::OV_NEUTRAL) {
                $this->types[$i] = $ov === self::OV_L ? BidiData::L : BidiData::R;
            }
        }
    }

    /** X9 / X10 / W1–W7 / N0–N2 / I1–I2 / L1（L2 在 visualOrder()） */
    private function resolveImplicit(): void
    {
        $n = $this->n;
        // sos/eos 用 X 阶段（显式）级别，不能被前一个序列的 I1/I2 修改影响
        $explicit = $this->levels;
        $keep = [];
        for ($i = 0; $i < $n; $i++) {
            if ($this->removed[$i]) {
                $this->levels[$i] = -1;
            } else {
                $keep[] = $i;
            }
        }
        $m = \count($keep);
        if ($m === 0) {
            return;
        }

        // X10：level run → BD13 隔离 run 序列
        $runs = [];
        $runOf = [];
        $cur = [];
        $prevLevel = -1;
        foreach ($keep as $char) {
            $lvl = $this->levels[$char];
            if ($cur !== [] && $lvl !== $prevLevel) {
                $ri = \count($runs);
                $runs[] = $cur;
                foreach ($cur as $c) {
                    $runOf[$c] = $ri;
                }
                $cur = [];
            }
            $cur[] = $char;
            $prevLevel = $lvl;
        }
        if ($cur !== []) {
            $ri = \count($runs);
            $runs[] = $cur;
            foreach ($cur as $c) {
                $runOf[$c] = $ri;
            }
        }

        $prevKeep = [];
        $nextKeep = [];
        for ($p = 0; $p < $m; $p++) {
            $char = $keep[$p];
            $prevKeep[$char] = $p > 0 ? $keep[$p - 1] : -1;
            $nextKeep[$char] = $p + 1 < $m ? $keep[$p + 1] : -1;
        }

        $runCount = \count($runs);
        $used = \array_fill(0, $runCount, false);
        $seqs = [];
        for ($ri = 0; $ri < $runCount; $ri++) {
            if ($used[$ri]) {
                continue;
            }
            $seq = [];
            $r = $ri;
            while (true) {
                $used[$r] = true;
                foreach ($runs[$r] as $char) {
                    $seq[] = $char;
                }
                $run = $runs[$r];
                $last = $run[\count($run) - 1];
                $lt = $this->orig[$last];
                if (($lt === BidiData::LRI || $lt === BidiData::RLI || $lt === BidiData::FSI)
                    && isset($this->matchingPdi[$last])) {
                    $pdi = $this->matchingPdi[$last];
                    if (isset($runOf[$pdi])) {
                        $nextRun = $runOf[$pdi];
                        if (!$used[$nextRun]) {
                            $r = $nextRun;
                            continue;
                        }
                    }
                }
                break;
            }
            $seqs[] = $seq;
        }

        foreach ($seqs as $seq) {
            $first = $seq[0];
            $last = $seq[\count($seq) - 1];
            $sosLevel = $explicit[$first];
            $prev = $prevKeep[$first];
            $sosLevel = \max($sosLevel, $prev >= 0 ? $explicit[$prev] : $this->baseLevel);
            $sos = ($sosLevel & 1) === 1 ? BidiData::R : BidiData::L;

            $eosLevel = $explicit[$last];
            $lt = $this->orig[$last];
            $lackingPdi = ($lt === BidiData::LRI || $lt === BidiData::RLI || $lt === BidiData::FSI)
                && !isset($this->matchingPdi[$last]);
            $next = $nextKeep[$last];
            if ($lackingPdi || $next < 0) {
                $eosLevel = \max($eosLevel, $this->baseLevel);
            } else {
                $eosLevel = \max($eosLevel, $explicit[$next]);
            }
            $eos = ($eosLevel & 1) === 1 ? BidiData::R : BidiData::L;

            $this->applySequence($seq, $sos, $eos);
        }

        $this->resetLineLevels($keep);
    }

    /** @param list<int> $seq */
    private function applySequence(array $seq, int $sos, int $eos): void
    {
        $len = \count($seq);
        $st = [];
        $level = $this->levels[$seq[0]];
        for ($j = 0; $j < $len; $j++) {
            $st[$j] = $this->types[$seq[$j]];
        }
        $embedding = ($level & 1) === 1 ? BidiData::R : BidiData::L;
        $opposite = $embedding === BidiData::L ? BidiData::R : BidiData::L;

        // W1
        for ($j = 0; $j < $len; $j++) {
            if ($st[$j] !== BidiData::NSM) {
                continue;
            }
            $prev = $j === 0 ? $sos : $st[$j - 1];
            if ($prev === BidiData::LRI || $prev === BidiData::RLI
                || $prev === BidiData::FSI || $prev === BidiData::PDI) {
                $st[$j] = BidiData::ON;
            } else {
                $st[$j] = $prev;
            }
        }
        // W2
        for ($j = 0; $j < $len; $j++) {
            if ($st[$j] !== BidiData::EN) {
                continue;
            }
            $strong = $sos;
            for ($k = $j - 1; $k >= 0; $k--) {
                $t = $st[$k];
                if ($t === BidiData::L || $t === BidiData::R || $t === BidiData::AL) {
                    $strong = $t;
                    break;
                }
            }
            if ($strong === BidiData::AL) {
                $st[$j] = BidiData::AN;
            }
        }
        // W3
        for ($j = 0; $j < $len; $j++) {
            if ($st[$j] === BidiData::AL) {
                $st[$j] = BidiData::R;
            }
        }
        // W4
        for ($j = 1; $j < $len - 1; $j++) {
            $t = $st[$j];
            if ($t === BidiData::ES) {
                if ($st[$j - 1] === BidiData::EN && $st[$j + 1] === BidiData::EN) {
                    $st[$j] = BidiData::EN;
                }
            } elseif ($t === BidiData::CS) {
                $prev = $st[$j - 1];
                if (($prev === BidiData::EN || $prev === BidiData::AN) && $prev === $st[$j + 1]) {
                    $st[$j] = $prev;
                }
            }
        }
        // W5
        for ($j = 0; $j < $len; $j++) {
            if ($st[$j] !== BidiData::ET) {
                continue;
            }
            $end = $j;
            while ($end + 1 < $len && $st[$end + 1] === BidiData::ET) {
                $end++;
            }
            $adjacent = ($j > 0 && $st[$j - 1] === BidiData::EN)
                || ($end + 1 < $len && $st[$end + 1] === BidiData::EN);
            if ($adjacent) {
                for ($k = $j; $k <= $end; $k++) {
                    $st[$k] = BidiData::EN;
                }
            }
            $j = $end;
        }
        // W6
        for ($j = 0; $j < $len; $j++) {
            $t = $st[$j];
            if ($t === BidiData::ES || $t === BidiData::ET || $t === BidiData::CS) {
                $st[$j] = BidiData::ON;
            }
        }
        // W7
        for ($j = 0; $j < $len; $j++) {
            if ($st[$j] !== BidiData::EN) {
                continue;
            }
            $strong = $sos;
            for ($k = $j - 1; $k >= 0; $k--) {
                $t = $st[$k];
                if ($t === BidiData::L || $t === BidiData::R) {
                    $strong = $t;
                    break;
                }
            }
            if ($strong === BidiData::L) {
                $st[$j] = BidiData::L;
            }
        }

        // N0：括号配对（BD16 栈，最多 63 层）
        $bstack = [];
        $pairs = [];
        for ($j = 0; $j < $len; $j++) {
            if ($st[$j] !== BidiData::ON) {
                continue;
            }
            $b = UnicodeData::bidiBracket($this->codepoints[$seq[$j]]);
            if ($b === 0) {
                continue;
            }
            $paired = $b >> 1;
            if (($b & 1) === 1) {
                if (\count($bstack) >= 63) {
                    // BD16：栈满遇新开括号 ⇒ 停止处理并返回空列表
                    $pairs = [];
                    break;
                }
                $bstack[] = [$j, $paired];
            } else {
                $closeCp = $this->codepoints[$seq[$j]];
                $found = -1;
                for ($k = \count($bstack) - 1; $k >= 0; $k--) {
                    $openPaired = $bstack[$k][1];
                    if ($openPaired === $closeCp
                        || ($openPaired === 0x232A && $closeCp === 0x3009)
                        || ($openPaired === 0x3009 && $closeCp === 0x232A)) {
                        $found = $k;
                        break;
                    }
                }
                if ($found >= 0) {
                    $pairs[] = [$bstack[$found][0], $j];
                    \array_splice($bstack, $found);
                }
            }
        }
        \usort($pairs, static function (array $a, array $b): int {
            return $a[0] <=> $b[0];
        });
        foreach ($pairs as [$openPos, $closePos]) {
            $hasE = false;
            $hasAny = false;
            for ($p = $openPos + 1; $p < $closePos; $p++) {
                $t = $st[$p];
                if ($t === BidiData::L || $t === BidiData::R) {
                    $hasAny = true;
                    if ($t === $embedding) {
                        $hasE = true;
                    }
                } elseif ($t === BidiData::EN || $t === BidiData::AN) {
                    $hasAny = true;
                    if ($embedding === BidiData::R) {
                        $hasE = true;
                    }
                }
            }
            $set = -1;
            if ($hasE) {
                $set = $embedding;
            } elseif ($hasAny) {
                $before = $sos;
                for ($p = $openPos - 1; $p >= 0; $p--) {
                    $t = $st[$p];
                    if ($t === BidiData::L || $t === BidiData::R) {
                        $before = $t;
                        break;
                    }
                    if ($t === BidiData::EN || $t === BidiData::AN) {
                        $before = BidiData::R;
                        break;
                    }
                }
                $set = $before === $opposite ? $opposite : $embedding;
            }
            if ($set >= 0) {
                $st[$openPos] = $set;
                $st[$closePos] = $set;
                // 紧跟括号的原始 NSM 随括号方向
                for ($p = $openPos + 1; $p < $len && $this->orig[$seq[$p]] === BidiData::NSM; $p++) {
                    $st[$p] = $set;
                }
                for ($p = $closePos + 1; $p < $len && $this->orig[$seq[$p]] === BidiData::NSM; $p++) {
                    $st[$p] = $set;
                }
            }
        }

        // N1
        for ($j = 0; $j < $len; $j++) {
            if (!self::isNeutral($st[$j])) {
                continue;
            }
            $end = $j;
            while ($end + 1 < $len && self::isNeutral($st[$end + 1])) {
                $end++;
            }
            $left = $j === 0 ? $sos : self::strongOf($st[$j - 1]);
            $right = $end + 1 >= $len ? $eos : self::strongOf($st[$end + 1]);
            if ($left === $right) {
                for ($k = $j; $k <= $end; $k++) {
                    $st[$k] = $left;
                }
            }
            $j = $end;
        }
        // N2
        for ($j = 0; $j < $len; $j++) {
            if (self::isNeutral($st[$j])) {
                $st[$j] = $embedding;
            }
        }
        // I1 / I2
        for ($j = 0; $j < $len; $j++) {
            $char = $seq[$j];
            $lvl = $this->levels[$char];
            $t = $st[$j];
            if (($lvl & 1) === 0) {
                if ($t === BidiData::R) {
                    $this->levels[$char] = $lvl + 1;
                } elseif ($t === BidiData::AN || $t === BidiData::EN) {
                    $this->levels[$char] = $lvl + 2;
                }
            } else {
                if ($t === BidiData::L || $t === BidiData::AN || $t === BidiData::EN) {
                    $this->levels[$char] = $lvl + 1;
                }
            }
        }
    }

    private static function isNeutral(int $t): bool
    {
        return $t === BidiData::B || $t === BidiData::S || $t === BidiData::WS
            || $t === BidiData::ON || $t === BidiData::FSI || $t === BidiData::LRI
            || $t === BidiData::RLI || $t === BidiData::PDI;
    }

    private static function strongOf(int $t): int
    {
        if ($t === BidiData::EN || $t === BidiData::AN) {
            return BidiData::R;
        }

        return $t === BidiData::L ? BidiData::L : BidiData::R;
    }

    /**
     * L1：S/B 与其前空白/隔离符、行尾空白/隔离符重置为段落级别。
     *
     * @param list<int> $keep X9 删除后的字符下标（逻辑顺序）
     */
    private function resetLineLevels(array $keep): void
    {
        $m = \count($keep);
        for ($p = 0; $p < $m; $p++) {
            $char = $keep[$p];
            $t = $this->orig[$char];
            if ($t === BidiData::S || $t === BidiData::B) {
                $this->levels[$char] = $this->baseLevel;
                for ($q = $p - 1; $q >= 0; $q--) {
                    $prev = $keep[$q];
                    $pt = $this->orig[$prev];
                    if ($pt === BidiData::WS || $pt === BidiData::FSI || $pt === BidiData::LRI
                        || $pt === BidiData::RLI || $pt === BidiData::PDI) {
                        $this->levels[$prev] = $this->baseLevel;
                    } else {
                        break;
                    }
                }
            }
        }
        for ($q = $m - 1; $q >= 0; $q--) {
            $char = $keep[$q];
            $t = $this->orig[$char];
            if ($t === BidiData::WS || $t === BidiData::FSI || $t === BidiData::LRI
                || $t === BidiData::RLI || $t === BidiData::PDI) {
                $this->levels[$char] = $this->baseLevel;
            } else {
                break;
            }
        }
    }

    /** @return list<int> L2：视觉顺序的字符下标（跳过 X9 删除字符） */
    private function visualOrder(): array
    {
        $order = [];
        $maxLevel = 0;
        $minOdd = \PHP_INT_MAX;
        for ($i = 0; $i < $this->n; $i++) {
            if ($this->removed[$i]) {
                continue;
            }
            $order[] = $i;
            $lvl = $this->levels[$i];
            if ($lvl > $maxLevel) {
                $maxLevel = $lvl;
            }
            if (($lvl & 1) === 1 && $lvl < $minOdd) {
                $minOdd = $lvl;
            }
        }
        if ($minOdd === \PHP_INT_MAX) {
            return $order;
        }
        $len = \count($order);
        for ($lvl = $maxLevel; $lvl >= $minOdd; $lvl--) {
            $start = -1;
            for ($p = 0; $p < $len; $p++) {
                if ($this->levels[$order[$p]] >= $lvl) {
                    if ($start < 0) {
                        $start = $p;
                    }
                } elseif ($start >= 0) {
                    self::reverseRange($order, $start, $p - 1);
                    $start = -1;
                }
            }
            if ($start >= 0) {
                self::reverseRange($order, $start, $len - 1);
            }
        }

        return $order;
    }

    /** @param list<int> $order */
    private static function reverseRange(array &$order, int $lo, int $hi): void
    {
        while ($lo < $hi) {
            $tmp = $order[$lo];
            $order[$lo] = $order[$hi];
            $order[$hi] = $tmp;
            $lo++;
            $hi--;
        }
    }
}
