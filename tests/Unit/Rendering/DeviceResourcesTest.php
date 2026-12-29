<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Rendering;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\Rect;
use Drift\Geometry\Scale;
use Drift\Rendering\Color;
use Drift\Rendering\GlyphMask;
use Drift\Rendering\ImageHandle;
use Drift\Rendering\ImageTile;
use Drift\Rendering\Paint;
use Drift\Rendering\Path;
use Drift\Rendering\PathGeometry;
use Drift\Rendering\RasterCache;
use Drift\Rendering\RasterCanvas;
use Drift\Rendering\RasterTile;
use Drift\Rendering\SkiaCanvas;
use Drift\Text\DeterministicFontManager;
use Drift\Text\DeterministicMetricsProvider;
use Drift\Text\DeterministicShaper;
use Drift\Text\FontFace;
use Drift\Text\FontMetrics;
use Drift\Text\FontSlant;
use Drift\Text\FontWidth;
use Drift\Text\FontWeight;
use Drift\Text\GlyphBitmap;
use Drift\Text\Paragraph;
use Drift\Text\TextStyle;

/**
 * 设备资源表：字形掩码 / 图像 / 路径缓存与层瓦片共享预算与 LRU。
 *
 * 像素判据全部与无缓存直画逐字节比对；缓存命中由资源表计数与可控字形面的
 * `rasterizeGlyph()` 次数双侧确认，避免只测「存进去了」而没测「真的省了」。
 */
final class DeviceResourcesTest extends SmokeTestCase
{
    private static function paragraph(FontFace $face, string $text, float $size = 20.0): Paragraph
    {
        $manager = new DeterministicFontManager();
        $manager->registerFace($face);
        $metrics = new DeterministicMetricsProvider($manager->collection(), new DeterministicShaper());

        return $metrics->layout($text, TextStyle::of($size), 1000.0);
    }

    private static function image(): ImageHandle
    {
        $rows = '';
        $rows .= "\xFF\x00\x00\xFF\x00\xFF\x00\xFF\x00\x00\xFF\xFF\xFF\xFF\x00\xFF";
        $rows .= "\x80\x40\x20\x80\x10\x20\x30\x00\x40\x50\x60\xFF\xAA\xBB\xCC\x7F";
        $rows .= "\x11\x22\x33\xFF\x44\x55\x66\xFF\x77\x88\x99\xFF\x00\x00\x00\xFF";
        $rows .= "\x00\x00\x00\x00\xFF\xFF\xFF\xFF\x01\x02\x03\x04\xFE\xFD\xFC\x7F";

        return ImageHandle::fromRgba($rows, 4, 4);
    }

    public function testGlyphMaskCacheReusesAcrossColorsAndSizes(): void
    {
        $face = new ResourceCountFace(DeterministicFontManager::latinFace(), 'ttf:resource-glyph');
        $cache = new RasterCache();
        $p = self::paragraph($face, 'AAAA');
        $red = Paint::fill(Color::fromRgba(220, 40, 40, 160));

        $cached = new RasterCanvas(80, 60, Color::white(), Scale::of(1.0), $cache);
        $cached->drawParagraph($p, Paint::fill(Color::black()), 2.0, 20.0);
        $first = $face->rasterizeCalls;

        $hit = new RasterCanvas(80, 60, Color::white(), Scale::of(1.0), $cache);
        $hit->drawParagraph($p, $red, 2.0, 20.0);
        $afterHit = $face->rasterizeCalls;
        $direct = new RasterCanvas(80, 60, Color::white(), Scale::of(1.0));
        $direct->drawParagraph($p, $red, 2.0, 20.0);

        check(
            '字形缓存 · 同字形同字号只光栅一次（颜色变化仍复用掩码）',
            $first === 1 && $afterHit === $first && $cache->hits('glyph') >= 1,
            "first={$first} afterHit={$afterHit} hits={$cache->hits('glyph')}",
        );
        check(
            '字形缓存 · 换色命中掩码与无缓存直画逐字节相同',
            $hit->toRgba() === $direct->toRgba() && $cache->count('glyph') === 1,
            'glyphs=' . $cache->count('glyph'),
        );

        $p2 = self::paragraph($face, 'AAAA', 28.0);
        $cached->drawParagraph($p2, Paint::fill(Color::black()), 2.0, 28.0);
        check(
            '字形缓存 · 不同像素尺寸生成独立掩码',
            $face->rasterizeCalls > $first && $cache->count('glyph') === 2,
            "calls={$face->rasterizeCalls} glyphs={$cache->count('glyph')}",
        );

        $tight = new RasterCache(1024 * 1024, 1);
        $evictCanvas = new RasterCanvas(80, 60, Color::white(), Scale::of(1.0), $tight);
        $evictCanvas->drawParagraph(self::paragraph($face, 'AAAA'), Paint::fill(Color::black()), 0.0, 20.0);
        $evictCanvas->drawParagraph(self::paragraph($face, 'BBBB'), Paint::fill(Color::black()), 0.0, 20.0);
        check(
            '字形缓存 · 超出条目上限逐出旧掩码',
            $tight->evictions('glyph') >= 1 && $tight->count('glyph') <= 1,
            'evict=' . $tight->evictions('glyph') . ' glyphs=' . $tight->count('glyph'),
        );

        $this->flushChecks();
    }

    public function testPathGeometryCacheMatchesDirectAndInvalidatesOnMutation(): void
    {
        $cache = new RasterCache();
        $path = Path::create()->moveTo(2.0, 2.0)->lineTo(26.0, 5.0)->lineTo(14.0, 24.0)->close();
        $stroke = Path::create()->moveTo(2.0, 22.0)->quadTo(12.0, 2.0, 28.0, 20.0);
        $fillPaint = Paint::fill(Color::fromRgba(40, 120, 200, 180));
        $strokePaint = Paint::stroke(Color::fromRgb(30, 30, 30), 2.0);

        $cached = new RasterCanvas(40, 40, Color::white(), Scale::of(1.0), $cache);
        $cached->drawPath($path, $fillPaint);
        $cached->drawPath($stroke, $strokePaint);
        $hit = new RasterCanvas(40, 40, Color::white(), Scale::of(1.0), $cache);
        $hit->drawPath($path, $fillPaint);
        $hit->drawPath($stroke, $strokePaint);
        $direct = new RasterCanvas(40, 40, Color::white(), Scale::of(1.0));
        $direct->drawPath($path, $fillPaint);
        $direct->drawPath($stroke, $strokePaint);

        check(
            '路径缓存 · 填充与描边命中缓存后像素与直画逐字节相同',
            $hit->toRgba() === $direct->toRgba() && $direct->toRgba() === $cached->toRgba()
                && $cache->hits('path') >= 2 && $cache->count('path') === 2,
            'hits=' . $cache->hits('path') . ' paths=' . $cache->count('path'),
        );

        // 裁剪不参与键：同一几何换裁剪仍命中旧几何，结果与直画一致。
        $clipped = new RasterCanvas(40, 40, Color::white(), Scale::of(1.0), $cache);
        $clipped->pushClip(new Rect(0.0, 0.0, 12.0, 12.0));
        $clipped->drawPath($path, $fillPaint);
        $clipped->popClip();
        $directClip = new RasterCanvas(40, 40, Color::white(), Scale::of(1.0));
        $directClip->pushClip(new Rect(0.0, 0.0, 12.0, 12.0));
        $directClip->drawPath($path, $fillPaint);
        $directClip->popClip();
        check(
            '路径缓存 · 裁剪变化不新增几何条目、命中输出仍逐字节相同',
            $clipped->toRgba() === $directClip->toRgba() && $cache->count('path') === 2,
            'paths=' . $cache->count('path'),
        );

        // 就地改几何必须换键：旧几何不能冒名命中。
        $path->lineTo(34.0, 30.0)->close();
        $mutated = new RasterCanvas(40, 40, Color::white(), Scale::of(1.0), $cache);
        $mutated->drawPath($path, $fillPaint);
        $directMutated = new RasterCanvas(40, 40, Color::white(), Scale::of(1.0));
        $directMutated->drawPath($path, $fillPaint);
        check(
            '路径缓存 · 就地修改几何生成新条目且不复用旧边表',
            $mutated->toRgba() === $directMutated->toRgba() && $cache->count('path') === 3,
            'paths=' . $cache->count('path'),
        );

        $dprCache = new RasterCache();
        $dprCached = new RasterCanvas(80, 80, Color::white(), Scale::of(2.0), $dprCache);
        $dprCached->drawPath($path, $strokePaint);
        $dprDirect = new RasterCanvas(80, 80, Color::white(), Scale::of(2.0));
        $dprDirect->drawPath($path, $strokePaint);
        check(
            '路径缓存 · dpr=2 设备空间几何与直画逐字节相同',
            $dprCached->toRgba() === $dprDirect->toRgba() && $dprCache->count('path') === 1,
            'paths=' . $dprCache->count('path'),
        );

        $this->flushChecks();
    }

    public function testImageTileCacheMatchesDirectAndReusesAcrossOffsets(): void
    {
        $image = self::image();
        $opaque = ImageHandle::fromRgba(
            "\xFF\x00\x00\xFF\x00\xFF\x00\xFF\x00\x00\xFF\xFF\xFF\xFF\x00\xFF",
            4,
            1,
        );
        $cache = new RasterCache();
        $cached = new RasterCanvas(20, 20, Color::white(), Scale::of(1.0), $cache);
        $cached->drawImage($image, null, new Rect(1.0, 1.0, 8.0, 8.0));
        $cached->drawImage($opaque, null, new Rect(1.0, 11.0, 8.0, 2.0));
        $direct = new RasterCanvas(20, 20, Color::white(), Scale::of(1.0));
        $direct->drawImage($image, null, new Rect(1.0, 1.0, 8.0, 8.0));
        $direct->drawImage($opaque, null, new Rect(1.0, 11.0, 8.0, 2.0));
        check(
            '图像缓存 · 首次绘制（含半透明与不透明快路）与直画逐字节相同',
            $cached->toRgba() === $direct->toRgba() && $cache->count('image') === 2,
            'images=' . $cache->count('image'),
        );

        $hit = new RasterCanvas(20, 20, Color::white(), Scale::of(1.0), $cache);
        $hit->save();
        $hit->translate(5.0, 3.0);
        $hit->drawImage($image, null, new Rect(1.0, 1.0, 8.0, 8.0));
        $hit->restore();
        $hitDirect = new RasterCanvas(20, 20, Color::white(), Scale::of(1.0));
        $hitDirect->save();
        $hitDirect->translate(5.0, 3.0);
        $hitDirect->drawImage($image, null, new Rect(1.0, 1.0, 8.0, 8.0));
        $hitDirect->restore();
        check(
            '图像缓存 · 平移不改键：换位置仍命中且像素与直画逐字节相同',
            $hit->toRgba() === $hitDirect->toRgba() && $cache->hits('image') >= 1
                && $cache->count('image') === 2,
            'hits=' . $cache->hits('image') . ' images=' . $cache->count('image'),
        );

        // 带路径裁剪的命中走逐像素分支，仍与直画一致。
        $clipped = new RasterCanvas(20, 20, Color::white(), Scale::of(1.0), $cache);
        $clipped->pushClipPath(Path::create()->moveTo(2.0, 2.0)->lineTo(7.0, 2.0)->lineTo(7.0, 7.0)->close());
        $clipped->drawImage($image, null, new Rect(1.0, 1.0, 8.0, 8.0));
        $clipped->popClip();
        $clipDirect = new RasterCanvas(20, 20, Color::white(), Scale::of(1.0));
        $clipDirect->pushClipPath(Path::create()->moveTo(2.0, 2.0)->lineTo(7.0, 2.0)->lineTo(7.0, 7.0)->close());
        $clipDirect->drawImage($image, null, new Rect(1.0, 1.0, 8.0, 8.0));
        $clipDirect->popClip();
        check(
            '图像缓存 · 路径裁剪下命中输出与直画逐字节相同',
            $clipped->toRgba() === $clipDirect->toRgba(),
        );

        $small = new RasterCache(24);
        $evict = new RasterCanvas(20, 20, Color::white(), Scale::of(1.0), $small);
        $evict->drawImage($image, null, new Rect(0.0, 0.0, 2.0, 2.0));
        $second = ImageHandle::fromRgba("\xFF\xFF\xFF\xFF\x00\x00\x00\xFF\xFF\xFF\xFF\xFF\xFF\xFF\xFF\xFF", 2, 2);
        $evict->drawImage($second, null, new Rect(0.0, 0.0, 2.0, 2.0));
        check(
            '图像缓存 · 字节预算逐出旧的设备采样位图',
            $small->bytes('image') <= 24 && $small->evictions('image') >= 1,
            'bytes=' . $small->bytes('image') . ' evict=' . $small->evictions('image'),
        );

        $this->flushChecks();
    }

    public function testSharedBudgetEvictsAcrossKindsLeastRecentlyUsed(): void
    {
        $cache = new RasterCache(300);
        $img = new ImageTile(5, 5, \str_repeat("\x00", 100), false);
        $tile = new RasterTile(5, 5, false, '', 0);
        $path = new PathGeometry([[0, 10, [5 => [[0, 10]]]]]);
        $glyph = new GlyphMask(new GlyphBitmap(2, 2, 0, 0, 'abcd'));

        check('资源表 · 存入图像', $cache->storeImageTile('i', $img) && $cache->bytes() === 100);
        check('资源表 · 存入层瓦片', $cache->store('t', $tile) && $cache->bytes() === 200);
        // 命中图像移到队尾 ⇒ 新条目超预算时逐出最久未用的层瓦片
        check('资源表 · 命中刷新 LRU', $cache->findImageTile('i') !== null && $cache->bytes() === 200);
        check('资源表 · 存入路径触发跨类逐出', $cache->storePathGeometry('p', $path) && $cache->bytes() <= 300);
        check(
            '资源表 · 跨类共享预算逐出最久未用项（瓦片出、图像留）',
            $cache->count('tile') === 0 && $cache->count('image') === 1 && $cache->count('path') === 1
                && $cache->evictions('tile') === 1,
            'tile=' . $cache->count('tile') . ' image=' . $cache->count('image') . ' path=' . $cache->count('path'),
        );
        check(
            '资源表 · 字形条目按独立字节账并入总预算',
            $cache->storeGlyph('g', $glyph) && $cache->count('glyph') === 1 && $cache->bytes() <= 300,
            'bytes=' . $cache->bytes() . ' glyphs=' . $cache->count('glyph'),
        );

        $this->flushChecks();
    }

    public function testSkiaImageCacheIsDeviceScopedAndReleasedOnEviction(): void
    {
        skiaBridgeReset();
        $cache = new RasterCache();
        $canvas = new SkiaCanvas(40, 40, Color::white(), Scale::of(1.0), $cache);
        $image = self::image();

        $canvas->drawImage($image, null, new Rect(0.0, 0.0, 8.0, 8.0));
        $uploads = \count(skiaImageUploads());
        $canvas->drawImage($image, null, new Rect(0.0, 0.0, 8.0, 8.0));
        check(
            'Skia 图像 · 设备表首次上传、同表二次只过几何',
            $uploads === 1 && \count(skiaImageUploads()) === 1
                && $cache->count('image') === 1 && $cache->hits('image') >= 1,
            'uploads=' . $uploads . ' images=' . $cache->count('image') . ' hits=' . $cache->hits('image'),
        );

        // 另两台设备各有独立资源表与桥侧 id：同一 handle 必须各上传一次。
        skiaBridgeReset();
        $cacheA = new RasterCache();
        $cacheB = new RasterCache();
        $canvasA = new SkiaCanvas(40, 40, Color::white(), Scale::of(1.0), $cacheA);
        $canvasB = new SkiaCanvas(40, 40, Color::white(), Scale::of(1.0), $cacheB);
        $canvasA->drawImage($image, null, new Rect(0.0, 0.0, 8.0, 8.0));
        $canvasB->drawImage($image, null, new Rect(0.0, 0.0, 8.0, 8.0));
        check(
            'Skia 图像 · 缓存归设备：两台设备各自上传、id 不共享',
            \count(skiaImageUploads()) === 2 && $cacheA->count('image') === 1 && $cacheB->count('image') === 1,
            'uploads=' . \count(skiaImageUploads()),
        );

        skiaBridgeReset();
        $small = new RasterCache(32);
        $evictCanvas = new SkiaCanvas(40, 40, Color::white(), Scale::of(1.0), $small);
        $evictCanvas->drawImage($image, null, new Rect(0.0, 0.0, 8.0, 8.0));
        $released = 0;
        foreach (skiaCalls() as $call) {
            if ($call[0] === 'release_image') {
                ++$released;
            }
        }
        check(
            'Skia 图像 · 超预算不入表并立即释放桥侧句柄',
            $small->count('image') === 0 && $released === 1,
            "images={$small->count('image')} released={$released}",
        );

        $this->flushChecks();
    }

    public function testSkiaPathCacheAvoidsRepackAndReleasesOnEviction(): void
    {
        skiaBridgeReset();
        $cache = new RasterCache();
        $canvas = new SkiaCanvas(60, 60, Color::white(), Scale::of(1.0), $cache);
        $path = Path::create()->moveTo(2.0, 2.0)->lineTo(20.0, 4.0)->lineTo(12.0, 20.0)->close();
        $paint = Paint::fill(Color::fromRgb(10, 20, 30));

        $canvas->drawPath($path, $paint);
        $canvas->drawPath($path, $paint);
        $stores = 0;
        $draws = 0;
        foreach (skiaCalls() as $call) {
            if ($call[0] === 'store_path') {
                ++$stores;
            } elseif ($call[0] === 'draw_stored_path') {
                ++$draws;
            }
        }
        check(
            'Skia 路径 · 首次建 SkPath、命中只画缓存句柄（不重复打包/重建）',
            $stores === 1 && $draws === 2 && $cache->count('path') === 1 && $cache->hits('path') >= 1,
            "stores={$stores} draws={$draws} paths={$cache->count('path')} hits={$cache->hits('path')}",
        );

        $canvas->save();
        $canvas->translate(5.0, 4.0);
        $canvas->drawPath($path, $paint);
        $canvas->restore();
        check(
            'Skia 路径 · 平移后设备几何变化 ⇒ 新键新条目',
            $cache->count('path') === 2,
            'paths=' . $cache->count('path'),
        );

        skiaBridgeReset();
        $small = new RasterCache(100);
        $smallCanvas = new SkiaCanvas(60, 60, Color::white(), Scale::of(1.0), $small);
        $smallCanvas->drawPath($path, $paint);
        $released = 0;
        foreach (skiaCalls() as $call) {
            if ($call[0] === 'release_path') {
                ++$released;
            }
        }
        check(
            'Skia 路径 · 超预算不入表并立即释放桥侧 SkPath',
            $small->count('path') === 0 && $released === 1,
            "paths={$small->count('path')} released={$released}",
        );

        // 无资源表仍是旧直画路径（smoke/golden 口径）。
        skiaBridgeReset();
        $plain = new SkiaCanvas(60, 60, Color::white(), Scale::of(1.0));
        $plain->drawPath($path, $paint);
        check(
            'Skia 路径 · 无设备资源表退回直画 draw_path',
            \in_array('draw_path', skiaCallOps(), true) && !\in_array('store_path', skiaCallOps(), true),
            \implode(',', skiaCallOps()),
        );

        $this->flushChecks();
    }

    /**
     * 构建失败策略：超预算 store 被拒（失败不入表）、失败重试不挤掉成功项、
     * 能装下的第三次成功入表且不逐出旧项。
     */
    public function testFailedStoreIsNotCachedAndRetryKeepsSuccessfulEntries(): void
    {
        $cache = new RasterCache(24, 8);
        $good = new RasterTile(2, 2, false, \str_repeat("\0", 16), 0);
        $tooBig = new RasterTile(4, 4, false, \str_repeat("\0", 64), 0);
        $small = new RasterTile(2, 1, false, \str_repeat("\0", 8), 0);

        check(
            '资源表 · 前置：成功项入表',
            $cache->store('good', $good) && $cache->find('good') === $good,
            'count=' . $cache->count(),
        );
        check(
            '资源表 · 超预算 store 被拒（失败不入表）',
            !$cache->store('bad', $tooBig) && $cache->find('bad') === null,
            'count=' . $cache->count(),
        );
        check(
            '资源表 · 失败重试仍被拒且不挤掉成功项',
            !$cache->store('bad', $tooBig) && $cache->find('good') === $good
                && $cache->count() === 1 && $cache->evictions() === 0,
            'count=' . $cache->count() . ' evict=' . $cache->evictions(),
        );
        check(
            '资源表 · 能装下的资源第三次成功，旧成功项仍在',
            $cache->store('small', $small) && $cache->find('good') === $good && $cache->find('small') === $small
                && $cache->count() === 2 && $cache->evictions() === 0,
            'count=' . $cache->count() . ' evict=' . $cache->evictions(),
        );

        $this->flushChecks();
    }
}

/** @internal 计数字形面：只给设备资源表测试数 `rasterizeGlyph()` 次数 */
final class ResourceCountFace implements FontFace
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
