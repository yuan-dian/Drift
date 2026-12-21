<?php
declare(strict_types=1);

namespace Drift\Rendering;

use Drift\Errors;
use Drift\Geometry\DamageRegion;
use Drift\Geometry\Matrix2D;
use Drift\Geometry\Rect;
use Drift\Geometry\Scale;
use Drift\Text\ColorGlyphFace;
use Drift\Text\GlyphBitmap;
use Drift\Text\Paragraph;

/**
 * 软光栅画布：无头预览、CI、测试。无 OS 依赖 ⇒ 可在 `php.exe` 里直接跑完整渲染。
 *
 * 光栅顺序 = 录制顺序，只依赖（命令流、裁剪、当前颜色）⇒ 同一份 `DisplayList`
 * 重放必然得到同一张位图。
 *
 * 有意降级（见各方法）：路径/裁剪硬边无抗锯齿、奇偶规则、只做 Miter+Butt；虚线
 * 仅线段为真虚线；图像最近邻、文字只变换原点；变换只认轴对齐（旋转/斜切取外接框，
 * `CanvasTransformTest` 钉住）；模糊是空实现。像素级 golden 不跨后端比。
 * 合成层是真离屏：层内先画进独立缓冲，弹出时整层按 alpha 与下层混合（与 Skia 同语义）。
 *
 * ★ 逻辑 → 物理只走 `Scale::quantizeRect()`；画布是物理像素空间，构造尺寸即像素尺寸。
 *
 * @api
 */
final class RasterCanvas implements SurfaceCanvas
{
    /** @var array<string, true> 非 COLR 彩色字形只提示一次 */
    private static array $colorFallbackWarned = [];

    private string $pixels;
    private float $offsetX = 0.0;
    private float $offsetY = 0.0;

    /**
     * 当前仿射变换（局部 → 父局部）；`null` = 没有，走 offset 快路。
     *
     * ★ 与 `$offsetX/$offsetY` 是互斥的两段，不是叠加：有矩阵后 `translate()` 折进
     *   矩阵，偏移已被吸收。混用会让取整落在变换前后不同侧，差半个像素。
     */
    private ?Matrix2D $transform = null;
    private Rect $clip;
    private readonly Scale $scale;

    private ?CapabilityTable $capabilityTable = null;

    /** @var list<array{float, float, ?Matrix2D}> 变换栈：[offsetX, offsetY, transform]（裁剪独立成栈） */
    private array $stack = [];

    /**
     * 路径裁剪的行掩码：`list<array{int, int, list<array{int, int}>}>`。
     *
     * 每条目 `[y0, y1, spans]`：行 y ∈ [y0, y1) 的可绘区间（已量化、已排序、互不
     * 相交、已裁到压入时的 clip 与画布）。按 y0 升序 ⇒ 查询走二分。
     *
     * null = 没有路径裁剪 ⇒ 快路直接放行。
     */
    private ?array $clipRows = null;

    /**
     * 裁剪栈，与变换栈独立配对。
     *
     * 条目必须是 `[Rect, ?array]` 一对：`pushClip(Rect)` 与 `pushClipPath(Path)`
     * 共用同一条栈、都靠 `popClip()` 弹；只存 Rect 会把行掩码漏在外面，后续全被
     * 裁掉且静默。
     *
     * @var list<array{Rect, ?array}>
     */
    private array $clipStack = [];

    /**
     * 离屏层栈：每条 `[父像素缓冲, 本层不透明度, x0, y0, x1, y1]`。压入时把 `$pixels`
     * 换成一块同尺寸全透明缓冲，弹出时把本层缓冲按不透明度合成回父缓冲；
     * 裁剪矩形是压栈那一刻的裁剪（层内内容只落在其中）⇒ 弹出只扫那一块。
     *
     * @var list<array{string, float, int, int, int, int}>
     */
    private array $layers = [];

    /**
     * 纯性能缓存，不影响输出：`opaqueChunks` 是不透明填充的预编码单字节串，
     * `blendLuts` 是半透明填充的四条 256 项查表。字形不进缓存（alpha 每像素都变，
     * 建表比直接算贵）。超 `CACHE_MAX` 整体清零，只回到慢，不会错。
     *
     * @var array<string, array<int, string>>
     */
    private array $opaqueChunks = [];

    /** @var array<string, array<int, array<int, string>>> */
    private array $blendLuts = [];

    private const int CACHE_MAX = 128;

    /** 光栅缓存单张位图上限（设备像素）：超了直画，不占预算（4 MiB） */
    private const int TILE_MAX_PIXELS = 1048576;

    public function __construct(
        private readonly int $width,
        private readonly int $height,
        ?Color $background = null,
        ?Scale $scale = null,
        private readonly ?RasterCache $rasterCache = null,
    ) {
        $this->pixels = str_repeat("\x00", $width * $height * 4);
        $this->clip = new Rect(0.0, 0.0, (float) $width, (float) $height);
        $this->scale = $scale ?? Scale::identity();

        if ($background !== null) {
            $this->clear($background);
        }
    }

    public function width(): int
    {
        return $this->width;
    }

    public function height(): int
    {
        return $this->height;
    }

    /**
     * 原始 RGBA 字节流（行优先，每像素 4 字节）。
     *
     * ★ 是**预乘** RGBA，不是直通 alpha：底色带 alpha 时两者立刻分开
     *   （`#33669980` 清屏得 `(26, 51, 76, 128)`，不是 `(51, 102, 153, 128)`）。
     *   壳侧送 `UpdateLayeredWindow` 只做 R↔B 换位，不能再乘一次 alpha。
     */
    public function toRgba(): string
    {
        return $this->pixels;
    }

    /** 软光栅没有原生资源：永远可用、无直贴句柄、释放是空操作 */
    public function isValid(): bool
    {
        return true;
    }

    public function nativeHandle(): ?int
    {
        return null;
    }

    public function dispose(): void
    {
    }

    /** 读一个像素（**预乘** RGBA，见 `toRgba()`） */
    public function pixelAt(int $x, int $y): Color
    {
        $i = ($y * $this->width + $x) * 4;
        return new Color(
            ord($this->pixels[$i]),
            ord($this->pixels[$i + 1]),
            ord($this->pixels[$i + 2]),
            ord($this->pixels[$i + 3])
        );
    }

    public function clear(Color $color): void
    {
        $this->rasterize(
            new Rect(0.0, 0.0, (float) $this->width, (float) $this->height),
            0.0,
            $color,
            null,
            0.0
        );
    }

    public function clearRegion(Rect $rect, Color $color): void
    {
        $device = $this->scale->quantizeRect($rect);
        $x0 = \max(0, (int) \round($device->left));
        $y0 = \max(0, (int) \round($device->top));
        $x1 = \min($this->width, (int) \round($device->right()));
        $y1 = \min($this->height, (int) \round($device->bottom()));
        if ($x1 <= $x0 || $y1 <= $y0) {
            return;
        }

        // 像素缓冲是预乘 RGBA；清屏按替换写，不与旧像素混合。
        $a = $color->a;
        $c0 = \chr((int) \round($color->r * $a / 255));
        $c1 = \chr((int) \round($color->g * $a / 255));
        $c2 = \chr((int) \round($color->b * $a / 255));
        $c3 = \chr($a);
        $px = $c0 . $c1 . $c2 . $c3;
        $w = $this->width;
        if ($x0 === 0 && $y0 === 0 && $x1 === $w && $y1 === $this->height) {
            $this->pixels = \str_repeat($px, $w * $this->height);

            return;
        }
        // 按整行切片拼一次（每字节只拷一次）：逐像素写 480k 像素是几十毫秒，
        // 会把局部帧真正的重放成本盖住。小损伤区反过来逐像素原地写更省（不拷整张画布）。
        $stride = $w * 4;
        if (($x1 - $x0) * ($y1 - $y0) * 8 < $w * $this->height) {
            for ($y = $y0; $y < $y1; $y++) {
                $base = $y * $w;
                for ($x = $x0; $x < $x1; $x++) {
                    $i = ($base + $x) * 4;
                    $this->pixels[$i] = $c0;
                    $this->pixels[$i + 1] = $c1;
                    $this->pixels[$i + 2] = $c2;
                    $this->pixels[$i + 3] = $c3;
                }
            }

            return;
        }
        if ($x0 === 0 && $x1 === $w) {
            $mid = \str_repeat($px, ($y1 - $y0) * $w);
            $this->pixels = ($y0 > 0 ? \substr($this->pixels, 0, $y0 * $stride) : '')
                . $mid
                . ($y1 < $this->height ? \substr($this->pixels, $y1 * $stride) : '');

            return;
        }
        $span = \str_repeat($px, $x1 - $x0);
        $leftBytes = $x0 * 4;
        $rightStart = $x1 * 4;
        $rightBytes = ($w - $x1) * 4;
        $parts = [];
        if ($y0 > 0) {
            $parts[] = \substr($this->pixels, 0, $y0 * $stride);
        }
        for ($y = $y0; $y < $y1; $y++) {
            $rowStart = $y * $stride;
            if ($leftBytes > 0) {
                $parts[] = \substr($this->pixels, $rowStart, $leftBytes);
            }
            $parts[] = $span;
            if ($rightBytes > 0) {
                $parts[] = \substr($this->pixels, $rowStart + $rightStart, $rightBytes);
            }
        }
        if ($y1 < $this->height) {
            $parts[] = \substr($this->pixels, $y1 * $stride);
        }
        $this->pixels = \implode('', $parts);
    }

    public function save(): void
    {
        $this->stack[] = [$this->offsetX, $this->offsetY, $this->transform];
    }

    public function restore(): void
    {
        $frame = array_pop($this->stack);
        if ($frame === null) {
            return; // 多弹的 restore 静默忽略；漏弹由帧末自证兜底
        }
        $this->offsetX = $frame[0];
        $this->offsetY = $frame[1];
        $this->transform = $frame[2];
    }

    /** 帧末自证：变换 / 裁剪 / 层三条栈都必须归零。 */
    public function assertFrameBalanced(): void
    {
        if ($this->stack !== [] || $this->clipStack !== [] || $this->layers !== []) {
            Errors::report(sprintf(
                'RasterCanvas 帧末栈未配平：变换 %d、裁剪 %d、层 %d —— 未闭合的状态会污染同一帧后续兄弟盒',
                count($this->stack),
                count($this->clipStack),
                count($this->layers),
            ));
        }
    }

    public function translate(float $dx, float $dy): void
    {
        // 有矩阵 ⇒ 平移**折进矩阵**（`CTM · T`），不能动 offset：
        // 混用会让 `rotate(90); translate(10,0)` 画成 `R(p) + (10,0)`。
        if ($this->transform !== null) {
            $this->transform = $this->transform->translated($dx, $dy);

            return;
        }

        $this->offsetX += $dx;
        $this->offsetY += $dy;
    }

    /**
     * 追加仿射变换（`CTM' = CTM · m`）。纯平移且未进矩阵 ⇒ 并进 offset；
     * 进矩阵时把已累加的 offset 吸收成平移分量，之后 offset 恒 0。
     */
    public function transform(Matrix2D $matrix): void
    {
        // AOT：读另一个对象的属性是 `php::Var`，`Float += Var` 编译期 C2679
        // （解释器全绿，只有构建会红）⇒ 显式 `(float)` 落局部。
        $tx = (float) $matrix->tx;
        $ty = (float) $matrix->ty;

        if ($this->transform === null) {
            if ($matrix->isTranslationOnly()) {
                $this->offsetX += $tx;
                $this->offsetY += $ty;

                return;
            }

            // CTM = T(offset) · m ⇒ 点 p 先被 m 变换、再平移 offset
            $base = Matrix2D::translation($this->offsetX, $this->offsetY);
            $this->transform = $matrix->then($base);
            $this->offsetX = 0.0;
            $this->offsetY = 0.0;

            return;
        }

        // CTM' = CTM · m ⇒ 「先 m 再旧 CTM」
        $this->transform = $matrix->then($this->transform);
    }

    /** 逻辑点 → 设备坐标（**不取整**，调用方自己 `round()`）；偏移已吸收进矩阵时不再加偏移。 */
    private function transformedX(float $x, float $y): float
    {
        $t = $this->transform;
        if ($t === null) {
            return $this->scale->deviceX($x, $this->offsetX);
        }

        return $this->scale->deviceX($t->applyX($x, $y));
    }

    private function transformedY(float $x, float $y): float
    {
        $t = $this->transform;
        if ($t === null) {
            return $this->scale->deviceY($y, $this->offsetY);
        }

        return $this->scale->deviceY($t->applyY($x, $y));
    }

    public function pushClip(Rect $rect): void
    {
        $this->clipStack[] = [$this->clip, $this->clipRows];
        $this->clip = $this->clip->intersect($this->toDevice($rect));
    }

    /**
     * 矩形并集裁剪：设备像素行掩码（与现有行掩码求交）+ 外接框缩到并集范围。
     * 整帧只压栈不改裁剪；空区行掩码为空 ⇒ 裁光。
     */
    public function pushClipRegion(DamageRegion $region): void
    {
        $previousClip = $this->clip;
        $previousRows = $this->clipRows;
        $this->clipStack[] = [$previousClip, $previousRows];

        if ($region->isFull()) {
            return;
        }

        $rects = [];
        $minX = PHP_INT_MAX;
        $minY = PHP_INT_MAX;
        $maxX = -1;
        $maxY = -1;
        foreach ($region->rects as $rect) {
            $d = $this->toDevice($rect);
            $x0 = \max(0, (int) \round($d->left));
            $y0 = \max(0, (int) \round($d->top));
            $x1 = \min($this->width, (int) \round($d->right()));
            $y1 = \min($this->height, (int) \round($d->bottom()));
            if ($x1 <= $x0 || $y1 <= $y0) {
                continue;
            }
            $rects[] = [$x0, $y0, $x1, $y1];
            if ($x0 < $minX) { $minX = $x0; }
            if ($y0 < $minY) { $minY = $y0; }
            if ($x1 > $maxX) { $maxX = $x1; }
            if ($y1 > $maxY) { $maxY = $y1; }
        }

        if ($rects === []) {
            $this->clip = $previousClip->intersect(Rect::zero());
            $this->clipRows = [];

            return;
        }

        $this->clip = $previousClip->intersect(Rect::fromLtrb(
            (float) $minX,
            (float) $minY,
            (float) $maxX,
            (float) $maxY,
        ));
        $this->clipRows = $this->buildRegionRows($rects, $minY, $maxY, $previousRows);
    }

    /**
     * 并集矩形 → 行掩码（与已有行掩码求交；相邻同跨度行并成一条）。
     *
     * @param list<array{int, int, int, int}> $rects `[x0, y0, x1, y1]` 设备像素
     * @param ?array $previousRows
     * @return list<array{int, int, list<array{int, int}>}>
     */
    private function buildRegionRows(array $rects, int $minY, int $maxY, ?array $previousRows): array
    {
        $rows = [];
        for ($y = $minY; $y < $maxY; $y++) {
            $spans = [];
            foreach ($rects as [$x0, $y0, $x1, $y1]) {
                if ($y >= $y0 && $y < $y1) {
                    $spans[] = [$x0, $x1];
                }
            }
            if ($spans === []) {
                continue;
            }
            \sort($spans);
            $merged = [];
            foreach ($spans as $span) {
                $last = \count($merged) - 1;
                if ($last >= 0 && $span[0] <= $merged[$last][1]) {
                    if ($span[1] > $merged[$last][1]) {
                        $merged[$last][1] = $span[1];
                    }
                } else {
                    $merged[] = $span;
                }
            }
            if ($previousRows !== null) {
                $merged = $this->intersectSpans($merged, self::spansAtRow($previousRows, $y));
                if ($merged === []) {
                    continue;
                }
            }
            $last = \count($rows) - 1;
            if ($last >= 0 && $rows[$last][1] === $y && $rows[$last][2] === $merged) {
                $rows[$last][1] = $y + 1;
                continue;
            }
            $rows[] = [$y, $y + 1, $merged];
        }

        return $rows;
    }

    public function popClip(): void
    {
        $previous = array_pop($this->clipStack);
        if ($previous === null) {
            return; // 未配对由录制侧拦截，光栅侧静默忽略
        }
        [$this->clip, $this->clipRows] = $previous;
    }

    public function drawRect(Rect $rect, Paint $paint, float $radius = 0.0): void
    {
        $device = $this->toDevice($rect);
        $radiusPx = $this->scale->deviceLength($radius);

        if (!$paint->isStroke()) {
            $this->rasterize($device, $radiusPx, $paint->color, null, 0.0, $paint->gradient);
            return;
        }

        // 描边 = 外圈减去内圈
        $w = $this->scale->deviceLength((float) $paint->strokeWidth);
        $hole = new Rect(
            $device->left + $w,
            $device->top + $w,
            $device->width - 2.0 * $w,
            $device->height - 2.0 * $w
        );
        // 虚线在矩形/椭圆描边上退化为实线（只有 drawLine 是真虚线），真机 Skia 是
        // 虚线 ⇒ 虚线效果只能靠真机看图，golden 看不见。已知且有意的跨后端差异。
        $this->rasterize($device, $radiusPx, $paint->color, $hole, max(0.0, $radiusPx - $w), $paint->gradient);
    }

    /**
     * 段落绘制：字形位图在**这里**才产生（录制只存 `Paragraph` 引用）。
     *
     * 没有位图的字形不画，不画占位方框。
     */
    public function drawParagraph(Paragraph $paragraph, Paint $paint, float $x = 0.0, float $y = 0.0): void
    {
        if ($paint->color->a === 0) {
            return;
        }

        // 文本**必须**吃画布偏移：`$x/$y` 是逻辑坐标，父盒位置靠 `translate()` 传入；
        // 漏加则 `Center` 算好的居中偏移画不出来，文字永远贴左上角 —— 而此时矩形是对的。
        // 矩阵模式下只变换**原点**（字形仍是水平位图）：缩放不改字号、旋转不转文字，
        // 真机 Skia 是完整变换 ⇒ 这条差异只能靠真机判。
        $t = $this->transform;
        if ($t === null) {
            $originX = $x + $this->offsetX;
            $originY = $y + $this->offsetY;
        } else {
            $originX = $t->applyX($x, $y);
            $originY = $t->applyY($x, $y);
        }

        foreach ($paragraph->lines as $line) {
            $baseline = $originY + $line->baseline;
            $pen = $originX + $line->offsetX;
            // 彩色图层走 drawPath（画布自己叠偏移与缩放），所以路径笔位不含 offset
            $pathPen = $x + $line->offsetX;
            $pathBaseline = $y + $line->baseline;

            foreach ($line->runs as $run) {
                // 每个 run 自己的颜色与字号；`-1` = 用整段的 Paint
                $runColor = $run->argb >= 0 ? Color::fromArgb($run->argb) : $paint->color;
                $pixelSize = $this->scale->deviceLength((float) $run->style->size);
                $fontKey = $run->face->fontKey();
                $cache = $this->rasterCache;
                $colorFace = $run->face instanceof ColorGlyphFace ? $run->face : null;

                foreach ($run->glyphs as $glyph) {
                    if ($colorFace !== null) {
                        $layers = $colorFace->colorGlyphLayers($glyph->glyphId);
                        if ($layers !== null) {
                            $this->drawColorGlyphLayers(
                                $layers,
                                $runColor,
                                $pathPen + $glyph->offsetX,
                                $pathBaseline + $glyph->offsetY,
                                (float) $run->style->size,
                            );
                            $pen += $glyph->advance;
                            $pathPen += $glyph->advance;
                            continue;
                        }
                        $format = $colorFace->colorFormat();
                        if ($format !== null && $format !== 'colr' && !isset(self::$colorFallbackWarned[$fontKey])) {
                            self::$colorFallbackWarned[$fontKey] = true;
                            Errors::report(
                                '软光栅不解析 ' . $format . ' 彩色字形（' . $fontKey . '）—— 彩色 emoji 请用 Skia 后端',
                                Errors::DIAGNOSTIC,
                            );
                        }
                    }
                    $bitmap = null;
                    $mask = null;
                    if ($cache !== null) {
                        $glyphKey = $fontKey . '|' . $glyph->glyphId . '|' . (string) $pixelSize;
                        $mask = $cache->findGlyph($glyphKey);
                        if ($mask === null) {
                            $bitmap = $run->face->rasterizeGlyph($glyph->glyphId, $pixelSize);
                            if ($bitmap !== null) {
                                $mask = new GlyphMask($bitmap);
                                $cache->storeGlyph($glyphKey, $mask);
                            }
                        } else {
                            $bitmap = $mask->bitmap;
                        }
                    } else {
                        $bitmap = $run->face->rasterizeGlyph($glyph->glyphId, $pixelSize);
                    }
                    if ($bitmap !== null) {
                        if ($mask !== null) {
                            $this->blendGlyphMask($mask, $runColor, $pen + $glyph->offsetX, $baseline + $glyph->offsetY);
                        } else {
                            $this->blendBitmap($bitmap, $runColor, $pen + $glyph->offsetX, $baseline + $glyph->offsetY);
                        }
                    }
                    $pen += $glyph->advance;
                    $pathPen += $glyph->advance;
                }
            }
        }
    }

    /**
     * 彩色字形图层（COLR v0）：每层一个调色板色 + em 空间 TrueType 轮廓。
     *
     * 轮廓坐标 y 向上、原点在笔位基线、单位 1em；转成 `Path` 交给 `drawPath`
     * （曲线细分与偏移/缩放/裁剪/路径缓存统一由画布做）。`argb = -1` 用文字前景色。
     *
     * @param list<array{argb: int, contours: list<list<array{float, float, bool}>>}> $layers
     */
    private function drawColorGlyphLayers(array $layers, Color $foreground, float $penX, float $baselineY, float $fontSize): void
    {
        foreach ($layers as $layer) {
            $argb = $layer['argb'];
            $color = $argb >= 0 ? Color::fromArgb($argb) : $foreground;
            if ($color->a === 0) {
                continue;
            }
            $path = Path::create();
            foreach ($layer['contours'] as $contour) {
                $this->appendGlyphContour($path, $contour, $penX, $baselineY, $fontSize);
            }
            if ($path->isEmpty()) {
                continue;
            }
            $this->drawPath($path, Paint::fill($color));
        }
    }

    /**
     * TrueType 轮廓点 `[x, y, onCurve]` → `Path`（隐含中点规则，y 向上翻成画布向下）。
     *
     * @param list<array{float, float, bool}> $contour
     */
    private function appendGlyphContour(Path $path, array $contour, float $penX, float $baselineY, float $fontSize): void
    {
        $n = \count($contour);
        if ($n < 2) {
            return;
        }
        $first = -1;
        for ($i = 0; $i < $n; $i++) {
            if ($contour[$i][2]) {
                $first = $i;
                break;
            }
        }
        if ($first < 0) {
            // 全 off-curve：从「末点与首点的中点」起笔，落点取相邻两控制点的中点
            $last = $contour[$n - 1];
            $path->moveTo(
                $penX + ($last[0] + $contour[0][0]) / 2.0 * $fontSize,
                $baselineY - ($last[1] + $contour[0][1]) / 2.0 * $fontSize,
            );
            for ($i = 0; $i < $n; $i++) {
                $p = $contour[$i];
                $next = $contour[($i + 1) % $n];
                $path->quadTo(
                    $penX + $p[0] * $fontSize,
                    $baselineY - $p[1] * $fontSize,
                    $penX + ($p[0] + $next[0]) / 2.0 * $fontSize,
                    $baselineY - ($p[1] + $next[1]) / 2.0 * $fontSize,
                );
            }
            $path->close();

            return;
        }

        $start = $contour[$first];
        $path->moveTo($penX + $start[0] * $fontSize, $baselineY - $start[1] * $fontSize);
        $i = 1;
        while ($i < $n) {
            $p = $contour[($first + $i) % $n];
            if ($p[2]) {
                $path->lineTo($penX + $p[0] * $fontSize, $baselineY - $p[1] * $fontSize);
                $i++;
                continue;
            }
            $next = $contour[($first + $i + 1) % $n];
            if ($next[2]) {
                $path->quadTo(
                    $penX + $p[0] * $fontSize,
                    $baselineY - $p[1] * $fontSize,
                    $penX + $next[0] * $fontSize,
                    $baselineY - $next[1] * $fontSize,
                );
                $i += 2;
            } else {
                $path->quadTo(
                    $penX + $p[0] * $fontSize,
                    $baselineY - $p[1] * $fontSize,
                    $penX + ($p[0] + $next[0]) / 2.0 * $fontSize,
                    $baselineY - ($p[1] + $next[1]) / 2.0 * $fontSize,
                );
                $i++;
            }
        }
        $path->close();
    }


    public function capabilities(): CapabilityTable
    {
        return $this->capabilityTable
            ??= CanvasCapabilities::forProfile(CanvasCapabilities::PROFILE_SOFT_RASTER);
    }

    /**
     * 椭圆（外接矩形内切）填充 / 描边，逐行求跨度（椭圆每行 x 范围都在变）。
     *
     * 描边 = 外扩半宽减内收半宽（居中描边，与 Skia `drawOval` 同口径）；
     * `drawRect` 的"整宽内缩"是另一套。
     */
    public function drawEllipse(Rect $rect, Paint $paint): void
    {
        if ($paint->color->a === 0) {
            return;
        }
        $device = $this->toDevice($rect);
        if ($device->width <= 0.0 || $device->height <= 0.0) {
            return;
        }

        $outer = $device;
        $hole = null;
        if ($paint->isStroke()) {
            $w = $this->scale->deviceLength((float) $paint->strokeWidth);
            $outer = new Rect(
                $device->left - $w / 2.0,
                $device->top - $w / 2.0,
                $device->width + $w,
                $device->height + $w
            );
            $hole = new Rect(
                $device->left + $w / 2.0,
                $device->top + $w / 2.0,
                $device->width - $w,
                $device->height - $w
            );
        }
        $this->rasterizeEllipse($outer, $paint->color, $hole, $paint->gradient);
    }

    /**
     * 线段（胶囊体谓词：点到线段距离 <= 半宽，任意角度只有一个真相）。
     *
     * 端点取整：逻辑坐标叠加当前偏移后**一次**量化。
     * 无抗锯齿 ⇒ 像素级 golden 不跨后端比。
     */
    public function drawLine(float $x1, float $y1, float $x2, float $y2, Paint $paint): void
    {
        if ($paint->color->a === 0) {
            return;
        }
        CanvasCapabilities::assertStrokePaint($paint, 'drawLine');

        $half = $this->scale->deviceLength((float) $paint->strokeWidth) / 2.0;
        $ax = round($this->transformedX($x1, $y1));
        $ay = round($this->transformedY($x1, $y1));
        $bx = round($this->transformedX($x2, $y2));
        $by = round($this->transformedY($x2, $y2));

        $xa = max((int) ceil(min($ax, $bx) - $half - 0.5), (int) ceil($this->clip->left - 0.5), 0);
        $xb = min((int) floor(max($ax, $bx) + $half - 0.5) + 1, (int) ceil($this->clip->right() - 0.5), $this->width);
        $ya = max((int) ceil(min($ay, $by) - $half - 0.5), (int) ceil($this->clip->top - 0.5), 0);
        $yb = min((int) floor(max($ay, $by) + $half - 0.5) + 1, (int) ceil($this->clip->bottom() - 0.5), $this->height);
        if ($xa >= $xb || $ya >= $yb) {
            return;
        }

        $ex = $bx - $ax;
        $ey = $by - $ay;
        $len2 = $ex * $ex + $ey * $ey;
        $r2 = $half * $half;
        $color = $paint->color;

        // 虚线沿弧长（逻辑单位，与 DashPattern 同口径）判断 on/off；只有线段是真虚线。
        $dash = $paint->dash;
        $logicalLen = $len2 > 0.0 ? $this->scale->toLogical(sqrt($len2)) : 0.0;
        $dashPeriod = $dash !== null ? $dash->period() : 0.0;
        $dashOn = $dash !== null ? $dash->on : 0.0;
        $dashPhase = $dash !== null ? $dash->phase : 0.0;

        for ($y = $ya; $y < $yb; $y++) {
            $spans = $this->clipRowSpansForRow($y);
            if ($spans === []) {
                continue; // 该行被路径裁光
            }
            $py = $y + 0.5;
            for ($x = $xa; $x < $xb; $x++) {
                $px = $x + 0.5;
                if ($spans !== null && !$this->spanHasPixel($spans, $x)) {
                    continue;
                }
                if ($len2 <= 0.0) {
                    $dx = $px - $ax;
                    $dy = $py - $ay;
                } else {
                    $t = (($px - $ax) * $ex + ($py - $ay) * $ey) / $len2;
                    $t = $t < 0.0 ? 0.0 : ($t > 1.0 ? 1.0 : $t);
                    $dx = $px - ($ax + $t * $ex);
                    $dy = $py - ($ay + $t * $ey);
                }
                if ($dx * $dx + $dy * $dy > $r2) {
                    continue;
                }
                if ($dash !== null) {
                    $s = $t * $logicalLen + $dashPhase;
                    $m = fmod($s, $dashPeriod);
                    if ($m < 0.0) {
                        $m += $dashPeriod;
                    }
                    if ($m >= $dashOn) {
                        continue; // 落在空段：跳过点（虚线的"虚"）
                    }
                }
                $this->blend($x, $y, $color);
            }
        }
    }

    /**
     * 椭圆光栅：逐行求跨度写 span；`$hole` 非空时同行写两段（外减内）。
     *
     * @param ?Rect $hole 内椭圆（描边的洞）；null = 实心
     */
    private function rasterizeEllipse(Rect $ellipse, Color $color, ?Rect $hole, ?Gradient $gradient = null): void
    {
        $cx = $ellipse->left + $ellipse->width / 2.0;
        $cy = $ellipse->top + $ellipse->height / 2.0;
        $rx = $ellipse->width / 2.0;
        $ry = $ellipse->height / 2.0;
        if ($rx <= 0.0 || $ry <= 0.0) {
            return;
        }

        // 与 rasterize() 同口径的区间：外框两端含 ∩ 裁剪左闭右开 ∩ 画布
        $xa = max((int) ceil($ellipse->left - 0.5), (int) ceil($this->clip->left - 0.5), 0);
        $xb = min((int) floor($ellipse->right() - 0.5) + 1, (int) ceil($this->clip->right() - 0.5), $this->width);
        $ya = max((int) ceil($ellipse->top - 0.5), (int) ceil($this->clip->top - 0.5), 0);
        $yb = min((int) floor($ellipse->bottom() - 0.5) + 1, (int) ceil($this->clip->bottom() - 0.5), $this->height);
        if ($xa >= $xb || $ya >= $yb) {
            return;
        }

        $opaque = $color->a >= 255;
        $lut = $opaque ? null : $this->blendLut($color);
        $ry2 = $ry * $ry;

        for ($y = $ya; $y < $yb; $y++) {
            $py = $y + 0.5;
            $dy = $py - $cy;
            $t = 1.0 - ($dy * $dy) / $ry2;
            if ($t <= 0.0) {
                continue; // 本行中心在椭圆外
            }
            $dx = $rx * sqrt($t);
            $x0 = max((int) ceil($cx - $dx - 0.5), $xa);
            $x1 = min((int) floor($cx + $dx - 0.5) + 1, $xb);
            if ($x0 >= $x1) {
                continue;
            }

            if ($hole === null || $hole->width <= 0.0 || $hole->height <= 0.0) {
                $this->fillSpanOrGrad($y, $x0, $x1, $color, $opaque, $lut, $gradient);
                continue;
            }

            // 内椭圆跨度（退化/本行中心在洞外 ⇒ 无洞）
            $hcx = $hole->left + $hole->width / 2.0;
            $hcy = $hole->top + $hole->height / 2.0;
            $hrx = $hole->width / 2.0;
            $hry = $hole->height / 2.0;
            $ht = ($hrx > 0.0 && $hry > 0.0) ? 1.0 - (($py - $hcy) * ($py - $hcy)) / ($hry * $hry) : 0.0;
            if ($ht <= 0.0) {
                $this->fillSpanOrGrad($y, $x0, $x1, $color, $opaque, $lut, $gradient);
                continue;
            }
            $hdx = $hrx * sqrt($ht);
            $h0 = max((int) ceil($hcx - $hdx - 0.5), $x0);
            $h1 = min((int) floor($hcx + $hdx - 0.5) + 1, $x1);
            if ($h0 < $h1) {
                $this->fillSpanOrGrad($y, $x0, $h0, $color, $opaque, $lut, $gradient);
                $this->fillSpanOrGrad($y, $h1, $x1, $color, $opaque, $lut, $gradient);
            } else {
                $this->fillSpanOrGrad($y, $x0, $x1, $color, $opaque, $lut, $gradient);
            }
        }
    }

    /**
     * 路径填充 / 描边（扫描线 + 奇偶）。
     *
     * 奇偶而非非零环绕（`Path` 不记录子路径方向），且**跨所有子路径一起算**：
     * 两个重叠子路径的重叠区必须不填，逐个子路径填会填两遍。
     * 逐点吃画布偏移：`translate()` 只改 PHP 侧 offset，每个点都要自己加偏移再乘
     * dpr，漏了会落在画布原点被裁掉 —— 不报错，只是完全无墨。
     * 描边 = 把路径偏移成环再填（逐段画粗线会重叠/有缝）：开放路径单环，闭合路径
     * 两条偏移环取对称差。只做 Miter join + Butt cap，miter 超限按 limit 截断；
     * 虚线退化为实线。
     */
    public function drawPath(Path $path, Paint $paint): void
    {
        if ($paint->color->a === 0 || $path->isEmpty()) {
            return;
        }

        $cache = $this->rasterCache;
        $geometry = null;
        if ($cache !== null) {
            $key = $this->pathGeometryKey($path, $paint);
            $geometry = $cache->findPathGeometry($key);
            if ($geometry === null) {
                $geometry = $this->buildPathGeometry($path, $paint);
                $cache->storePathGeometry($key, $geometry);
            }
        } else {
            $geometry = $this->buildPathGeometry($path, $paint);
        }

        $color = $paint->color;
        $gradient = $paint->gradient;
        $opaque = $color->a >= 255;
        $lut = $opaque ? null : $this->blendLut($color);
        $xMin = \max(0, (int) \ceil($this->clip->left - 0.5));
        $xMax = \min($this->width, (int) \ceil($this->clip->right() - 0.5));
        $yMin = \max(0, (int) \ceil($this->clip->top - 0.5));
        $yMax = \min($this->height, (int) \ceil($this->clip->bottom() - 0.5));
        if ($xMin >= $xMax || $yMin >= $yMax) {
            return;
        }

        foreach ($geometry->ops as $op) {
            $ya = \max($op[0], $yMin);
            $yb = \min($op[1], $yMax);
            for ($y = $ya; $y < $yb; $y++) {
                $spans = $op[2][$y] ?? null;
                if ($spans === null) {
                    continue;
                }
                foreach ($spans as $span) {
                    $a = \max($span[0], $xMin);
                    $b = \min($span[1], $xMax);
                    if ($a < $b) {
                        $this->fillSpanOrGrad($y, $a, $b, $color, $opaque, $lut, $gradient);
                    }
                }
            }
        }
    }

    /** 路径缓存键：几何 + 设备位置/变换 + 描边宽度，颜色/渐变/裁剪不参与。 */
    private function pathGeometryKey(Path $path, Paint $paint): string
    {
        $t = $this->transform;
        if ($t === null) {
            $place = 'o' . $this->offsetX . ',' . $this->offsetY;
        } else {
            $place = 'm' . (float) $t->a . ',' . (float) $t->b . ',' . (float) $t->c . ','
                . (float) $t->d . ',' . (float) $t->tx . ',' . (float) $t->ty;
        }
        $style = $paint->isStroke()
            ? 's' . (string) $this->scale->deviceLength((float) $paint->strokeWidth)
            : 'f';

        return $path->signature() . '@' . $place . '@' . (string) $this->scale->dpr . '@' . $style;
    }

    /** 扁平化路径并预计算扫描线跨度表（设备坐标，未裁当前裁剪），供缓存与直画共用。 */
    private function buildPathGeometry(Path $path, Paint $paint): PathGeometry
    {
        $subpaths = $this->flattenPath($path);
        $ops = [];

        if ($paint->isStroke()) {
            $half = $this->scale->deviceLength((float) $paint->strokeWidth) / 2.0;
            if ($half <= 0.0) {
                return new PathGeometry([]);
            }
            foreach ($subpaths as $sub) {
                $pts = $sub[0];
                if (\count($pts) < 2) {
                    continue;
                }
                if ($sub[1]) {
                    $edgesA = $this->ringEdges($this->offsetRing($pts, $half, true), true);
                    $edgesB = $this->ringEdges($this->offsetRing($pts, $half, false), true);
                    if ($edgesA !== [] && $edgesB !== []) {
                        $op = $this->buildXorRows($edgesA, $edgesB);
                        if ($op !== null) {
                            $ops[] = $op;
                        }
                    }
                    continue;
                }
                $ring = \array_merge(
                    $this->offsetOpen($pts, $half, true),
                    \array_reverse($this->offsetOpen($pts, $half, false)),
                );
                $op = $this->buildFillRows($this->ringEdges($ring, true));
                if ($op !== null) {
                    $ops[] = $op;
                }
            }

            return new PathGeometry($ops);
        }

        $edges = [];
        foreach ($subpaths as $sub) {
            foreach ($this->ringEdges($sub[0], $sub[1]) as $e) {
                $edges[] = $e;
            }
        }
        $op = $this->buildFillRows($edges);
        if ($op !== null) {
            $ops[] = $op;
        }

        return new PathGeometry($ops);
    }

    /**
     * @param list<array{float, float, float, float}> $edges
     * @return ?array{int, int, array<int, list<array{int, int}>>} `[yMin, yMax, rows]`
     */
    private function buildFillRows(array $edges): ?array
    {
        if ($edges === []) {
            return null;
        }
        $bounds = $this->edgeBounds($edges);
        [$ya, $yb] = $this->rowRange($bounds[1], $bounds[3]);
        $rows = $yb - $ya;
        $cost = \count($edges) * $rows;
        if ($cost > self::SCANLINE_BUDGET) {
            Errors::report(\sprintf(
                'drawPath 的扫描线成本超预算：%d 条边 × %d 行 = %d 次交点（上界 %d）。'
                    . "\n" . '修法：① 简化路径（贝塞尔已按固定段数扁平化：二次 %d 段 / 三次 %d 段）；'
                    . '② 改用 drawImage。Raster 是测试后端，不中止，但这一帧会明显变慢。',
                \count($edges),
                $rows,
                $cost,
                self::SCANLINE_BUDGET,
                self::QUAD_SEGMENTS,
                self::CUBIC_SEGMENTS,
            ), Errors::DIAGNOSTIC);
        }

        return $this->scanRows($bounds[1], $bounds[3], $edges, null);
    }

    /**
     * @param list<array{float, float, float, float}> $edgesA
     * @param list<array{float, float, float, float}> $edgesB
     * @return ?array{int, int, array<int, list<array{int, int}>>}
     */
    private function buildXorRows(array $edgesA, array $edgesB): ?array
    {
        $boundsA = $this->edgeBounds($edgesA);
        $boundsB = $this->edgeBounds($edgesB);
        return $this->scanRows(
            \min($boundsA[1], $boundsB[1]),
            \max($boundsA[3], $boundsB[3]),
            $edgesA,
            $edgesB,
        );
    }

    /**
     * @param list<array{float, float, float, float}> $edgesA
     * @param ?list<array{float, float, float, float}> $edgesB
     * @return ?array{int, int, array<int, list<array{int, int}>>}
     */
    private function scanRows(float $minY, float $maxY, array $edgesA, ?array $edgesB): ?array
    {
        $ya = (int) \ceil($minY - 0.5);
        $yb = (int) \floor($maxY - 0.5) + 1;
        if ($ya >= $yb) {
            return null;
        }
        $rows = [];
        for ($y = $ya; $y < $yb; $y++) {
            $py = $y + 0.5;
            $sa = $this->rowRawSpans($edgesA, $py);
            if ($edgesB === null) {
                if ($sa !== []) {
                    $rows[$y] = $sa;
                }
                continue;
            }
            $sb = $this->rowRawSpans($edgesB, $py);
            if ($sa === [] && $sb === []) {
                continue;
            }
            $spans = $this->xorPixelSpans($sa, $sb);
            if ($spans !== []) {
                $rows[$y] = $spans;
            }
        }
        if ($rows === []) {
            return null;
        }

        return [$ya, $yb, $rows];
    }

    /**
     * 一行奇偶跨度（未裁裁剪 / 画布，供缓存；绘制时再夹设备内实际可见范围）。
     *
     * @param list<array{float, float, float, float}> $edges
     * @return list<array{int, int}>
     */
    private function rowRawSpans(array $edges, float $py): array
    {
        $xs = [];
        foreach ($edges as $e) {
            $lo = $e[1] < $e[3] ? $e[1] : $e[3];
            $hi = $e[1] < $e[3] ? $e[3] : $e[1];
            if ($py < $lo || $py >= $hi) {
                continue;
            }
            $xs[] = $e[0] + ($py - $e[1]) * ($e[2] - $e[0]) / ($e[3] - $e[1]);
        }
        $n = \count($xs);
        if ($n < 2) {
            return [];
        }
        \sort($xs);
        $out = [];
        for ($i = 0; $i + 1 < $n; $i += 2) {
            $x0 = (int) \ceil($xs[$i] - 0.5);
            $x1 = (int) \floor($xs[$i + 1] - 0.5) + 1;
            if ($x0 < $x1) {
                $out[] = [$x0, $x1];
            }
        }

        return $out;
    }

    /** 二次贝塞尔扁平化的固定段数 */
    private const int QUAD_SEGMENTS = 16;

    /** 三次贝塞尔扁平化的固定段数（两段弧长接近时比二次多一段余量） */
    private const int CUBIC_SEGMENTS = 24;

    /** 扫描线成本上界：边数 × 行数 */
    private const int SCANLINE_BUDGET = 200000;

    /** miter 接缝长度上界（单位为半宽；SVG 默认 miter-limit = 4） */
    private const float MITER_LIMIT = 4.0;

    /**
     * 扁平化路径 → 子路径表（坐标已在**设备像素**空间）。
     *
     * @return list<array{list<array{float, float}>, bool}> [顶点表, 是否闭合]
     */
    private function flattenPath(Path $path): array
    {
        $subpaths = [];
        $current = [];
        $start = null;
        foreach ($path->commands() as $c) {
            $verb = (int) $c[0];

            if ($verb === Path::CMD_MOVE) {
                if ($current !== []) {
                    $subpaths[] = [$current, false];
                }
                $current = [[round($this->transformedX($c[1], $c[2])), round($this->transformedY($c[1], $c[2]))]];
                $start = $current[0];
                continue;
            }

            if ($verb === Path::CMD_LINE) {
                if ($current === []) {
                    continue; // 没有 MOVE 就打点：忽略（路径未开始）
                }
                $current[] = [round($this->transformedX($c[1], $c[2])), round($this->transformedY($c[1], $c[2]))];
                continue;
            }

            if ($verb === Path::CMD_QUAD) {
                if ($current === []) {
                    continue;
                }
                $p0 = $current[count($current) - 1];
                $cx = round($this->transformedX($c[1], $c[2]));
                $cy = round($this->transformedY($c[1], $c[2]));
                $px = round($this->transformedX($c[3], $c[4]));
                $py = round($this->transformedY($c[3], $c[4]));
                for ($i = 1; $i <= self::QUAD_SEGMENTS; $i++) {
                    $t = (float) $i / (float) self::QUAD_SEGMENTS;
                    $u = 1.0 - $t;
                    // 二次贝塞尔 B(t) = (1-t)²P0 + 2(1-t)tC + t²P
                    $current[] = [
                        $u * $u * $p0[0] + 2.0 * $u * $t * $cx + $t * $t * $px,
                        $u * $u * $p0[1] + 2.0 * $u * $t * $cy + $t * $t * $py,
                    ];
                }
                continue;
            }

            if ($verb === Path::CMD_CUBIC) {
                if ($current === []) {
                    continue;
                }
                $p0 = $current[count($current) - 1];
                $c1x = round($this->transformedX($c[1], $c[2]));
                $c1y = round($this->transformedY($c[1], $c[2]));
                $c2x = round($this->transformedX($c[3], $c[4]));
                $c2y = round($this->transformedY($c[3], $c[4]));
                $px = round($this->transformedX($c[5], $c[6]));
                $py = round($this->transformedY($c[5], $c[6]));
                for ($i = 1; $i <= self::CUBIC_SEGMENTS; $i++) {
                    $t = (float) $i / (float) self::CUBIC_SEGMENTS;
                    $u = 1.0 - $t;
                    $u2 = $u * $u;
                    $t2 = $t * $t;
                    // 三次贝塞尔 B(t) = (1-t)³P0 + 3(1-t)²tC1 + 3(1-t)t²C2 + t³P3
                    $current[] = [
                        $u2 * $u * $p0[0] + 3.0 * $u2 * $t * $c1x + 3.0 * $u * $t2 * $c2x + $t2 * $t * $px,
                        $u2 * $u * $p0[1] + 3.0 * $u2 * $t * $c1y + 3.0 * $u * $t2 * $c2y + $t2 * $t * $py,
                    ];
                }
                continue;
            }

            // CMD_CLOSE：只标记闭合，**不把首点接回来** —— 闭边由
            // `ringEdges($pts, true)` 补，接回来会让首点重复成两个顶点、角上出缺口。
            if ($current !== []) {
                $subpaths[] = [$current, true];
                $current = [];
                $start = null;
            }
        }

        if ($current !== []) {
            $subpaths[] = [$current, false];
        }

        return $subpaths;
    }

    /**
     * 顶点表 → 线段表。`$closed` 为真时补上首尾相接的那条边。
     *
     * 闭合是**显式参数**而不是"表里已有重复首点"：漏掉最后一条边会让奇偶交点
     * 落单 ⇒ 整个形状画不出来。
     *
     * @param list<array{float, float}> $points
     * @return list<array{float, float, float, float}> [x1,y1,x2,y2]
     */
    private function ringEdges(array $points, bool $closed = false): array
    {
        $edges = [];
        $n = count($points);
        if ($n < 2) {
            return $edges;
        }

        for ($i = 0; $i + 1 < $n; $i++) {
            $edges[] = [
                $points[$i][0], $points[$i][1],
                $points[$i + 1][0], $points[$i + 1][1],
            ];
        }
        if ($closed && $n > 2) {
            $edges[] = [
                $points[$n - 1][0], $points[$n - 1][1],
                $points[0][0], $points[0][1],
            ];
        }

        return $edges;
    }

    /**
     * 一行的奇偶 span 表（已量化成像素区间、已裁到 clip 与画布）。`pushClipPath`
     * 走它；路径绘制本身已由缓存跨度表承担。
     *
     * @param list<array{float, float, float, float}> $edges
     * @return list<array{int, int}> 左闭右开，已排序且互不相交
     */
    private function rowPixelSpans(array $edges, float $py): array
    {
        $xs = [];
        foreach ($edges as $e) {
            $lo = $e[1] < $e[3] ? $e[1] : $e[3];
            $hi = $e[1] < $e[3] ? $e[3] : $e[1];
            // 半开区间 [lo, hi)：水平边（lo == hi）不产交点，相邻边共享的顶点
            // 恰好被算一次（不重不漏）。
            if ($py < $lo || $py >= $hi) {
                continue;
            }
            $xs[] = $e[0] + ($py - $e[1]) * ($e[2] - $e[0]) / ($e[3] - $e[1]);
        }

        $n = count($xs);
        if ($n < 2) {
            return [];
        }
        sort($xs);

        $out = [];
        // 奇偶：排序后成对填；落单的那个丢弃（只可能是数值边界）
        for ($i = 0; $i + 1 < $n; $i += 2) {
            $span = $this->spanToPixels($xs[$i], $xs[$i + 1]);
            if ($span[0] < $span[1]) {
                $out[] = $span;
            }
        }

        return $out;
    }

    /**
     * 一段浮点 x 区间 → 像素区间（左闭右开），并裁到 clip 与画布。
     *
     * 口径与 `rasterize()` 相同：像素中心 px = x + 0.5，区间两端含。
     *
     * @return array{int, int}
     */
    private function spanToPixels(float $x0, float $x1): array
    {
        return [
            max((int) ceil($x0 - 0.5), (int) ceil($this->clip->left - 0.5), 0),
            min((int) floor($x1 - 0.5) + 1, (int) ceil($this->clip->right() - 0.5), $this->width),
        ];
    }

    /**
     * 行的可绘范围：几何包围盒 ∩ clip ∩ 画布。
     *
     * 口径与 `rasterize()` 相同：像素中心 py = y + 0.5，两端含。
     *
     * @return array{int, int} 左闭右开；空范围时两个值相等
     */
    private function rowRange(float $minY, float $maxY): array
    {
        return [
            max((int) ceil($minY - 0.5), (int) ceil($this->clip->top - 0.5), 0),
            min((int) floor($maxY - 0.5) + 1, (int) ceil($this->clip->bottom() - 0.5), $this->height),
        ];
    }

    /**
     * @param list<array{float, float, float, float}> $edges
     * @return array{float, float, float, float} [minX, minY, maxX, maxY]
     */
    private function edgeBounds(array $edges): array
    {
        $minX = $edges[0][0];
        $minY = $edges[0][1];
        $maxX = $edges[0][2];
        $maxY = $edges[0][3];
        foreach ($edges as $e) {
            if ($e[0] < $minX) {
                $minX = $e[0];
            }
            if ($e[2] < $minX) {
                $minX = $e[2];
            }
            if ($e[0] > $maxX) {
                $maxX = $e[0];
            }
            if ($e[2] > $maxX) {
                $maxX = $e[2];
            }
            if ($e[1] < $minY) {
                $minY = $e[1];
            }
            if ($e[3] < $minY) {
                $minY = $e[3];
            }
            if ($e[1] > $maxY) {
                $maxY = $e[1];
            }
            if ($e[3] > $maxY) {
                $maxY = $e[3];
            }
        }

        return [$minX, $minY, $maxX, $maxY];
    }

    /**
     * 闭合多边形的偏移环：每个顶点做 miter。
     *
     * `Path::close()` 会把首点接回来，环常以"首点重复一次"的形式给出；不去掉的话
     * 首/尾各有一条退化边，miter 退化成单边法向偏移，角上出缺口。
     *
     * @param list<array{float, float}> $pts
     * @return list<array{float, float}>
     */
    private function offsetRing(array $pts, float $half, bool $left): array
    {
        $n = count($pts);
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = $this->miterPoint(
                $pts[($i - 1 + $n) % $n],
                $pts[$i],
                $pts[($i + 1) % $n],
                $half,
                $left
            );
        }

        return $out;
    }

    /**
     * 开放折线的偏移点列：首尾取所在边的法向，中间顶点做 miter。
     *
     * @param list<array{float, float}> $pts
     * @return list<array{float, float}>
     */
    private function offsetOpen(array $pts, float $half, bool $left): array
    {
        $n = count($pts);
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            if ($i === 0) {
                $out[] = $this->normalOffset($pts[0], $pts[1], $pts[0], $half, $left);
                continue;
            }
            if ($i === $n - 1) {
                $out[] = $this->normalOffset($pts[$n - 2], $pts[$n - 1], $pts[$n - 1], $half, $left);
                continue;
            }
            $out[] = $this->miterPoint($pts[$i - 1], $pts[$i], $pts[$i + 1], $half, $left);
        }

        return $out;
    }

    /**
     * 点 $p 沿**有向线段** $a→$b 的法向偏移 $half（$left 选左侧）。
     *
     * 方向由 $a→$b 定、与"偏移哪个点"解耦：否则首点要用反向边时只能对调
     * $a/$p，左右侧会跟着翻，开放的折线描边整条画空。
     *
     * @return array{float, float}
     */
    private function normalOffset(array $a, array $b, array $p, float $half, bool $left): array
    {
        $dx = $b[0] - $a[0];
        $dy = $b[1] - $a[1];
        $len = sqrt($dx * $dx + $dy * $dy);
        if ($len <= 0.0) {
            return [$p[0], $p[1]];
        }
        $nx = -$dy / $len;
        $ny = $dx / $len;
        if (!$left) {
            $nx = -$nx;
            $ny = -$ny;
        }

        return [$p[0] + $nx * $half, $p[1] + $ny * $half];
    }

    /**
     * 顶点 $cur 的 miter 点：两条偏移直线的交点，超出 `$half × MITER_LIMIT`
     * 时截断（仍是 miter，只是不无限伸成尖刺）。
     *
     * @return array{float, float}
     */
    private function miterPoint(array $prev, array $cur, array $next, float $half, bool $left): array
    {
        $d1x = $cur[0] - $prev[0];
        $d1y = $cur[1] - $prev[1];
        $d2x = $next[0] - $cur[0];
        $d2y = $next[1] - $cur[1];
        $l1 = sqrt($d1x * $d1x + $d1y * $d1y);
        $l2 = sqrt($d2x * $d2x + $d2y * $d2y);
        if ($l1 <= 0.0 || $l2 <= 0.0) {
            // 退化边：退回另一条边的法向
            return $l1 > 0.0
                ? $this->normalOffset($prev, $cur, $cur, $half, $left)
                : $this->normalOffset($cur, $next, $cur, $half, $left);
        }
        $d1x /= $l1;
        $d1y /= $l1;
        $d2x /= $l2;
        $d2y /= $l2;

        $s = $left ? 1.0 : -1.0;
        $p1x = $cur[0] - $d1y * $s * $half;
        $p1y = $cur[1] + $d1x * $s * $half;
        $p2x = $cur[0] - $d2y * $s * $half;
        $p2y = $cur[1] + $d2x * $s * $half;

        $denom = $d1x * $d2y - $d1y * $d2x;
        if (abs($denom) < 1e-9) {
            // 共线（或反向折）：两条偏移线平行，没有唯一交点
            return [$p2x, $p2y];
        }

        // P1 + t·d1 = P2 + s·d2 解 t
        $wx = $p2x - $p1x;
        $wy = $p2y - $p1y;
        $t = ($wx * $d2y - $wy * $d2x) / $denom;
        $mx = $p1x + $t * $d1x;
        $my = $p1y + $t * $d1y;

        $dx = $mx - $cur[0];
        $dy = $my - $cur[1];
        $dist = sqrt($dx * $dx + $dy * $dy);
        $limit = $half * self::MITER_LIMIT;
        if ($dist > $limit && $dist > 0.0) {
            $k = $limit / $dist;
            $mx = $cur[0] + $dx * $k;
            $my = $cur[1] + $dy * $k;
        }

        return [$mx, $my];
    }

    /**
     * 两个像素区间集（各自已排序且不相交）的对称差。
     *
     * @param list<array{int, int}> $a
     * @param list<array{int, int}> $b
     * @return list<array{int, int}>
     */
    private function xorPixelSpans(array $a, array $b): array
    {
        if ($a === []) {
            return $b;
        }
        if ($b === []) {
            return $a;
        }

        $marks = [];
        foreach ($a as $iv) {
            $marks[$iv[0]] = true;
            $marks[$iv[1]] = true;
        }
        foreach ($b as $iv) {
            $marks[$iv[0]] = true;
            $marks[$iv[1]] = true;
        }
        $keys = array_keys($marks);
        sort($keys);

        $out = [];
        $n = count($keys);
        for ($i = 0; $i + 1 < $n; $i++) {
            $lo = (int) $keys[$i];
            $hi = (int) $keys[$i + 1];
            if ($lo >= $hi) {
                continue;
            }
            $inA = $this->spanHasPixel($a, $lo);
            $inB = $this->spanHasPixel($b, $lo);
            if ($inA === $inB) {
                continue; // 两侧都在（重叠）或都不在 ⇒ 不进对称差
            }
            if ($out !== [] && $out[count($out) - 1][1] === $lo) {
                $out[count($out) - 1][1] = $hi; // 与上一段相邻 ⇒ 合并
            } else {
                $out[] = [$lo, $hi];
            }
        }

        return $out;
    }

    /**
     * @param list<array{int, int}> $spans
     */
    private function spanHasPixel(array $spans, int $x): bool
    {
        foreach ($spans as $iv) {
            if ($x >= $iv[0] && $x < $iv[1]) {
                return true;
            }
        }

        return false;
    }

    /**
     * 图像：`ImageHandle` 的 RGBA 最近邻 blit 到设备像素。
     *
     * 设备缓存按「图像身份 + 源区 + 目标设备尺寸」存紧凑采样；命中直接合成，
     * 采样表与源步长只付一次。缓存与直画公式逐字相同。
     */
    public function drawImage(ImageHandle $image, ?Rect $src, Rect $dst): void
    {
        if ($image->isEmpty()) {
            return;
        }

        // 显式 `(int)` 收窄：属性读取被 tpc 推成 `php::Var`，后面赋回已推成
        // `php::Int` 的变量会撞 "Cannot assign php::Var to php::Int"，只有 T2 构建看得到。
        $iw = (int) $image->width;
        $ih = (int) $image->height;

        if ($src === null) {
            $sx0 = 0.0;
            $sy0 = 0.0;
            $sx1 = (float) $iw;
            $sy1 = (float) $ih;
        } else {
            $sx0 = \max(0.0, $src->left);
            $sy0 = \max(0.0, $src->top);
            $sx1 = \min((float) $iw, $src->right());
            $sy1 = \min((float) $ih, $src->bottom());
        }
        $sw = $sx1 - $sx0;
        $sh = $sy1 - $sy0;
        if ($sw <= 0.0 || $sh <= 0.0) {
            return;
        }

        $device = $this->toDevice($dst);
        $dx0 = (int) \round($device->left);
        $dy0 = (int) \round($device->top);
        $dw = (int) \round($device->width);
        $dh = (int) \round($device->height);
        if ($dw <= 0 || $dh <= 0) {
            return;
        }

        $x0 = \max($dx0, 0, (int) $this->clip->left);
        $x1 = \min($dx0 + $dw, $this->width, (int) $this->clip->right());
        $y0 = \max($dy0, 0, (int) $this->clip->top);
        $y1 = \min($dy0 + $dh, $this->height, (int) $this->clip->bottom());
        if ($x0 >= $x1 || $y0 >= $y1) {
            return;
        }

        $cache = $this->rasterCache;
        if ($cache !== null && $dw * $dh <= self::TILE_MAX_PIXELS) {
            $key = $image->id() . '@' . $sx0 . ',' . $sy0 . ',' . $sw . ',' . $sh . '@' . $dw . ',' . $dh;
            $tile = $cache->findImageTile($key);
            if ($tile === null) {
                $tile = $this->buildImageTile($image, $iw, $ih, $sx0, $sy0, $sw, $sh, $dw, $dh);
                $cache->storeImageTile($key, $tile);
            }
            $this->blitImageTile($tile, $dx0, $dy0, $x0, $x1, $y0, $y1);

            return;
        }

        $this->drawImageDirect($image, $iw, $ih, $sx0, $sy0, $sw, $sh, $dx0, $dy0, $dw, $dh, $x0, $x1, $y0, $y1);
    }

    /** 采样到目标设备尺寸的紧凑 RGBA（未预乘，保持直画同一份源值）。 */
    private function buildImageTile(
        ImageHandle $image,
        int $iw,
        int $ih,
        float $sx0,
        float $sy0,
        float $sw,
        float $sh,
        int $dw,
        int $dh,
    ): ImageTile {
        $cols = [];
        for ($i = 0; $i < $dw; $i++) {
            $sx = (int) ($sx0 + ($i + 0.5) / $dw * $sw);
            if ($sx >= $iw) {
                $sx = $iw - 1;
            }
            if ($sx < 0) {
                $sx = 0;
            }
            $cols[] = $sx;
        }
        $rows = [];
        for ($j = 0; $j < $dh; $j++) {
            $sy = (int) ($sy0 + ($j + 0.5) / $dh * $sh);
            if ($sy >= $ih) {
                $sy = $ih - 1;
            }
            if ($sy < 0) {
                $sy = 0;
            }
            $rows[] = $sy;
        }

        $rgba = $image->rgba();
        $stride = $iw * 4;
        $out = \str_repeat("\x00", $dw * $dh * 4);
        $opaque = true;
        $o = 0;
        foreach ($rows as $sy) {
            $srcRow = $sy * $stride;
            foreach ($cols as $sx) {
                $si = $srcRow + $sx * 4;
                $out[$o] = $rgba[$si];
                $out[$o + 1] = $rgba[$si + 1];
                $out[$o + 2] = $rgba[$si + 2];
                $out[$o + 3] = $rgba[$si + 3];
                if ($rgba[$si + 3] !== "\xFF") {
                    $opaque = false;
                }
                $o += 4;
            }
        }

        return new ImageTile($dw, $dh, $out, $opaque);
    }

    /** 无缓存 / 超大图直画（每帧重算采样表）。 */
    private function drawImageDirect(
        ImageHandle $image,
        int $iw,
        int $ih,
        float $sx0,
        float $sy0,
        float $sw,
        float $sh,
        int $dx0,
        int $dy0,
        int $dw,
        int $dh,
        int $x0,
        int $x1,
        int $y0,
        int $y1,
    ): void {
        $colSrc = [];
        for ($x = $x0; $x < $x1; $x++) {
            $sx = (int) ($sx0 + ($x - $dx0 + 0.5) / $dw * $sw);
            if ($sx >= $iw) {
                $sx = $iw - 1;
            }
            if ($sx < 0) {
                $sx = 0;
            }
            $colSrc[$x - $x0] = $sx;
        }
        $rowSrc = [];
        for ($y = $y0; $y < $y1; $y++) {
            $sy = (int) ($sy0 + ($y - $dy0 + 0.5) / $dh * $sh);
            if ($sy >= $ih) {
                $sy = $ih - 1;
            }
            if ($sy < 0) {
                $sy = 0;
            }
            $rowSrc[$y - $y0] = $sy;
        }

        $rgba = $image->rgba();
        $stride = $iw * 4;
        $canvasW = $this->width;

        foreach ($rowSrc as $rowIdx => $srcY) {
            $y = $y0 + $rowIdx;
            $rowSpans = $this->clipRowSpansForRow($y);
            if ($rowSpans === []) {
                continue;
            }
            $srcRow = $srcY * $stride;
            foreach ($colSrc as $colIdx => $srcX) {
                $x = $x0 + $colIdx;
                if ($rowSpans !== null && !$this->spanHasPixel($rowSpans, $x)) {
                    continue;
                }

                $si = $srcRow + $srcX * 4;
                $sa = \ord($rgba[$si + 3]);
                if ($sa === 0) {
                    continue;
                }

                $p = ($y * $canvasW + $x) * 4;
                if ($sa === 255) {
                    $this->pixels[$p] = $rgba[$si];
                    $this->pixels[$p + 1] = $rgba[$si + 1];
                    $this->pixels[$p + 2] = $rgba[$si + 2];
                    $this->pixels[$p + 3] = "\xFF";
                    continue;
                }
                $inverse = 255 - $sa;
                $this->pixels[$p] = \chr((int) \round((\ord($rgba[$si]) * $sa + \ord($this->pixels[$p]) * $inverse) / 255));
                $this->pixels[$p + 1] = \chr((int) \round((\ord($rgba[$si + 1]) * $sa + \ord($this->pixels[$p + 1]) * $inverse) / 255));
                $this->pixels[$p + 2] = \chr((int) \round((\ord($rgba[$si + 2]) * $sa + \ord($this->pixels[$p + 2]) * $inverse) / 255));
                $this->pixels[$p + 3] = \chr(\min(255, $sa + (int) \round(\ord($this->pixels[$p + 3]) * $inverse / 255)));
            }
        }
    }

    /** 紧凑采样位图按设备像素合成到画布；公式与 `drawImageDirect()` 逐字节相同。 */
    private function blitImageTile(ImageTile $tile, int $dx0, int $dy0, int $x0, int $x1, int $y0, int $y1): void
    {
        $tw = $tile->width;
        $stride = $tw * 4;
        $pixels = $tile->pixels;
        $canvasW = $this->width;

        if ($tile->opaque && $this->clipRows === null) {
            $canvasStride = $canvasW * 4;
            $leftBytes = $x0 * 4;
            $rightStart = $x1 * 4;
            $rightBytes = ($canvasW - $x1) * 4;
            $copyLen = ($x1 - $x0) * 4;
            $tx0 = $x0 - $dx0;
            $ty0 = $y0 - $dy0;
            $parts = [];
            if ($y0 > 0) {
                $parts[] = \substr($this->pixels, 0, $y0 * $canvasStride);
            }
            for ($y = $y0; $y < $y1; $y++) {
                $rowStart = $y * $canvasStride;
                if ($leftBytes > 0) {
                    $parts[] = \substr($this->pixels, $rowStart, $leftBytes);
                }
                $parts[] = \substr($pixels, ($ty0 + ($y - $y0)) * $stride + $tx0 * 4, $copyLen);
                if ($rightBytes > 0) {
                    $parts[] = \substr($this->pixels, $rowStart + $rightStart, $rightBytes);
                }
            }
            if ($y1 < $this->height) {
                $parts[] = \substr($this->pixels, $y1 * $canvasStride);
            }
            $this->pixels = \implode('', $parts);

            return;
        }

        for ($y = $y0; $y < $y1; $y++) {
            $rowSpans = $this->clipRowSpansForRow($y);
            if ($rowSpans === []) {
                continue;
            }
            $tileRow = ($y - $dy0) * $stride;
            for ($x = $x0; $x < $x1; $x++) {
                if ($rowSpans !== null && !$this->spanHasPixel($rowSpans, $x)) {
                    continue;
                }
                $ti = $tileRow + ($x - $dx0) * 4;
                $sa = \ord($pixels[$ti + 3]);
                if ($sa === 0) {
                    continue;
                }
                $p = ($y * $canvasW + $x) * 4;
                if ($sa === 255) {
                    $this->pixels[$p] = $pixels[$ti];
                    $this->pixels[$p + 1] = $pixels[$ti + 1];
                    $this->pixels[$p + 2] = $pixels[$ti + 2];
                    $this->pixels[$p + 3] = "\xFF";
                    continue;
                }
                $inverse = 255 - $sa;
                $this->pixels[$p] = \chr((int) \round((\ord($pixels[$ti]) * $sa + \ord($this->pixels[$p]) * $inverse) / 255));
                $this->pixels[$p + 1] = \chr((int) \round((\ord($pixels[$ti + 1]) * $sa + \ord($this->pixels[$p + 1]) * $inverse) / 255));
                $this->pixels[$p + 2] = \chr((int) \round((\ord($pixels[$ti + 2]) * $sa + \ord($this->pixels[$p + 2]) * $inverse) / 255));
                $this->pixels[$p + 3] = \chr(\min(255, $sa + (int) \round(\ord($this->pixels[$p + 3]) * $inverse / 255)));
            }
        }
    }

    public function drawShadow(Shadow $shadow): void
    {
        $this->unsupportedOp('drawShadow', 'Optional');
    }

    /** 绘制保留层：直接展开回放（属性读当前值） */
    public function drawLayer(Layer $layer): void
    {
        $layer->replay($this);
    }

    /**
     * 绘制一张命令流：设备光栅缓存命中 ⇒ 整张位图按设备像素合成（不重放命令、不重光栅）；
     * 未命中 / 不宜缓存 / 矩阵模式 ⇒ 逐条回放。
     *
     * ★ 缓存路径把平移吸附到设备像素网格（`round(offset·dpr)`）：位图按零偏移的设备
     *   网格光栅，只能按整设备像素摆；首次只登记不缓存，但同样吸附 ⇒ 首帧与后续帧
     *   不会差半像素（裸画布没有缓存，走原回放，golden 不受影响）。
     */
    public function drawPicture(DisplayList $picture): void
    {
        $cache = $this->rasterCache;
        if ($cache === null || $this->transform !== null || $picture->count() === 0) {
            $this->replayPicture($picture, 0.0, 0.0);

            return;
        }
        $bounds = $picture->bounds();
        if ($bounds === null || !$picture->isSelfContained()) {
            $this->replayPicture($picture, 0.0, 0.0);

            return;
        }

        $dpr = (float) $this->scale->dpr;
        $dx0 = (int) \floor(((float) $bounds->left) * $dpr);
        $dy0 = (int) \floor(((float) $bounds->top) * $dpr);
        $dw = (int) \ceil(((float) $bounds->right()) * $dpr) - $dx0;
        $dh = (int) \ceil(((float) $bounds->bottom()) * $dpr) - $dy0;
        if ($dw <= 0 || $dh <= 0 || $dw * $dh > self::TILE_MAX_PIXELS) {
            $this->replayPicture($picture, 0.0, 0.0);

            return;
        }

        $key = $picture->id() . '@' . $dx0 . ',' . $dy0 . ',' . $dw . ',' . $dh . '@' . (string) $dpr;
        $tile = $cache->find($key);
        if ($tile === null) {
            if (!$cache->admit($key)) {
                $snapX = \round($this->offsetX * $dpr) / $dpr - $this->offsetX;
                $snapY = \round($this->offsetY * $dpr) / $dpr - $this->offsetY;
                $this->replayPicture($picture, $snapX, $snapY);

                return;
            }
            $tile = $this->rasterizePicture($picture, $dx0, $dy0, $dw, $dh);
            if ($tile === null) {
                $this->replayPicture($picture, 0.0, 0.0);

                return;
            }
            $cache->store($key, $tile);
        }

        $px = $dx0 + (int) \round($this->offsetX * $dpr);
        $py = $dy0 + (int) \round($this->offsetY * $dpr);
        $this->blitTile($tile, $px, $py);
    }

    /** 直接回放命令流（可带设备像素吸附的额外平移） */
    private function replayPicture(DisplayList $picture, float $snapX, float $snapY): void
    {
        if ($snapX !== 0.0 || $snapY !== 0.0) {
            $this->save();
            $this->translate($snapX, $snapY);
            $picture->replay($this);
            $this->restore();
        } else {
            $picture->replay($this);
        }
    }

    /**
     * 把命令流光栅成一张位图：位图原点 = 零偏移设备网格上的 `(dx0, dy0)`，
     * 所以回放偏移是 `(-dx0/dpr, -dy0/dpr)`（与直画时每个 op 的量化逐像素等价）。
     */
    private function rasterizePicture(DisplayList $picture, int $dx0, int $dy0, int $dw, int $dh): ?RasterTile
    {
        $dpr = (float) $this->scale->dpr;
        $tile = new self($dw, $dh, null, $this->scale, $this->rasterCache);
        $tile->translate(-(float) $dx0 / $dpr, -(float) $dy0 / $dpr);
        $picture->replay($tile);
        $tile->assertFrameBalanced();
        $pixels = $tile->toRgba();
        if (\strlen($pixels) !== $dw * $dh * 4) {
            return null;
        }

        return new RasterTile($dw, $dh, self::isOpaqueTile($pixels), $pixels, 0);
    }

    /** 位图按设备像素 1:1 合成到 `($px, $py)`（source-over，尊重矩形与路径裁剪） */
    private function blitTile(RasterTile $tile, int $px, int $py): void
    {
        $tw = (int) $tile->width;
        $th = (int) $tile->height;
        $x0 = \max($px, 0, (int) $this->clip->left);
        $x1 = \min($px + $tw, $this->width, (int) $this->clip->right());
        $y0 = \max($py, 0, (int) $this->clip->top);
        $y1 = \min($py + $th, $this->height, (int) $this->clip->bottom());
        if ($x0 >= $x1 || $y0 >= $y1) {
            return;
        }
        $src = $tile->pixels;
        $stride = $tw * 4;
        $canvasW = $this->width;
        if ($tile->opaque && $this->clipRows === null) {
            // 不透明且无路径裁剪：整行切片拼一次（每字节只拷一次）；逐行 substr_replace
            // 会把整张画布拷 rows 遍，命中缓存反而比直画慢。
            $canvasStride = $canvasW * 4;
            $leftBytes = $x0 * 4;
            $rightStart = $x1 * 4;
            $rightBytes = ($canvasW - $x1) * 4;
            $copyLen = ($x1 - $x0) * 4;
            $parts = [];
            if ($y0 > 0) {
                $parts[] = \substr($this->pixels, 0, $y0 * $canvasStride);
            }
            for ($y = $y0; $y < $y1; $y++) {
                $rowStart = $y * $canvasStride;
                if ($leftBytes > 0) {
                    $parts[] = \substr($this->pixels, $rowStart, $leftBytes);
                }
                $parts[] = \substr($src, ($y - $py) * $stride + ($x0 - $px) * 4, $copyLen);
                if ($rightBytes > 0) {
                    $parts[] = \substr($this->pixels, $rowStart + $rightStart, $rightBytes);
                }
            }
            if ($y1 < $this->height) {
                $parts[] = \substr($this->pixels, $y1 * $canvasStride);
            }
            $this->pixels = \implode('', $parts);

            return;
        }
        for ($y = $y0; $y < $y1; $y++) {
            $rowSpans = $this->clipRowSpansForRow($y);
            if ($rowSpans === []) {
                continue;
            }
            $srcRow = ($y - $py) * $stride;
            for ($x = $x0; $x < $x1; $x++) {
                if ($rowSpans !== null && !$this->spanHasPixel($rowSpans, $x)) {
                    continue;
                }
                $si = $srcRow + ($x - $px) * 4;
                $sa = \ord($src[$si + 3]);
                if ($sa === 0) {
                    continue;
                }
                $p = ($y * $canvasW + $x) * 4;
                if ($sa === 255) {
                    $this->pixels[$p] = $src[$si];
                    $this->pixels[$p + 1] = $src[$si + 1];
                    $this->pixels[$p + 2] = $src[$si + 2];
                    $this->pixels[$p + 3] = "\xFF";
                    continue;
                }
                // 预乘 source-over，与 popLayer() 逐字同式
                $inv = 255 - $sa;
                $this->pixels[$p] = \chr((int) \round((\ord($src[$si]) * 255 + \ord($this->pixels[$p]) * $inv) / 255));
                $this->pixels[$p + 1] = \chr((int) \round((\ord($src[$si + 1]) * 255 + \ord($this->pixels[$p + 1]) * $inv) / 255));
                $this->pixels[$p + 2] = \chr((int) \round((\ord($src[$si + 2]) * 255 + \ord($this->pixels[$p + 2]) * $inv) / 255));
                $this->pixels[$p + 3] = \chr(\min(255, $sa + (int) \round(\ord($this->pixels[$p + 3]) * $inv / 255)));
            }
        }
    }

    private static function isOpaqueTile(string $pixels): bool
    {
        $n = \strlen($pixels);
        for ($i = 3; $i < $n; $i += 4) {
            if ($pixels[$i] !== "\xFF") {
                return false;
            }
        }

        return true;
    }

    /**
     * 压入离屏层：换上一块全透明同尺寸缓冲，层内内容先画在它上面。
     */
    public function pushLayer(float $opacity): void
    {
        $this->layers[] = [
            $this->pixels,
            \max(0.0, \min(1.0, $opacity)),
            \max(0, (int) $this->clip->left),
            \max(0, (int) $this->clip->top),
            \min($this->width, (int) $this->clip->right()),
            \min($this->height, (int) $this->clip->bottom()),
        ];
        $this->pixels = str_repeat("\x00", $this->width * $this->height * 4);
    }

    /**
     * 弹出离屏层：把本层缓冲按不透明度合成回父缓冲，再恢复父缓冲。
     *
     * 预乘源色按 `factor` 缩放后做 source-over：`out = src*f + dst*(1 - a*f)`。
     * 只扫压栈时裁剪区内的像素：层内绘制都受那圈裁剪，外面恒透明，跳过逐值等价。
     */
    public function popLayer(): void
    {
        $frame = array_pop($this->layers);
        if ($frame === null) {
            return; // 未配对由录制侧拦截
        }
        $layerPixels = $this->pixels;
        $this->pixels = $frame[0];
        $factor = (float) $frame[1];
        if ($factor <= 0.0) {
            return;
        }
        $x0 = (int) $frame[2];
        $y0 = (int) $frame[3];
        $x1 = (int) $frame[4];
        $y1 = (int) $frame[5];
        $width = $this->width;
        for ($y = $y0; $y < $y1; $y++) {
            $rowBase = $y * $width;
            for ($x = $x0; $x < $x1; $x++) {
                $p = ($rowBase + $x) * 4;
                $sa = \ord($layerPixels[$p + 3]);
                if ($sa === 0) {
                    continue;
                }
                $sr = \ord($layerPixels[$p]);
                $sg = \ord($layerPixels[$p + 1]);
                $sb = \ord($layerPixels[$p + 2]);
                if ($factor < 1.0) {
                    $sr = (int) \round($sr * $factor);
                    $sg = (int) \round($sg * $factor);
                    $sb = (int) \round($sb * $factor);
                    $sa = (int) \round($sa * $factor);
                    if ($sa === 0) {
                        continue;
                    }
                }
                if ($sa === 255) {
                    $this->pixels[$p] = \chr($sr);
                    $this->pixels[$p + 1] = \chr($sg);
                    $this->pixels[$p + 2] = \chr($sb);
                    $this->pixels[$p + 3] = "\xFF";
                    continue;
                }
                $inv = 255 - $sa;
                $this->pixels[$p] = \chr((int) \round(($sr * 255 + \ord($this->pixels[$p]) * $inv) / 255));
                $this->pixels[$p + 1] = \chr((int) \round(($sg * 255 + \ord($this->pixels[$p + 1]) * $inv) / 255));
                $this->pixels[$p + 2] = \chr((int) \round(($sb * 255 + \ord($this->pixels[$p + 2]) * $inv) / 255));
                $this->pixels[$p + 3] = \chr(\min(255, $sa + (int) \round(\ord($this->pixels[$p + 3]) * $inv / 255)));
            }
        }
    }

    /**
     * 模糊背景（毛玻璃底）—— **Raster 不做模糊**：调用合法、不报错、一个像素都
     * 不改，效果退化成半透明面板。
     *
     * 模糊是质感而非层次信息，缺了仍读得出层级，所以归 Extended 而非 Optional。
     */
    public function blurBackdrop(float $sigma, Rect $rect): void
    {
    }

    /**
     * 压入路径裁剪：每行 x 区间掩码。与 `pushClip(Rect)` 叠加即求交，弹栈都用
     * `popClip()`。
     *
     * 空路径 = 裁剪区为空，但**仍然压栈**：录制侧无条件录这一 op，不压栈会让
     * `popClip` 多弹一层，把外层的裁剪弹掉。
     */
    public function pushClipPath(Path $path): void
    {
        $edges = [];
        foreach ($this->flattenPath($path) as $sub) {
            foreach ($this->ringEdges($sub[0], $sub[1]) as $e) {
                $edges[] = $e;
            }
        }

        $previousClip = $this->clip;
        $previousRows = $this->clipRows;

        if ($edges === []) {
            $this->clipRows = [];
        } else {
            $bounds = $this->edgeBounds($edges);
            // 粗筛：clip 缩到路径包围盒（行掩码随后做精筛）
            $this->clip = $this->clip->intersect(
                new Rect($bounds[0], $bounds[1], $bounds[2] - $bounds[0], $bounds[3] - $bounds[1])
            );
            $this->clipRows = $this->buildClipRows($edges);
        }

        $this->clipStack[] = [$previousClip, $previousRows];
    }

    /**
     * 压入路径裁剪时构建行掩码。
     *
     * 必须与**已有的**行掩码按行求交：只把 `$clip` 缩到包围盒不够 —— 外圆内大
     * 矩形时，矩形包围盒覆盖整个圆 ⇒ 外圆约束被丢掉，嵌套裁剪失效。
     *
     * @param list<array{float, float, float, float}> $edges
     * @return list<array{int, int, list<array{int, int}>}>
     */
    private function buildClipRows(array $edges): array
    {
        $bounds = $this->edgeBounds($edges);
        [$ya, $yb] = $this->rowRange($bounds[1], $bounds[3]);

        $rows = [];
        for ($y = $ya; $y < $yb; $y++) {
            $spans = $this->rowPixelSpans($edges, $y + 0.5);
            if ($this->clipRows !== null) {
                $spans = $this->intersectSpans($spans, $this->clipRowSpansForRow($y));
            }
            if ($spans === []) {
                continue;
            }
            $last = count($rows) - 1;
            if ($last >= 0 && $rows[$last][1] === $y && $rows[$last][2] === $spans) {
                $rows[$last][1] = $y + 1;
                continue;
            }
            $rows[] = [$y, $y + 1, $spans];
        }

        return $rows;
    }

    /**
     * 两个已排序、互不相交的像素区间表求交。
     *
     * @param list<array{int, int}> $a
     * @param list<array{int, int}> $b
     * @return list<array{int, int}>
     */
    private function intersectSpans(array $a, array $b): array
    {
        $out = [];
        $i = 0;
        $j = 0;
        $na = count($a);
        $nb = count($b);
        while ($i < $na && $j < $nb) {
            $lo = max($a[$i][0], $b[$j][0]);
            $hi = min($a[$i][1], $b[$j][1]);
            if ($lo < $hi) {
                $out[] = [$lo, $hi];
            }
            if ($a[$i][1] <= $b[$j][1]) {
                $i++;
            } else {
                $j++;
            }
        }

        return $out;
    }

    /**
     * 一行上的路径裁剪区间（像素、左闭右开、已排序不相交）。
     *
     * @return ?array null = 没有路径裁剪（整行放行）；[] = 整行被裁
     */
    private function clipRowSpansForRow(int $y): ?array
    {
        if ($this->clipRows === null) {
            return null;
        }

        return self::spansAtRow($this->clipRows, $y);
    }

    /**
     * 行掩码在行 `$y` 的跨度（二分；条目按 y0 升序、行区间 `[y0, y1)`）。
     *
     * @param list<array{int, int, list<array{int, int}>}> $rows
     * @return list<array{int, int}> `[]` = 整行被裁
     */
    private static function spansAtRow(array $rows, int $y): array
    {
        $lo = 0;
        $hi = \count($rows) - 1;
        while ($lo <= $hi) {
            $mid = ($lo + $hi) >> 1;
            $entry = $rows[$mid];
            if ($y < $entry[0]) {
                $hi = $mid - 1;
            } elseif ($y >= $entry[1]) {
                $lo = $mid + 1;
            } else {
                return $entry[2];
            }
        }

        return [];
    }

    private function unsupportedOp(string $op, string $tier): void
    {
        Errors::report(CanvasCapabilities::unsupportedMessage($op, 'RasterCanvas', $tier));
    }
    private function toDevice(Rect $rect): Rect
    {
        $t = $this->transform;
        if ($t !== null) {
            // 矩阵模式：取轴对齐外接框（旋转矩形的按行扫描无法直接表达）
            return $this->scale->quantizeRect($t->applyRect($rect));
        }

        return $this->scale->deviceRect($rect, $this->offsetX, $this->offsetY);
    }

    /** 缓存字形：只遍历非零墨点，内联 source-over（与 `blendBitmap()` 逐字节同式） */
    private function blendGlyphMask(GlyphMask $mask, Color $color, float $penX, float $baselineY): void
    {
        if ($this->clipRows !== null) {
            $this->blendBitmap($mask->bitmap, $color, $penX, $baselineY);

            return;
        }
        $colorAlpha = $color->a;
        if ($colorAlpha === 0) {
            return;
        }
        $left = (int) \round($this->scale->deviceX($penX)) + $mask->bitmap->bearingX;
        $top = (int) \round($this->scale->deviceY($baselineY)) + $mask->bitmap->bearingY;

        $clipLeft = (int) $this->clip->left;
        $clipRight = (int) $this->clip->right();
        $clipTop = (int) $this->clip->top;
        $clipBottom = (int) $this->clip->bottom();
        $canvasW = $this->width;
        $canvasH = $this->height;
        $cr = $color->r;
        $cg = $color->g;
        $cb = $color->b;

        foreach ($mask->ink as $ink) {
            $x = $left + $ink[0];
            if ($x < 0 || $x >= $canvasW || $x < $clipLeft || $x >= $clipRight) {
                continue;
            }
            $y = $top + $ink[1];
            if ($y < 0 || $y >= $canvasH || $y < $clipTop || $y >= $clipBottom) {
                continue;
            }
            $coverage = $ink[2];
            $alpha = $colorAlpha === 255 ? $coverage : \intdiv($colorAlpha * $coverage + 127, 255);
            if ($alpha <= 0) {
                continue;
            }
            $i = ($y * $canvasW + $x) * 4;
            if ($alpha >= 255) {
                $this->pixels[$i] = \chr($cr);
                $this->pixels[$i + 1] = \chr($cg);
                $this->pixels[$i + 2] = \chr($cb);
                $this->pixels[$i + 3] = "\xFF";
                continue;
            }
            $inverse = 255 - $alpha;
            $this->pixels[$i] = \chr(\intdiv($cr * $alpha + \ord($this->pixels[$i]) * $inverse + 127, 255));
            $this->pixels[$i + 1] = \chr(\intdiv($cg * $alpha + \ord($this->pixels[$i + 1]) * $inverse + 127, 255));
            $this->pixels[$i + 2] = \chr(\intdiv($cb * $alpha + \ord($this->pixels[$i + 2]) * $inverse + 127, 255));
            $this->pixels[$i + 3] = \chr(\min(255, $alpha + \intdiv(\ord($this->pixels[$i + 3]) * $inverse + 127, 255)));
        }
    }

    /** 覆盖位图按 source-over 混合（覆盖率即 alpha） */
    private function blendBitmap(GlyphBitmap $bitmap, Color $color, float $penX, float $baselineY): void
    {
        // 位图已在设备像素空间：`bearingX/Y` 是相对笔位的偏移
        $left = (int) round($this->scale->deviceX($penX)) + $bitmap->bearingX;
        $top = (int) round($this->scale->deviceY($baselineY)) + $bitmap->bearingY;

        $clipLeft = (int) $this->clip->left;
        $clipRight = (int) $this->clip->right();
        $clipTop = (int) $this->clip->top;
        $clipBottom = (int) $this->clip->bottom();

        for ($by = 0; $by < $bitmap->height; $by++) {
            $y = $top + $by;
            if ($y < 0 || $y >= $this->height || $y < $clipTop || $y >= $clipBottom) {
                continue;
            }
            // 路径裁剪也裁文字：一行查一次掩码，行内逐像素判；无裁剪时是 null。
            $rowSpans = $this->clipRowSpansForRow($y);
            for ($bx = 0; $bx < $bitmap->width; $bx++) {
                $x = $left + $bx;
                if ($x < 0 || $x >= $this->width || $x < $clipLeft || $x >= $clipRight) {
                    continue;
                }
                if ($rowSpans !== null && !$this->spanHasPixel($rowSpans, $x)) {
                    continue;
                }
                $coverage = $bitmap->coverageAt($bx, $by);
                if ($coverage === 0) {
                    continue;
                }
                $this->blend($x, $y, $color, $coverage);
            }
        }
    }

    private function rasterize(Rect $rect, float $radius, Color $color, ?Rect $hole, float $holeRadius, ?Gradient $gradient = null): void
    {
        if ($color->a === 0) {
            return;
        }

        // 全部区间换算成**整数像素**：像素中心 px = x + 0.5。`insideRoundRect` 的
        // 矩形门两端含 ⇒ [ceil(left-0.5), floor(right-0.5)+1)；`clip` 左闭右开
        // ⇒ [ceil(left-0.5), ceil(right-0.5))。
        $rx0 = (int) ceil($rect->left - 0.5);
        $rx1 = (int) floor($rect->right() - 0.5) + 1;
        $ry0 = (int) ceil($rect->top - 0.5);
        $ry1 = (int) floor($rect->bottom() - 0.5) + 1;

        $xa = max($rx0, (int) ceil($this->clip->left - 0.5), 0);
        $xb = min($rx1, (int) ceil($this->clip->right() - 0.5), $this->width);
        $ya = max($ry0, (int) ceil($this->clip->top - 0.5), 0);
        $yb = min($ry1, (int) ceil($this->clip->bottom() - 0.5), $this->height);
        if ($xa >= $xb || $ya >= $yb) {
            return;
        }

        $opaque = $color->a >= 255;
        $lut = $opaque ? null : $this->blendLut($color);

        for ($y = $ya; $y < $yb; $y++) {
            $py = $y + 0.5;

            // 圆角的行内区间：中部行整段在内，上下边带行从两端向内扫（最多 radius 个像素）
            $x0 = $xa;
            $x1 = $xb;
            if ($radius > 0.0 && ($py < $rect->top + $radius || $py > $rect->bottom() - $radius)) {
                while ($x0 < $x1 && !$this->insideRoundRect($x0 + 0.5, $py, $rect, $radius)) {
                    $x0++;
                }
                while ($x1 > $x0 && !$this->insideRoundRect($x1 - 0.5, $py, $rect, $radius)) {
                    $x1--;
                }
            }
            if ($x0 >= $x1) {
                continue;
            }

            // 洞的挖空只在当前行落进洞的纵向范围时做（挖掉中间那段、剩左右两段）；
            // 行在洞之上/之下（顶/底边带）⇒ 整行都是墨。
            // 反过来的写法会把矩形描边的顶/底边整条吞掉，只剩左右竖边。
            if ($hole !== null && $py >= $hole->top && $py < $hole->bottom()) {
                $h0 = max($x0, (int) ceil($hole->left - 0.5));
                $h1 = min($x1, (int) floor($hole->right() - 0.5) + 1);
                if ($h0 < $h1 && $holeRadius > 0.0
                    && ($py < $hole->top + $holeRadius || $py > $hole->bottom() - $holeRadius)
                ) {
                    while ($h0 < $h1 && !$this->insideRoundRect($h0 + 0.5, $py, $hole, $holeRadius)) {
                        $h0++;
                    }
                    while ($h1 > $h0 && !$this->insideRoundRect($h1 - 0.5, $py, $hole, $holeRadius)) {
                        $h1--;
                    }
                }
                if ($h0 < $h1) {
                    $this->fillSpanOrGrad($y, $x0, $h0, $color, $opaque, $lut, $gradient);
                    $this->fillSpanOrGrad($y, $h1, $x1, $color, $opaque, $lut, $gradient);
                } else {
                    $this->fillSpanOrGrad($y, $x0, $x1, $color, $opaque, $lut, $gradient);
                }
            } else {
                $this->fillSpanOrGrad($y, $x0, $x1, $color, $opaque, $lut, $gradient);
            }
            continue;
        }
    }

    /**
     * 一段水平像素 run：有渐变走逐像素插值，否则走常量色快速路径。
     */
    private function fillSpanOrGrad(int $y, int $xa, int $xb, Color $color, bool $opaque, ?array $lut, ?Gradient $gradient): void
    {
        // 路径裁剪的行掩码在这里统一施加：它是**所有**填充的最终出口，一个注入点
        // 覆盖整条绘制路径。`null` = 没有路径裁剪（整段直画，避免每行分配数组）；
        // `[]` = 本行整段不可画，落到下面的 foreach 自然零次迭代。
        $spans = $this->clipRowSpansForRow($y);

        if ($spans === null) {
            if ($gradient === null) {
                $this->fillSpan($y, $xa, $xb, $color, $opaque, $lut);

                return;
            }

            $this->fillSpanGrad($y, $xa, $xb, $gradient);

            return;
        }

        foreach ($spans as $s) {
            $a = max($xa, $s[0]);
            $b = min($xb, $s[1]);

            if ($a >= $b) {
                continue;
            }

            if ($gradient === null) {
                $this->fillSpan($y, $a, $b, $color, $opaque, $lut);

                continue;
            }

            $this->fillSpanGrad($y, $a, $b, $gradient);
        }
    }

    /** 渐变段：逐像素按位置取色（source-over 混合，半透明自然过渡） */
    private function fillSpanGrad(int $y, int $x0, int $x1, Gradient $g): void
    {
        $py = (float) ($y + 0.5);
        for ($x = $x0; $x < $x1; $x++) {
            $this->blend($x, $y, $this->gradientColorAt($g, (float) ($x + 0.5), $py));
        }
    }

    /**
     * 渐变采样：设备像素 (px,py) → 颜色。
     *
     * 渐变端点是**逻辑坐标**，转设备 = 与 `toDevice()` 同一变换（但不量化，渐变要连续）。
     */
    private function gradientColorAt(Gradient $g, float $px, float $py): Color
    {
        if ($g->isRadial()) {
            $cx = $this->transformedX($g->x1, $g->y1);
            $cy = $this->transformedY($g->x1, $g->y1);
            $radius = max($this->scale->deviceLength((float) $g->x2), 1e-6);
            $dx = $px - $cx;
            $dy = $py - $cy;
            $t = sqrt($dx * $dx + $dy * $dy) / $radius;
        } else {
            $x1 = $this->transformedX($g->x1, $g->y1);
            $y1 = $this->transformedY($g->x1, $g->y1);
            $x2 = $this->transformedX($g->x2, $g->y2);
            $y2 = $this->transformedY($g->x2, $g->y2);
            $ex = $x2 - $x1;
            $ey = $y2 - $y1;
            $len2 = $ex * $ex + $ey * $ey;
            $t = $len2 <= 0.0 ? 0.0 : (($px - $x1) * $ex + ($py - $y1) * $ey) / $len2;
        }

        if ($t < 0.0) {
            $t = 0.0;
        } elseif ($t > 1.0) {
            $t = 1.0;
        }

        $colors = $g->colors;
        $stops = $g->stops;
        $n = count($colors);

        if ($stops === []) {
            if ($n === 1) {
                return $colors[0];
            }
            $seg = $t * ($n - 1);
            $i = (int) $seg;
            if ($i >= $n - 1) {
                return $colors[$n - 1];
            }
            return Color::lerp($colors[$i], $colors[$i + 1], $seg - $i);
        }

        if ($t <= $stops[0]) {
            return $colors[0];
        }
        if ($t >= $stops[$n - 1]) {
            return $colors[$n - 1];
        }
        for ($i = 1; $i < $n; $i++) {
            if ($t <= $stops[$i]) {
                $a = $stops[$i - 1];
                $b = $stops[$i];
                $f = $b > $a ? ($t - $a) / ($b - $a) : 0.0;

                return Color::lerp($colors[$i - 1], $colors[$i], $f);
            }
        }

        return $colors[$n - 1];
    }

    /** 写一段水平像素 run（同一行、同一颜色；opaque 原地写，半透明查表） */
    private function fillSpan(int $y, int $xa, int $xb, Color $color, bool $opaque, ?array $lut): void
    {
        if ($xa >= $xb) {
            return;
        }

        // 不透明：预编码四个单字节串，逐像素原地写（refcount==1 时是 O(1)）
        if ($opaque) {
            $key = $color->r . ',' . $color->g . ',' . $color->b;
            $chunk = $this->opaqueChunks[$key] ?? null;
            if ($chunk === null) {
                if (count($this->opaqueChunks) >= self::CACHE_MAX) {
                    $this->opaqueChunks = [];
                }
                $chunk = [chr($color->r), chr($color->g), chr($color->b), "\xFF"];
                $this->opaqueChunks[$key] = $chunk;
            }
            [$c0, $c1, $c2, $c3] = $chunk;

            $base = $y * $this->width;
            for ($x = $xa; $x < $xb; $x++) {
                $i = ($base + $x) * 4;
                $this->pixels[$i] = $c0;
                $this->pixels[$i + 1] = $c1;
                $this->pixels[$i + 2] = $c2;
                $this->pixels[$i + 3] = $c3;
            }

            return;
        }

        // 半透明：目标字节预混合表（alpha 在本 span 内恒定 ⇒ 每像素 4 次查表）
        $base = $y * $this->width;
        for ($x = $xa; $x < $xb; $x++) {
            $i = ($base + $x) * 4;
            $this->pixels[$i] = $lut[0][ord($this->pixels[$i])];
            $this->pixels[$i + 1] = $lut[1][ord($this->pixels[$i + 1])];
            $this->pixels[$i + 2] = $lut[2][ord($this->pixels[$i + 2])];
            $this->pixels[$i + 3] = $lut[3][ord($this->pixels[$i + 3])];
        }
    }

    /**
     * 半透明填充的预混合表：四条 256 项目标字节。
     *
     * 公式与 `blend()` 逐字节相同（`(int) round((c*alpha + old*(255-alpha)) / 255)`）
     * ⇒ 输出与旧逐像素实现完全一致。
     *
     * @return array<int, array<int, string>>
     */
    private function blendLut(Color $color): array
    {
        $key = $color->r . ',' . $color->g . ',' . $color->b . ',' . $color->a;
        $lut = $this->blendLuts[$key] ?? null;
        if ($lut !== null) {
            return $lut;
        }

        $inverse = 255 - $color->a;
        $tables = [];
        foreach ([$color->r, $color->g, $color->b] as $channel) {
            $table = [];
            for ($old = 0; $old < 256; $old++) {
                $table[$old] = chr((int) round(($channel * $color->a + $old * $inverse) / 255));
            }
            $tables[] = $table;
        }
        // alpha 通道：dst_a = min(255, alpha + round(old_a * inverse / 255))
        $alphaTable = [];
        for ($old = 0; $old < 256; $old++) {
            $alphaTable[$old] = chr(min(255, $color->a + (int) round($old * $inverse / 255)));
        }
        $tables[] = $alphaTable;

        if (count($this->blendLuts) >= self::CACHE_MAX) {
            $this->blendLuts = [];
        }
        $this->blendLuts[$key] = $tables;

        return $tables;
    }

    private function insideRoundRect(float $px, float $py, Rect $rect, float $radius): bool
    {
        if ($px < $rect->left || $px > $rect->right() || $py < $rect->top || $py > $rect->bottom()) {
            return false;
        }
        if ($radius <= 0.0) {
            return true;
        }

        $radius = min($radius, min($rect->width, $rect->height) / 2.0);
        $cx = min(max($px, $rect->left + $radius), $rect->right() - $radius);
        $cy = min(max($py, $rect->top + $radius), $rect->bottom() - $radius);
        $dx = $px - $cx;
        $dy = $py - $cy;

        return $dx * $dx + $dy * $dy <= $radius * $radius;
    }

    /**
     * source-over 混合。
     *
     * `$coverage` 是字形位图的覆盖度（0..255）：`alpha = 颜色 alpha × 覆盖率`，
     * 于是**抗锯齿的边缘**与"半透明色"走同一条混合路径，不另开一条。
     */
    private function blend(int $x, int $y, Color $color, int $coverage = 255): void
    {
        $i = ($y * $this->width + $x) * 4;
        $alpha = (int) round($color->a * $coverage / 255);
        if ($alpha <= 0) {
            return;
        }

        if ($alpha === 255) {
            $this->pixels[$i] = chr($color->r);
            $this->pixels[$i + 1] = chr($color->g);
            $this->pixels[$i + 2] = chr($color->b);
            $this->pixels[$i + 3] = "\xFF";
            return;
        }

        $inverse = 255 - $alpha;
        $this->pixels[$i] = chr((int) round(($color->r * $alpha + ord($this->pixels[$i]) * $inverse) / 255));
        $this->pixels[$i + 1] = chr((int) round(($color->g * $alpha + ord($this->pixels[$i + 1]) * $inverse) / 255));
        $this->pixels[$i + 2] = chr((int) round(($color->b * $alpha + ord($this->pixels[$i + 2]) * $inverse) / 255));
        $this->pixels[$i + 3] = chr(min(255, $alpha + (int) round(ord($this->pixels[$i + 3]) * $inverse / 255)));
    }
}
