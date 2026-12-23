<?php
declare(strict_types=1);

namespace Drift\Text;

/**
 * 度量的确定性实现（§8.1 最后一层 / §14.2）—— Widget 层问度量、不问平台。
 *
 * ★ 断行算法**不在这里**：它由 `TextLayout` 提供，真测量后端与确定性参考实现
 *   共用同一份（§14.2）—— 于是 conformance 抓住的是"度量"的真差异，而不是
 *   "模拟器与真实排版各自漂移"。
 *
 * ★ 缓存是**实现内部**的（§7.1），键 = `(text, style, maxWidth)`，
 *   接口上不暴露 —— 缓存不是契约。
 *
 * @api
 */
final class DeterministicMetricsProvider implements TextMetricsProvider
{
    /**
     * 缓存条目上限：**两代**，满了就把当前代降为上一代、重开一代。
     *
     * ★ 必须有上限：键里有文本，文本会变（每次按键一个新键、日志页每行不同）；
     *   无界时输入框打一万个字就留一万个 `Paragraph`，进程活多久涨多久。
     * ★ 用两代而不是"清空"：整批清掉之后下一帧要把所有文本重排一遍（一次可感的卡顿）。
     *   两代只丢更旧的那一半，常用的长文本还能被提回当前代。
     * ★ 命中上一代就提回当前代 —— 否则"每帧都用的那条"会因为后来的短文本被挤出去。
     */
    private const int CACHE_LIMIT = 512;

    private readonly TextLayout $layout;

    /** @var array<string, Paragraph> */
    private array $cache = [];

    /** @var array<string, Paragraph> */
    private array $previous = [];

    /** 单行宽度缓存（同两代上限；布局期 `intrinsicWidth` 反复问同一段文字不再每次塑形） */
    /** @var array<string, float> */
    private array $advanceCache = [];

    /** @var array<string, float> */
    private array $advancePrevious = [];

    public function __construct(
        private readonly FontCollection $collection,
        private readonly TextShaper $shaper,
    ) {
        $this->layout = new TextLayout($shaper);
    }

    public function layout(string $text, TextStyle $style, float $maxWidth, bool $preserveTrailingWhitespace = false): Paragraph
    {
        return $this->remember(
            Paragraph::keyFor($text, $style, $maxWidth, $preserveTrailingWhitespace),
            fn(): Paragraph => $this->layout->layout($text, $style, $maxWidth, $this->collection, $preserveTrailingWhitespace),
        );
    }

    public function layoutSpans(array $spans, TextStyle $style, float $maxWidth): Paragraph
    {
        return $this->remember(
            Paragraph::keyForSpans($spans, $style, $maxWidth),
            fn(): Paragraph => $this->layout->layoutSpans($spans, $style, $maxWidth, $this->collection),
        );
    }

    /** @param \Closure(): Paragraph $make */
    private function remember(string $key, \Closure $make): Paragraph
    {
        $hit = $this->cache[$key] ?? null;
        if ($hit !== null) {
            return $hit;
        }

        $stale = $this->previous[$key] ?? null;
        if ($stale !== null) {
            $this->cache[$key] = $stale;

            return $stale;
        }

        if (\count($this->cache) >= self::CACHE_LIMIT) {
            $this->previous = $this->cache;
            $this->cache = [];
        }

        return $this->cache[$key] = $make();
    }

    public function advance(string $text, TextStyle $style): float
    {
        // 不折行的便捷入口：只量一行的宽度，不产生段落
        $key = $text . "\x1f" . $style->cacheKey();

        $hit = $this->advanceCache[$key] ?? null;
        if ($hit !== null) {
            return $hit;
        }

        $stale = $this->advancePrevious[$key] ?? null;
        if ($stale !== null) {
            $this->advanceCache[$key] = $stale;

            return $stale;
        }

        if (\count($this->advanceCache) >= self::CACHE_LIMIT) {
            $this->advancePrevious = $this->advanceCache;
            $this->advanceCache = [];
        }

        $total = 0.0;
        foreach ($this->shaper->shape($text, $style, $this->collection) as $run) {
            $total += $run->width;
        }

        return $this->advanceCache[$key] = $total;
    }

    /** 当前缓存条目数（诊断用，不属于接口契约） */
    public function cachedCount(): int
    {
        return \count($this->cache) + \count($this->previous)
            + \count($this->advanceCache) + \count($this->advancePrevious);
    }

    public function clearCache(): void
    {
        $this->cache = [];
        $this->previous = [];
        $this->advanceCache = [];
        $this->advancePrevious = [];
    }
}
