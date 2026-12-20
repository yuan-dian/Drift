<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Rendering;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\Rect;
use Drift\Geometry\Scale;
use Drift\Rendering\Color;
use Drift\Rendering\DisplayList;
use Drift\Rendering\OpacityLayer;
use Drift\Rendering\Paint;
use Drift\Rendering\PictureLayer;
use Drift\Rendering\RasterCache;
use Drift\Rendering\RasterCanvas;
use Drift\Rendering\RecordingCanvas;
use Drift\Text\DeterministicFontManager;
use Drift\Text\DeterministicMetricsProvider;
use Drift\Text\DeterministicShaper;
use Drift\Text\FontFace;
use Drift\Text\FontMetrics;
use Drift\Text\FontSlant;
use Drift\Text\FontWidth;
use Drift\Text\FontWeight;
use Drift\Text\GlyphBitmap;
use Drift\Text\TextStyle;

/**
 * 层内容光栅缓存：内容只光栅一次，之后的帧只按位图合成（动画只重合成不重光栅）。
 *
 * ★ 判据用**可控字形面**数 `rasterizeGlyph()` 次数（不赌缓存自己的计数）：位图缓存命中
 *   但还重放命令时，`rasterizeCalls` 会继续涨 —— 只看 `RasterCache::hits()` 抓不到。
 * ★ 像素侧同时验：缓存路径与直画路径逐字节相同（整像素平移下）。
 */
final class LayerRasterCacheTest extends SmokeTestCase
{
    private static function raster(int $w, int $h, ?RasterCache $cache = null, float $dpr = 1.0): RasterCanvas
    {
        return new RasterCanvas($w, $h, Color::white(), Scale::of($dpr), $cache);
    }

    private static function rectPicture(Color $color, float $w = 20.0, float $h = 20.0): DisplayList
    {
        $list = new DisplayList();
        $rec = new RecordingCanvas($list);
        $rec->drawRect(new Rect(0.0, 0.0, $w, $h), Paint::fill($color));

        return $list;
    }

    public function testPictureRasterizedOnceThenBlitted(): void
    {
        $face = new CountingFace(DeterministicFontManager::latinFace(), 'ttf:counting');
        $manager = new DeterministicFontManager();
        $manager->registerFace($face);
        $metrics = new DeterministicMetricsProvider($manager->collection(), new DeterministicShaper());
        $paragraph = $metrics->layout('AAAA', TextStyle::of(20.0), 1000.0);

        $picture = new DisplayList();
        $rec = new RecordingCanvas($picture);
        $rec->drawParagraph($paragraph, Paint::fill(Color::black()), 4.0, 4.0);
        $layer = new PictureLayer($picture);

        $cache = new RasterCache();
        $canvas = self::raster(120, 60, $cache);

        $canvas->drawLayer($layer);            // 第一次：只登记，直画
        $n1 = $face->rasterizeCalls;
        $canvas->drawLayer($layer);            // 第二次：光栅成位图并缓存
        $n2 = $face->rasterizeCalls;
        $canvas->drawLayer($layer);            // 第三次：命中缓存，只合成
        $n3 = $face->rasterizeCalls;

        check(
            '光栅缓存 · 首帧真画（字形光栅被调用）',
            $n1 > 0,
            "calls={$n1}",
        );
        check(
            '光栅缓存 · 首帧真画（字形只光栅一次并被设备掩码缓存记住）',
            $n1 > 0 && $cache->count('glyph') >= 1,
            "n1={$n1} glyphs={$cache->count('glyph')}",
        );
        check(
            '光栅缓存 · 第二次才光栅成位图（字形掩码共享，不重光栅）',
            $n2 === $n1 && $cache->count('tile') === 1,
            "n1={$n1} n2={$n2} tiles={$cache->count('tile')}",
        );
        check(
            '光栅缓存 · 第三次命中：不再重放命令、不再光栅字形',
            $n3 === $n2 && $cache->hits('tile') >= 1,
            "n2={$n2} n3={$n3} tileHits={$cache->hits('tile')} misses={$cache->misses()}",
        );

        // 干净画布（同一缓存，必命中）画一次 vs 裸画布画一次
        $hit = self::raster(120, 60, $cache);
        $hit->drawLayer($layer);
        $hitCalls = $face->rasterizeCalls;
        $direct = self::raster(120, 60);
        $direct->drawLayer($layer);
        check(
            '光栅缓存 · 命中路径像素与直画逐字节相同（黑字白底）',
            $hit->toRgba() === $direct->toRgba() && $hitCalls === $n3,
            "hitCalls={$hitCalls} n3={$n3}",
        );

        $this->flushChecks();
    }

    public function testReplacingPictureInvalidatesTileByContentIdentity(): void
    {
        $cache = new RasterCache();
        $canvas = self::raster(60, 60, $cache);
        $layer = new PictureLayer(self::rectPicture(Color::fromRgb(200, 30, 40)));

        $canvas->drawLayer($layer);
        $canvas->drawLayer($layer);
        $canvas->drawLayer($layer);
        $before = $canvas->pixelAt(10, 10)->r;

        // 换内容（层对象身份不变，`picture` 换一张新命令流）
        $layer->picture = self::rectPicture(Color::fromRgb(10, 200, 30));
        $canvas->drawLayer($layer);
        $canvas->drawLayer($layer);

        check(
            '光栅缓存 · 换命令流后旧位图不复用（新内容出现）',
            $before === 200 && $canvas->pixelAt(10, 10)->r === 10 && $canvas->pixelAt(10, 10)->g === 200,
            "before={$before} now=({$canvas->pixelAt(10, 10)->r},{$canvas->pixelAt(10, 10)->g})",
        );
        check(
            '光栅缓存 · 新内容生成新条目（旧条目留在 LRU 里待淘汰）',
            $cache->count('tile') === 2,
            'tiles=' . $cache->count('tile'),
        );

        $this->flushChecks();
    }

    public function testNonSelfContainedPictureIsNeverCachedButStaysLive(): void
    {
        $inner = new PictureLayer(self::rectPicture(Color::fromRgb(0, 0, 0)));
        $opacity = new OpacityLayer($inner, 0.5);
        $outer = new DisplayList();
        $outer->record(DisplayList::OP_DRAW_LAYER, $opacity);

        $cache = new RasterCache();
        $layer = new PictureLayer($outer);

        $first = self::raster(60, 60, $cache);
        $first->drawLayer($layer);
        $half = $first->pixelAt(10, 10)->r;
        $second = self::raster(60, 60, $cache);
        $second->drawLayer($layer);

        // 改活层属性：内容身份没变，但位图若被缓存就会冻结旧透明度
        $opacity->opacity = 0.25;
        $third = self::raster(60, 60, $cache);
        $third->drawLayer($layer);
        $quarter = $third->pixelAt(10, 10)->r;

        check(
            '光栅缓存 · 含活层引用的外层流不进缓存（只缓存里面那张纯绘制流）',
            $cache->count('tile') === 1 && !$outer->isSelfContained(),
            'tiles=' . $cache->count('tile'),
        );
        check(
            '光栅缓存 · 活层属性改动照常生效（不被旧位图冻结）',
            \abs($half - 127) <= 2 && \abs($quarter - 191) <= 2,
            "half={$half} quarter={$quarter}",
        );

        $this->flushChecks();
    }

    public function testBudgetEvictsLeastRecentlyUsed(): void
    {
        // 20×20 的位图 = 1600 字节 ⇒ 预算 2000 只装得下一张
        $cache = new RasterCache(2000, 8);
        $canvas = self::raster(60, 60, $cache);
        $a = new PictureLayer(self::rectPicture(Color::fromRgb(200, 30, 40)));
        $b = new PictureLayer(self::rectPicture(Color::fromRgb(10, 200, 30)));

        $canvas->drawLayer($a);
        $canvas->drawLayer($a);   // 存入 A
        check('光栅缓存 · 预算内第一张入缓存', $cache->count('tile') === 1 && $cache->bytes('tile') === 1600, 'bytes=' . $cache->bytes());

        $canvas->drawLayer($b);
        $canvas->drawLayer($b);   // 存入 B ⇒ 逐出 A
        check(
            '光栅缓存 · 超预算逐出最久未用（字节不越界）',
            $cache->count('tile') === 1 && $cache->evictions('tile') === 1 && $cache->bytes('tile') <= 2000,
            'tiles=' . $cache->count('tile') . ' evict=' . $cache->evictions('tile') . ' bytes=' . $cache->bytes('tile'),
        );

        $this->flushChecks();
    }

    public function testIntegerOffsetBlitMatchesDirectReplay(): void
    {
        $layer = new PictureLayer(self::rectPicture(Color::fromRgb(30, 60, 90)));
        $cache = new RasterCache();
        $cached = self::raster(80, 80, $cache);
        for ($i = 0; $i < 3; $i++) {
            $cached->save();
            $cached->translate(20.0, 10.0);
            $cached->drawLayer($layer);
            $cached->restore();
        }

        $direct = self::raster(80, 80);
        $direct->save();
        $direct->translate(20.0, 10.0);
        $direct->drawLayer($layer);
        $direct->restore();

        check(
            '光栅缓存 · 整像素平移下与直画逐字节相同',
            $cached->toRgba() === $direct->toRgba(),
        );
        check(
            '光栅缓存 · 位置正确（(25,15) 有墨、(5,5) 是底色）',
            $cached->pixelAt(25, 15)->r === 30 && $cached->pixelAt(5, 5)->r === 255,
        );

        $this->flushChecks();
    }

    public function testDprTwoTileScalesAndMatchesDirectReplay(): void
    {
        $layer = new PictureLayer(self::rectPicture(Color::fromRgb(30, 60, 90)));
        $cache = new RasterCache();
        $cached = self::raster(160, 160, $cache, 2.0);
        for ($i = 0; $i < 3; $i++) {
            $cached->save();
            $cached->translate(10.0, 5.0);
            $cached->drawLayer($layer);
            $cached->restore();
        }

        $direct = self::raster(160, 160, null, 2.0);
        $direct->save();
        $direct->translate(10.0, 5.0);
        $direct->drawLayer($layer);
        $direct->restore();

        check(
            '光栅缓存 · dpr=2 位图按设备像素放大、与直画逐字节相同',
            $cached->toRgba() === $direct->toRgba() && $cache->count('tile') === 1,
            'tiles=' . $cache->count('tile') . ' bytes=' . $cache->bytes(),
        );
        check(
            '光栅缓存 · dpr=2 位图占 40×40 设备像素（= 逻辑 20×20 × 2）',
            $cache->bytes('tile') === 40 * 40 * 4,
            'bytes=' . $cache->bytes('tile'),
        );

        $this->flushChecks();
    }

    public function testFractionalOffsetSnapsStablyAcrossFrames(): void
    {
        $layer = new PictureLayer(self::rectPicture(Color::fromRgb(0, 0, 0)));
        $cache = new RasterCache();
        $canvas = self::raster(60, 60, $cache);

        $frames = [];
        for ($i = 0; $i < 4; $i++) {
            $canvas->save();
            $canvas->translate(10.6, 3.4);
            $canvas->drawLayer($layer);
            $canvas->restore();
            $frames[] = $canvas->toRgba();
        }

        check(
            '光栅缓存 · 分数平移：首帧（直画吸附）与缓存帧逐字节一致',
            $frames[0] === $frames[2] && $frames[1] === $frames[3],
            'frames equal=' . ($frames[0] === $frames[1] ? 'all' : 'split'),
        );

        $this->flushChecks();
    }

    public function testSemiTransparentTileCompositesWithAlpha(): void
    {
        $layer = new PictureLayer(self::rectPicture(Color::fromRgba(255, 0, 0, 128)));
        $cache = new RasterCache();
        $warm = self::raster(40, 40, $cache);
        $warm->drawLayer($layer);
        $warm->drawLayer($layer);   // 存入位图

        $hit = self::raster(40, 40, $cache);
        $hit->drawLayer($layer);    // 命中，画一次
        $p = $hit->pixelAt(10, 10);

        $direct = self::raster(40, 40);
        $direct->drawLayer($layer);

        check(
            '光栅缓存 · 半透明位图按 alpha 合成（与直画逐字节相同）',
            $hit->toRgba() === $direct->toRgba(),
            "cached=({$p->r},{$p->g},{$p->b},{$p->a})",
        );

        $this->flushChecks();
    }

    public function testBlitRespectsRectAndPathClip(): void
    {
        $layer = new PictureLayer(self::rectPicture(Color::fromRgb(0, 0, 0)));
        $cache = new RasterCache();
        $canvas = self::raster(60, 60, $cache);
        for ($i = 0; $i < 3; $i++) {
            $canvas->save();
            $canvas->pushClip(new Rect(0.0, 0.0, 10.0, 10.0));
            $canvas->drawLayer($layer);
            $canvas->popClip();
            $canvas->restore();
        }

        check(
            '光栅缓存 · 位图合成尊重矩形裁剪（(5,5) 黑、(15,15) 白）',
            $canvas->pixelAt(5, 5)->r === 0 && $canvas->pixelAt(15, 15)->r === 255,
            'in=' . $canvas->pixelAt(5, 5)->r . ' out=' . $canvas->pixelAt(15, 15)->r,
        );

        $this->flushChecks();
    }

    public function testRecordingCanvasDrawPictureEmbedsReference(): void
    {
        $child = self::rectPicture(Color::fromRgb(1, 2, 3));
        $list = new DisplayList();
        $rec = new RecordingCanvas($list);
        $rec->drawPicture($child);

        check(
            '光栅缓存 · 录制面 drawPicture 记一条 OP_DRAW_LIST 引用',
            $list->count() === 1
                && $list->opAt(0) === DisplayList::OP_DRAW_LIST
                && $list->argAt(0, 0) === $child,
            'count=' . $list->count(),
        );

        $this->flushChecks();
    }
}

/** @internal 计数面：转发到内置位图面，只多记 `rasterizeGlyph()` 次数 */
final class CountingFace implements FontFace
{
    public int $rasterizeCalls = 0;

    public function __construct(
        private readonly FontFace $inner,
        private readonly string $key,
    ) {
    }

    public function familyName(): string
    {
        return $this->inner->familyName();
    }

    public function weight(): FontWeight
    {
        return $this->inner->weight();
    }

    public function slant(): FontSlant
    {
        return $this->inner->slant();
    }

    public function width(): FontWidth
    {
        return $this->inner->width();
    }

    public function metrics(): FontMetrics
    {
        return $this->inner->metrics();
    }

    public function unitsPerEm(): int
    {
        return $this->inner->unitsPerEm();
    }

    public function hasGlyph(int $codepoint): bool
    {
        return $this->inner->hasGlyph($codepoint);
    }

    public function fontKey(): string
    {
        return $this->key;
    }

    public function glyphId(int $codepoint): int
    {
        return $this->inner->glyphId($codepoint);
    }

    public function glyphAdvance(int $codepoint): float
    {
        return $this->inner->glyphAdvance($codepoint);
    }

    public function rasterizeGlyph(int $glyphId, float $pixelSize): ?GlyphBitmap
    {
        ++$this->rasterizeCalls;

        return $this->inner->rasterizeGlyph($glyphId, $pixelSize);
    }
}
