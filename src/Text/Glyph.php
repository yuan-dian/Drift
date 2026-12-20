<?php
declare(strict_types=1);

namespace Drift\Text;

/**
 * 一个已定位的字形（塑形输出，§8.1 的 `TextShaper` 产物）。
 *
 * `glyphId` 是该字形在所在字体面内的**渲染字形号**（`0` = 缺字；镜像 / GSUB 替换
 * 后的结果），后端只按它取字形。`codepoint` 是源文本簇首码位（逻辑文本，未镜像、
 * 未替换），留给断行、编辑与诊断。
 *
 * `cluster` / `clusterEnd` 是**源文本里的字节区间** —— 断行、光标、IME 组合区间
 * 都靠它把字形映射回原文（§8.2 坑 7）。多码位合成一个字形（ligature / combining
 * mark）时区间覆盖整个 cluster；单码位字形未显式给 `clusterEnd` 时按码位字节长推。
 *
 * @api
 */
final readonly class Glyph
{
    public function __construct(
        public int $codepoint,
        public int $glyphId,
        public float $advance,
        public float $offsetX = 0.0,
        public float $offsetY = 0.0,
        public int $cluster = 0,
        public int $clusterEnd = -1,
    ) {
    }

    /** cluster 右边界（源文本字节偏移） */
    public function clusterEnd(): int
    {
        return $this->clusterEnd >= 0
            ? $this->clusterEnd
            : $this->cluster + Utf8::byteLength($this->codepoint);
    }

    public function withAdvance(float $advance): self
    {
        return new self(
            $this->codepoint,
            $this->glyphId,
            $advance,
            $this->offsetX,
            $this->offsetY,
            $this->cluster,
            $this->clusterEnd,
        );
    }

    /** 跨 span 拼接时把 cluster 区间抬到**全文**的字节偏移 */
    public function withCluster(int $cluster): self
    {
        if ($cluster === $this->cluster) {
            return $this;
        }

        return new self(
            $this->codepoint,
            $this->glyphId,
            $this->advance,
            $this->offsetX,
            $this->offsetY,
            $cluster,
            $this->clusterEnd >= 0 ? $cluster + ($this->clusterEnd - $this->cluster) : -1,
        );
    }

    public function equals(Glyph $other): bool
    {
        return $this->codepoint === $other->codepoint
            && $this->glyphId === $other->glyphId
            && $this->advance === $other->advance
            && $this->offsetX === $other->offsetX
            && $this->offsetY === $other->offsetY
            && $this->cluster === $other->cluster
            && $this->clusterEnd === $other->clusterEnd;
    }
}
