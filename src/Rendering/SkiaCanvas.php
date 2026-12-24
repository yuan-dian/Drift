<?php
declare(strict_types=1);

namespace Drift\Rendering;

use Drift\Errors;
use Drift\Geometry\DamageRegion;
use Drift\Geometry\Matrix2D;
use Drift\Geometry\Rect;
use Drift\Geometry\Scale;
use Drift\Rendering\DashPattern;
use Drift\Rendering\Gradient;
use Drift\Rendering\ImageHandle;
use Drift\Rendering\Path;
use Drift\Rendering\Shadow;
use Drift\Text\Paragraph;

use function drift_skia_blur_backdrop;
use function drift_skia_canvas_create;
use function drift_skia_canvas_destroy;
use function drift_skia_canvas_snapshot_image;
use function drift_skia_clear_rect;
use function drift_skia_concat;
use function drift_skia_clear_source;
use function drift_skia_draw_glyphs;
use function drift_skia_draw_glyphs_packed;
use function drift_skia_draw_image;
use function drift_skia_draw_layer_image;
use function drift_skia_draw_path;
use function drift_skia_draw_rect;
use function drift_skia_draw_shadow;
use function drift_skia_draw_stored_path;
use function drift_skia_image_upload;
use function drift_skia_pop_clip;
use function drift_skia_pop_layer;
use function drift_skia_push_clip;
use function drift_skia_push_clip_path;
use function drift_skia_push_clip_region;
use function drift_skia_push_layer;
use function drift_skia_read_pixels;
use function drift_skia_restore;
use function drift_skia_save;
use function drift_skia_set_dash;
use function drift_skia_set_gradient;
use function drift_skia_store_path;
use function drift_skia_translate;

/**
 * Skia 光栅画布（与 `RasterCanvas` 同命令流 / 变换 / 量化，差别只在谁写出像素）。
 * 没有可用的 Skia 句柄时（创建失败）所有绘制静默跳过：这一帧没画，不是应用该崩；
 * `isValid()` 会如实回答，供上层记 Diagnostic。
 * @api
 */
final class SkiaCanvas implements SurfaceCanvas
{
    /** 0 = 创建失败（见类注释：静默跳过，不中止） */
    private int $handle = 0;

    /** 所属上下文句柄（0 = 上下文无效，绘制静默跳过） */
    private int $contextHandle = 0;

    /** 所属上下文：`rasterizeTile()` 的临时画布共用同一份 */
    private SkiaContext $context;

    /** 本画布自建的上下文（`dispose()` 时一并释放）；共享上下文（表面注入）为 null */
    private ?SkiaContext $ownedContext = null;

    private float $offsetX = 0.0;
    private float $offsetY = 0.0;

    /**
     * `true` ⇒ 已累加的偏移下推给了 Skia 的 CTM，`toDevice()` 不再加偏移。
     * 只有一个切换点（`enterDeviceMode()`），且只由 `transform()` 触发；
     * 两段之间不混用，否则"先变换再取整"与"先取整再变换"会差半个像素。
     */
    private bool $devMode = false;

    /** C++ 侧 SkCanvas 保存栈的镜像深度：变换锚点 / 裁剪 / 路径裁剪 / 合成层共用这一条栈 */
    private int $skiaDepth = 0;

    /** @var list<array{float, float, bool, int}> 状态栈：[offsetX, offsetY, devMode, 压栈时的 skiaDepth] */
    private array $stack = [];

    private readonly Scale $scale;

    private ?CapabilityTable $capabilityTable = null;

    /** 当前是否真挂着渐变/虚线源（只有挂了才发 clear_source，免得每次 draw 多一次桥调用） */
    private bool $sourceActive = false;

    /** 光栅缓存单张位图上限（设备像素）：超了直画，不占预算（4 MiB） */
    private const int TILE_MAX_PIXELS = 1048576;

    /** 桥侧图像 / 层位图 / 路径 id 分配器（进程内单调，不与 `ImageHandle` 的 id 混用） */
    private static int $nextResourceImage = 1;

    public function __construct(
        private readonly int $width,
        private readonly int $height,
        ?Color $background = null,
        ?Scale $scale = null,
        private readonly ?RasterCache $rasterCache = null,
        ?SkiaContext $context = null,
    ) {
        $this->scale = $scale ?? Scale::identity();

        // 上下文：由表面注入（同表面的画布与临时瓦片画布共用），或自建并在 dispose 释放。
        $ctx = $context;
        if ($ctx === null) {
            $ctx = SkiaContext::create();
            $this->ownedContext = $ctx;
        }
        $this->context = $ctx;
        $this->contextHandle = $ctx->handle();

        // 先落局部标量再传：三元分支里的属性读取会被推成 Variant，与 Int 形参不匹配。
        $bg = $background ?? Color::white();
        $argb = $bg->toArgb();

        $this->handle = $this->contextHandle !== 0
            ? drift_skia_canvas_create($this->contextHandle, $width, $height, $argb)
            : 0;
    }

    public function width(): int
    {
        return $this->width;
    }

    public function height(): int
    {
        return $this->height;
    }

    public function isValid(): bool
    {
        return $this->handle !== 0;
    }

    /**
     * 原生句柄：平台直贴用，像素不进 PHP；创建失败返回 null。
     * @api platform
     */
    public function nativeHandle(): ?int
    {
        return $this->handle !== 0 ? $this->handle : null;
    }

    public function clearRegion(Rect $rect, Color $color): void
    {
        if ($this->handle === 0) {
            return;
        }
        $device = $this->toDevice($rect);
        if ($device->width <= 0.0 || $device->height <= 0.0) {
            return;
        }
        drift_skia_clear_rect(
            $this->handle,
            $device->left,
            $device->top,
            $device->width,
            $device->height,
            $color->toArgb(),
        );
    }

    /** 原始 RGBA 字节流（行优先，每像素 4 字节）—— 与 `RasterCanvas::toRgba()` 同格式 */
    public function toRgba(): string
    {
        if ($this->handle === 0) {
            return '';
        }
        return drift_skia_read_pixels($this->handle);
    }

    /**
     * 释放底层 Skia 画布。幂等 —— 由 surface 在 `endFrame()` 里显式调用。
     * 不靠 `__destruct`：AOT 下对象析构时机不由框架决定，而 Skia 画布是
     * `new` 出来的原生资源，漏掉一次就是一张 w×h×4 的常驻内存（每帧一张）。
     * 显式释放是唯一能说清"什么时候还回去"的写法。
     */
    public function dispose(): void
    {
        if ($this->handle !== 0) {
            drift_skia_canvas_destroy($this->handle);
            $this->handle = 0;
        }
        // 画布已死，句柄一并归零：之后任何误用（store_path / image_upload / 临时瓦片）
        // 都不会再拿着旧上下文号去调桥（`0` 在桥侧是"无效上下文"，静默跳过）。
        $this->contextHandle = 0;
        $owned = $this->ownedContext;
        if ($owned !== null) {
            $this->ownedContext = null;
            $owned->dispose();
        }
    }

    public function save(): void
    {
        $this->stack[] = [$this->offsetX, $this->offsetY, $this->devMode, $this->skiaDepth];
    }

    public function restore(): void
    {
        $frame = array_pop($this->stack);
        if ($frame === null) {
            return;   // 多弹的 restore 静默忽略；漏弹由帧末自证兜底
        }

        // 先弹 Skia 的保存层再恢复 PHP 状态：`devMode` 是"CTM 里有没有东西"的
        //   镜像，顺序反了会出现"PHP 说没变换、Skia 还带着旋转"。
        // skiaDepth 记的是 save 时的栈深 ⇒ 这个 while 就是 Skia 的 restoreToCount：
        //   块内漏配对的裁剪 / 层在这里一并退回，不会漏给后续兄弟盒。
        if ($this->handle !== 0) {
            while ($this->skiaDepth > $frame[3]) {
                drift_skia_restore($this->handle);
                --$this->skiaDepth;
            }
        }

        $this->offsetX = $frame[0];
        $this->offsetY = $frame[1];
        $this->devMode = $frame[2];
    }

    /** 帧末自证：变换栈归零、Skia 保存栈回到基线、设备模式退出。 */
    public function assertFrameBalanced(): void
    {
        if ($this->stack !== [] || $this->skiaDepth !== 0 || $this->devMode) {
            Errors::report(sprintf(
                'SkiaCanvas 帧末状态未配平：变换栈 %d 层、Skia 保存栈 %d 层、设备模式 %s'
                . ' —— 未闭合的裁剪 / 层 / 变换会污染同一帧后续兄弟盒',
                count($this->stack),
                $this->skiaDepth,
                $this->devMode ? '未退出' : '已退出',
            ));
        }
    }

    public function translate(float $dx, float $dy): void
    {
        // ★ 设备模式下不能再累加 offset：offset 是"在 CTM 之后"的平移，
        //   而这里语义是 `CTM · T`（后调用的更内层）。累加 offset 会让
        //   `rotate(90); translate(10,0)` 变成 `R(p) + (10,0)`，正确答案是
        //   `R(p + (10,0))` —— 差一个旋转矩阵，画出来位置偏一大截。
        if ($this->devMode && $this->handle !== 0) {
            drift_skia_translate(
                $this->handle,
                $this->scale->deviceLength($dx),
                $this->scale->deviceLength($dy),
            );

            return;
        }

        $this->offsetX += $dx;
        $this->offsetY += $dy;
    }

    /**
     * 追加仿射变换 —— 下推给 Skia 的 CTM（`CTM' = CTM · m`）。
     * 纯平移且尚未进设备模式 ⇒ 并进 `$offsetX/Y`：那是老路，golden 逐字节不变。
     * 其它变换必须由 Skia 承担 —— 文字的字形位图在 C++ 侧，PHP 变不了。
     */
    public function transform(Matrix2D $matrix): void
    {
        // 读另一个对象的属性拿到的是 `php::Var` ⇒ `Float += Var` 编译期报 C2679；
        //   一律显式 `(float)` 落到局部再算（解释器与 phpunit 看不出，只有 AOT 会红）。
        $tx = (float) $matrix->tx;
        $ty = (float) $matrix->ty;

        if ($matrix->isTranslationOnly() && !$this->devMode) {
            $this->offsetX += $tx;
            $this->offsetY += $ty;

            return;
        }

        if ($this->handle === 0) {
            return;   // 画布无效 = 这一帧没画（与其余绘制方法同档）
        }

        $this->enterDeviceMode();

        drift_skia_concat(
            $this->handle,
            (float) $matrix->a,
            (float) $matrix->b,
            (float) $matrix->c,
            (float) $matrix->d,
            $this->scale->deviceLength($tx),
            $this->scale->deviceLength($ty),
        );
    }

    /**
     * 进入"设备坐标模式"：把已累加的逻辑偏移换成设备偏移下推，然后归零。
     * 压一层 Skia save 作为撤销锚点；`restore()` 按 `skiaDepth` 退回，
     * 不压的话"这个盒的旋转"会漏给后面所有兄弟。
     */
    private function enterDeviceMode(): void
    {
        if ($this->devMode) {
            return;
        }

        drift_skia_save($this->handle);
        ++$this->skiaDepth;

        if ($this->offsetX !== 0.0 || $this->offsetY !== 0.0) {
            drift_skia_translate(
                $this->handle,
                $this->scale->deviceLength($this->offsetX),
                $this->scale->deviceLength($this->offsetY),
            );
            $this->offsetX = 0.0;
            $this->offsetY = 0.0;
        }

        $this->devMode = true;
    }

    public function pushClip(Rect $rect): void
    {
        if ($this->handle === 0) {
            return;
        }
        $device = $this->toDevice($rect);
        $t = SurfaceProfile::$on ? \hrtime(true) : 0;
        drift_skia_push_clip(
            $this->handle,
            $device->left,
            $device->top,
            $device->width,
            $device->height,
        );
        $this->opAdd('op:clip', $t);
        ++$this->skiaDepth;
    }

    /**
     * 矩形并集裁剪：正常路径下推设备坐标 `SkRegion`；变换模式下 CTM 里的矩形并集
     * 无法用设备 region 表达，退化为外接框裁剪（保守，仍保持与 popClip 配对）。
     */
    public function pushClipRegion(DamageRegion $region): void
    {
        if ($this->handle === 0) {
            return;
        }
        $t = SurfaceProfile::$on ? \hrtime(true) : 0;
        if ($region->isFull()) {
            // 整帧只压栈保持配对：裁剪到整个画布（设备像素）
            drift_skia_push_clip($this->handle, 0.0, 0.0, (float) $this->width, (float) $this->height);
            $this->opAdd('op:clip', $t);
            ++$this->skiaDepth;

            return;
        }
        if ($this->devMode) {
            $bounds = null;
            foreach ($region->rects as $rect) {
                $d = $this->toDevice($rect);
                $bounds = $bounds === null ? $d : $bounds->union($d);
            }
            if ($bounds === null) {
                drift_skia_push_clip_region($this->handle, 0, '');
            } else {
                drift_skia_push_clip(
                    $this->handle,
                    $bounds->left,
                    $bounds->top,
                    $bounds->width,
                    $bounds->height,
                );
            }
            $this->opAdd('op:clip', $t);
            ++$this->skiaDepth;

            return;
        }

        $parts = [];
        $count = 0;
        foreach ($region->rects as $rect) {
            $d = $this->toDevice($rect);
            $x0 = (int) \round($d->left);
            $y0 = (int) \round($d->top);
            $x1 = (int) \round($d->right());
            $y1 = (int) \round($d->bottom());
            if ($x1 <= $x0 || $y1 <= $y0) {
                continue;
            }
            $parts[] = \pack('V4', $x0, $y0, $x1, $y1);
            ++$count;
        }
        drift_skia_push_clip_region($this->handle, $count, \implode('', $parts));
        $this->opAdd('op:clip', $t);
        ++$this->skiaDepth;
    }

    public function popClip(): void
    {
        if ($this->handle === 0) {
            return;
        }
        // 空 Path 的 pushClipPath 不下推，pop 必须跟着不下推：C++ 是单栈，多弹一次
        // 会把别人的保存层一起弹掉。
        if ($this->skiaDepth <= 0) {
            return;
        }
        $t = SurfaceProfile::$on ? \hrtime(true) : 0;
        drift_skia_pop_clip($this->handle);
        $this->opAdd('op:clip', $t);
        --$this->skiaDepth;
    }

    public function drawRect(Rect $rect, Paint $paint, float $radius = 0.0): void
    {
        if ($this->handle === 0) {
            return;
        }

        $device = $this->toDevice($rect);
        if ($device->width <= 0.0 || $device->height <= 0.0) {
            return;
        }

        $stroke = $paint->isStroke();
        $radiusPx = $this->scale->deviceLength($radius);
        $widthPx = $this->scale->deviceLength((float) $paint->strokeWidth);
        $argb = $paint->color->toArgb();

        $this->applyPaintSource($paint);
        $t = SurfaceProfile::$on ? \hrtime(true) : 0;
        drift_skia_draw_rect(
            $this->handle,
            $device->left,
            $device->top,
            $device->width,
            $device->height,
            $radiusPx,
            $argb,
            $stroke,
            $widthPx,
        );
        $this->opAdd('op:shape', $t, (int) \round($device->width * $device->height));
        $this->clearPaintSource();
    }

    /**
     * 段落绘制：整段 run 打包后**一次**交给 Skia（位置由 `Paragraph` 给，本类不重算）。
     * 与 `RasterCanvas::drawParagraph()` 逐行对齐：同样的偏移叠加、同样的
     * 设备像素取整、同样的"笔位 += advance"。
     */
    public function drawParagraph(Paragraph $paragraph, Paint $paint, float $x = 0.0, float $y = 0.0): void
    {
        if ($this->handle === 0 || $paint->color->a === 0) {
            return;
        }

        // 文本必须吃画布变换：父盒给的位置是靠 translate() 递下来的
        //   （与 RasterCanvas 同一条坑）。
        $originX = $x + $this->offsetX;
        $originY = $y + $this->offsetY;
        $dpr = (float) $this->scale->dpr;
        $paintArgb = $paint->color->toArgb();
        $packed = $paragraph->packedRuns();

        foreach ($paragraph->lines as $li => $line) {
            $linePacked = $packed[$li] ?? null;
            // 笔位是行级状态：同行多 run 共享累加（回退路径也要同口径）
            $baselineLogical = $originY + $line->baseline;
            $pen = $originX + $line->offsetX;

            foreach ($line->runs as $ri => $run) {
                $count = \count($run->glyphs);
                if ($count === 0) {
                    continue;
                }

                // 每个 run 自己的颜色与字号（富文本）；`-1` = 用整段 Paint。
                $pixelSize = $this->scale->deviceLength((float) $run->style->size);
                $argb = $run->argb >= 0 ? $run->argb : $paintArgb;
                $fontKey = $run->face->fontKey();
                $data = $linePacked !== null ? ($linePacked[$ri] ?? null) : null;

                // 排版期预打包（逻辑坐标）⇒ 桥里按 (origin + rel) × dpr 取整建 blob
                if (\is_string($data) && \strlen($data) === $count * 20) {
                    $t = SurfaceProfile::$on ? \hrtime(true) : 0;
                    drift_skia_draw_glyphs_packed(
                        $this->handle,
                        $fontKey,
                        $pixelSize,
                        $argb,
                        $data,
                        $count,
                        $originX,
                        $originY,
                        $dpr,
                    );
                    $runArea = (int) \round($this->scale->deviceLength((float) $run->width) * $pixelSize);
                    $this->opAdd('op:glyph', $t, $runArea);
                    continue;
                }

                // 回退：没有预打包（外部伪造 packed / 旧构造）⇒ 现打包。
                // ★ 数组攒 + implode，不能 `$data .= pack(...)`：二进制串在 AOT 下
                //   循环内累加拼接会写坏（同 `packPath()` 那条坑）⇒ 真机字全没、解释器全过。
                $tp = SurfaceProfile::$on ? \hrtime(true) : 0;
                $parts = [];
                $penStart = $pen;
                foreach ($run->glyphs as $glyph) {
                    $parts[] = \pack(
                        'lff',
                        $glyph->glyphId,
                        round($this->scale->deviceX((float) ($pen + $glyph->offsetX))),
                        round($this->scale->deviceY((float) ($baselineLogical + $glyph->offsetY))),
                    );
                    $pen += $glyph->advance;
                }
                $data = \implode('', $parts);
                $runArea = (int) \round($this->scale->deviceLength($pen - $penStart) * $pixelSize);
                $this->opAdd('op:glyph-pack', $tp);

                $t = SurfaceProfile::$on ? \hrtime(true) : 0;
                drift_skia_draw_glyphs(
                    $this->handle,
                    $fontKey,
                    $pixelSize,
                    $argb,
                    $data,
                    $count,
                );
                $this->opAdd('op:glyph', $t, $runArea);
            }
        }
    }


    public function capabilities(): CapabilityTable
    {
        return $this->capabilityTable
            ??= CanvasCapabilities::forProfile(CanvasCapabilities::PROFILE_SKIA_CPU);
    }

    /**
     * 椭圆：`draw_rect` 的同族调用（桥收到设备坐标）。Skia 的 `drawOval` 描边居中 ——
     * 与 `RasterCanvas::drawEllipse` 的"外扩半宽减内收半宽"同口径。
     */
    public function drawEllipse(Rect $rect, Paint $paint): void
    {
        if ($this->handle === 0) {
            return;
        }
        $device = $this->toDevice($rect);
        if ($device->width <= 0.0 || $device->height <= 0.0) {
            return;
        }

        $stroke = $paint->isStroke();
        $widthPx = $this->scale->deviceLength((float) $paint->strokeWidth);
        $argb = $paint->color->toArgb();

        $this->applyPaintSource($paint);
        $t = SurfaceProfile::$on ? \hrtime(true) : 0;
        drift_skia_draw_ellipse(
            $this->handle,
            $device->left,
            $device->top,
            $device->width,
            $device->height,
            $argb,
            $stroke,
            $widthPx,
        );
        // 外接框近似：椭圆实际是 π/4 倍，量具要的是量级不是精确面积
        $this->opAdd('op:shape', $t, (int) \round($device->width * $device->height));
        $this->clearPaintSource();
    }

    /** 线段：端点叠加当前偏移后一次量化（`drawParagraph` 笔位同口径）。只支持描边（桥只发 stroke）。 */
    public function drawLine(float $x1, float $y1, float $x2, float $y2, Paint $paint): void
    {
        if ($this->handle === 0) {
            return;
        }
        CanvasCapabilities::assertStrokePaint($paint, 'drawLine');

        $widthPx = $this->scale->deviceLength((float) $paint->strokeWidth);
        $this->applyPaintSource($paint);
        $t = SurfaceProfile::$on ? \hrtime(true) : 0;
        drift_skia_draw_line(
            $this->handle,
            round($this->scale->deviceX($x1, $this->offsetX)),
            round($this->scale->deviceY($y1, $this->offsetY)),
            round($this->scale->deviceX($x2, $this->offsetX)),
            round($this->scale->deviceY($y2, $this->offsetY)),
            $paint->color->toArgb(),
            $widthPx,
        );
        $lengthPx = $this->scale->deviceLength(\hypot($x2 - $x1, $y2 - $y1));
        $this->opAdd('op:line', $t, (int) \round($lengthPx * $widthPx));
        $this->clearPaintSource();
    }

    /**
     * 矢量路径填充 / 描边（P4 · Optional）。几何在 `packPath()` 里叠加当前偏移并
     * 乘 dpr（与 `drawLine` / `toDevice()` 同一变换口径）；渐变 / 虚线走画布级
     * source（与 `draw_rect` 同纪律）。
     * 这里没有画布级 translate：`translate()` 只改 PHP 侧 `offsetX/offsetY`，
     * "几何走画布的 translate()" 的注释写，路径就落在画布原点 ⇒ 被自绘盒裁掉
     * ⇒ 真机完全无墨（阴影/层/图像都正常，因为它们各自加了偏移）。
     */
    public function drawPath(Path $path, Paint $paint): void
    {
        if ($this->handle === 0 || $path->isEmpty()) {
            return;
        }

        $widthPx = $this->scale->deviceLength((float) $paint->strokeWidth);
        $argb = $paint->color->toArgb();
        $cache = $this->rasterCache;
        if ($cache === null) {
            [$count, $verbs, $coords] = $this->packPath($path);
            $this->drawSkiaPathBytes($count, $verbs, $coords, $argb, $paint, $widthPx);

            return;
        }

        $key = $path->signature() . '@' . $this->offsetX . ',' . $this->offsetY . '@' . (string) $this->scale->dpr;
        $resource = $cache->findPathResource($key);
        if ($resource !== null) {
            $this->drawSkiaStoredPath($resource, $argb, $paint, $widthPx);

            return;
        }

        [$count, $verbs, $coords] = $this->packPath($path);
        $pathId = self::$nextResourceImage++;
        if (!drift_skia_store_path($this->contextHandle, $pathId, $count, $verbs, $coords)) {
            $this->drawSkiaPathBytes($count, $verbs, $coords, $argb, $paint, $widthPx);

            return;
        }
        $resource = new PathResource($this->contextHandle, $pathId, 64 + $count * 96);
        $stored = $cache->storePathResource($key, $resource);
        $this->drawSkiaStoredPath($resource, $argb, $paint, $widthPx);
        if (!$stored) {
            $resource->release();
        }
    }

    private function drawSkiaPathBytes(
        int $count,
        string $verbs,
        string $coords,
        int $argb,
        Paint $paint,
        float $widthPx,
    ): void {
        $this->applyPaintSource($paint);
        $t = SurfaceProfile::$on ? \hrtime(true) : 0;
        drift_skia_draw_path(
            $this->handle,
            $count,
            $verbs,
            $coords,
            $argb,
            $paint->isStroke(),
            $widthPx,
        );
        $this->opAdd('op:path', $t);
        $this->clearPaintSource();
    }

    private function drawSkiaStoredPath(PathResource $resource, int $argb, Paint $paint, float $widthPx): void
    {
        $this->applyPaintSource($paint);
        $t = SurfaceProfile::$on ? \hrtime(true) : 0;
        drift_skia_draw_stored_path(
            $this->handle,
            $resource->pathId,
            $argb,
            $paint->isStroke(),
            $widthPx,
        );
        $this->opAdd('op:path', $t);
        $this->clearPaintSource();
    }

    /**
     * 图像（P4 · Optional）。`$dst` 逻辑矩形走 `toDevice()`；`$src` 是图像自身像素
     * 空间的子矩形，不与画布变换叠加 —— 只缩放进 `$dst`，缩放由 C++ 侧消化。
     */
    public function drawImage(ImageHandle $image, ?Rect $src, Rect $dst): void
    {
        if ($this->handle === 0) {
            return;
        }
        if ($image->isEmpty()) {
            return;
        }

        $device = $this->toDevice($dst);
        $hasSrc = $src !== null;
        if ($hasSrc) {
            $sx = $src->left;
            $sy = $src->top;
            $sw = $src->width;
            $sh = $src->height;
        } else {
            $sx = $sy = $sw = $sh = 0.0;
        }

        $t = SurfaceProfile::$on ? \hrtime(true) : 0;
        $cache = $this->rasterCache;
        if ($cache !== null) {
            $key = (string) $image->id();
            $resource = $cache->findImageResource($key);
            $stored = true;
            if ($resource === null) {
                $imageId = self::$nextResourceImage++;
                drift_skia_image_upload($this->contextHandle, $imageId, $image->rgba(), $image->width, $image->height);
                $resource = new ImageResource($this->contextHandle, $imageId, $image->width, $image->height);
                $stored = $cache->storeImageResource($key, $resource);
            }
            drift_skia_draw_image(
                $this->handle,
                $resource->imageId,
                $sx, $sy, $sw, $sh,
                $device->left, $device->top, $device->width, $device->height,
                $hasSrc,
            );
            if (!$stored) {
                $resource->release();
            }
            $this->opAdd('op:image', $t, (int) \round($device->width * $device->height));

            return;
        }

        // 无设备资源表（测试 / 独立画布）：沿用身份探测，命中只过几何。
        $drawn = drift_skia_draw_image(
            $this->handle,
            $image->id(),
            $sx, $sy, $sw, $sh,
            $device->left, $device->top, $device->width, $device->height,
            $hasSrc,
        );
        if (!$drawn) {
            drift_skia_image_upload($this->contextHandle, $image->id(), $image->rgba(), $image->width, $image->height);
            drift_skia_draw_image(
                $this->handle,
                $image->id(),
                $sx, $sy, $sw, $sh,
                $device->left, $device->top, $device->width, $device->height,
                $hasSrc,
            );
        }
        $this->opAdd('op:image', $t, (int) \round($device->width * $device->height));
    }

    /**
     * 阴影（P4 · Optional）。被投影矩形走 `toDevice()`；偏移 / 圆角 / 模糊是长度量。
     */
    public function drawShadow(Shadow $shadow): void
    {
        if ($this->handle === 0) {
            return;
        }
        $device = $this->toDevice($shadow->rect);

        $t = SurfaceProfile::$on ? \hrtime(true) : 0;
        drift_skia_draw_shadow(
            $this->handle,
            $device->left, $device->top, $device->width, $device->height,
            $shadow->color->toArgb(),
            $this->scale->deviceLength((float) $shadow->cornerRadius),
            $this->scale->deviceLength((float) $shadow->dx),
            $this->scale->deviceLength((float) $shadow->dy),
            $this->scale->deviceLength((float) $shadow->blur),
        );
        $this->opAdd('op:shadow', $t, (int) \round($device->width * $device->height));
    }

    /** 绘制保留层：直接展开回放（属性读当前值） */
    public function drawLayer(Layer $layer): void
    {
        $layer->replay($this);
    }

    /**
     * 绘制一张命令流：设备光栅缓存命中 ⇒ 桥侧层位图按设备像素合成（不重放命令）；
     * 未命中 / 不宜缓存 / 设备模式（CTM 里已有变换）⇒ 逐条回放。
     *
     * ★ 与 `RasterCanvas::drawPicture()` 同口径：位图按零偏移设备网格光栅，
     *   平移吸附到设备像素；首次只登记不缓存（一次性内容不白做光栅）。
     */
    public function drawPicture(DisplayList $picture): void
    {
        $cache = $this->rasterCache;
        if ($this->handle === 0 || $cache === null || $this->devMode || $picture->count() === 0) {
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
            $tile = $this->rasterizeTile($picture, $dx0, $dy0, $dw, $dh);
            if ($tile === null) {
                $this->replayPicture($picture, 0.0, 0.0);

                return;
            }
            if (!$cache->store($key, $tile)) {
                // 预算拒绝：保留本次画面，释放桥侧位图避免泄漏。
                $px = $dx0 + (int) \round($this->offsetX * $dpr);
                $py = $dy0 + (int) \round($this->offsetY * $dpr);
                drift_skia_draw_layer_image($this->handle, $tile->image, (float) $px, (float) $py);
                $tile->release();

                return;
            }
        }

        $px = $dx0 + (int) \round($this->offsetX * $dpr);
        $py = $dy0 + (int) \round($this->offsetY * $dpr);
        $t = SurfaceProfile::$on ? \hrtime(true) : 0;
        drift_skia_draw_layer_image($this->handle, $tile->image, (float) $px, (float) $py);
        $this->opAdd('op:layer', $t);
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
     * 把命令流光栅成离屏 Skia 位图并快照成桥侧层位图（保留 alpha）。
     * 位图原点 = 零偏移设备网格上的 `(dx0, dy0)`，回放偏移是 `(-dx0/dpr, -dy0/dpr)`。
     */
    private function rasterizeTile(DisplayList $picture, int $dx0, int $dy0, int $dw, int $dh): ?RasterTile
    {
        $dpr = (float) $this->scale->dpr;
        $tile = new self($dw, $dh, new Color(0, 0, 0, 0), $this->scale, $this->rasterCache, $this->context);
        $handle = $tile->nativeHandle();
        if ($handle === null) {
            return null;
        }
        $tile->translate(-(float) $dx0 / $dpr, -(float) $dy0 / $dpr);
        $picture->replay($tile);
        $tile->assertFrameBalanced();
        $imageId = self::$nextResourceImage++;
        $ok = drift_skia_canvas_snapshot_image($handle, $imageId);
        $tile->dispose();
        if (!$ok) {
            return null;
        }

        return new RasterTile($dw, $dh, false, '', $imageId, $this->contextHandle);
    }

    /** 压入合成层（P4 · Optional）；不透明度无量纲，不与变换叠加 */
    public function pushLayer(float $opacity): void
    {
        if ($this->handle === 0) {
            return;
        }
        $t = SurfaceProfile::$on ? \hrtime(true) : 0;
        drift_skia_push_layer($this->handle, $opacity);
        $this->opAdd('op:layer', $t);
        ++$this->skiaDepth;
    }

    /** 弹出合成层（P4 · Optional）—— 层内的绘制到这里才真正合成，成本记在这里 */
    public function popLayer(): void
    {
        if ($this->handle === 0) {
            return;
        }
        if ($this->skiaDepth <= 0) {
            return;
        }
        $t = SurfaceProfile::$on ? \hrtime(true) : 0;
        drift_skia_pop_layer($this->handle);
        $this->opAdd('op:layer', $t);
        --$this->skiaDepth;
    }

    /**
     * 模糊背景（毛玻璃底，Extended）。`sigma` 是逻辑长度（`deviceLength()`）；
     * 坐标走 `toDevice()` —— 与 `pushClip()` 同一条换算，否则边界会差一个亚像素。
     */
    public function blurBackdrop(float $sigma, Rect $rect): void
    {
        if ($this->handle === 0 || $sigma <= 0.0) {
            return;
        }

        $device = $this->toDevice($rect);
        if ($device->width <= 0.0 || $device->height <= 0.0) {
            return;
        }

        $t = SurfaceProfile::$on ? \hrtime(true) : 0;
        drift_skia_blur_backdrop(
            $this->handle,
            $this->scale->deviceLength($sigma),
            $device->left,
            $device->top,
            $device->width,
            $device->height,
        );
        $this->opAdd('op:backdrop', $t);
    }

    /**
     * 压入路径裁剪（P4 · Extended）。复用裁剪栈（弹栈仍用 `popClip()`）；几何与
     * `drawPath` 同一条打包路径（偏移 + dpr 在 `packPath()` 里一次施加）。
     */
    public function pushClipPath(Path $path): void
    {
        if ($this->handle === 0) {
            return;
        }
        if ($path->isEmpty()) {
            return;
        }
        [$count, $verbs, $coords] = $this->packPath($path);
        $t = SurfaceProfile::$on ? \hrtime(true) : 0;
        drift_skia_push_clip_path($this->handle, $count, $verbs, $coords);
        $this->opAdd('op:clip', $t);
        ++$this->skiaDepth;
    }

    /**
     * P4 · 把 Path 的扁平命令表打包成过桥字节流（与 `drift_skia.stub.php` 约定一致）：
     * `verbs` 每命令 1 字节（MOVE/LINE/QUAD/CLOSE/CUBIC），`coords` 每命令 6 个
     * little-endian IEEE754 float（x1,y1,x2,y2,x3,y3，24 字节）—— 固定步长，
     * 短命令空槽补 0；桥 ABI 只认标量 + string，不引数组。
     * ★ 坐标在这里一次施加 `(逻辑 + 偏移) × dpr` 再量化 —— 与 `drawLine` 同口径。
     *   漏了这一步路径会落在画布原点（被盒裁掉 ⇒ 无墨），不是"位置偏一点"。
     * ★ 必须"数组攒 + implode"，不能 `$verbs .= …`：这两串是二进制（含 \0 与
     *   高位字节），AOT 下循环内累加拼接会写坏多字节串 ⇒ C++ 读到乱码 verb ⇒
     *   路径为空 ⇒ 真机完全无墨而解释器（smoke）全过。
     */
    private function packPath(Path $path): array
    {
        $cmds = $path->commands();
        $ox = $this->offsetX;
        $oy = $this->offsetY;
        $verbParts = [];
        $coordParts = [];
        foreach ($cmds as $c) {
            $verb = (int) $c[0];
            $verbParts[] = \chr($verb);
            // 坐标一律走 `Scale::deviceX/Y()`（唯一的"加偏移再乘 dpr"）；
            //   `(float)` 是 AOT 纪律：数组元素是 `Var`，直接喂标量形参会 C2664。
            if ($verb === Path::CMD_QUAD) {
                $coordParts[] = \pack(
                    'f6',
                    round($this->scale->deviceX((float) $c[1], $ox)),
                    round($this->scale->deviceY((float) $c[2], $oy)),
                    round($this->scale->deviceX((float) $c[3], $ox)),
                    round($this->scale->deviceY((float) $c[4], $oy)),
                    0.0,
                    0.0,
                );
            } elseif ($verb === Path::CMD_CUBIC) {
                $coordParts[] = \pack(
                    'f6',
                    round($this->scale->deviceX((float) $c[1], $ox)),
                    round($this->scale->deviceY((float) $c[2], $oy)),
                    round($this->scale->deviceX((float) $c[3], $ox)),
                    round($this->scale->deviceY((float) $c[4], $oy)),
                    round($this->scale->deviceX((float) $c[5], $ox)),
                    round($this->scale->deviceY((float) $c[6], $oy)),
                );
            } elseif ($verb === Path::CMD_MOVE || $verb === Path::CMD_LINE) {
                $coordParts[] = \pack(
                    'f6',
                    round($this->scale->deviceX((float) $c[1], $ox)),
                    round($this->scale->deviceY((float) $c[2], $oy)),
                    0.0,
                    0.0,
                    0.0,
                    0.0,
                );
            } else {
                // CLOSE 不带参数（六槽留 0，与 `Path` 的命令表格式一致）
                $coordParts[] = \pack('f6', 0.0, 0.0, 0.0, 0.0, 0.0, 0.0);
            }
        }
        return [\count($cmds), \implode('', $verbParts), \implode('', $coordParts)];
    }

    /**
     * P3 · 把当前 Paint 的渐变/虚线源写到 Skia 画布（设备坐标），供紧接着的 draw 调用消费。
     * 渐变端点/圆心是逻辑坐标（与形状同空间），转设备空间 = (logical + offset) × dpr
     * （与 `toDevice()` 同一变换）；径向半径 x2 是长度量 ⇒ 只缩放不平移。
     */
    private function applyPaintSource(Paint $paint): void
    {
        $g = $paint->gradient;
        if ($g !== null) {
            // 端点/圆心是逻辑坐标 ⇒ 走 `Scale::deviceX/Y()`（与 `toDevice()` 同一变换，
            //   不取整：渐变要连续）。径向半径 x2 是长度量。
            if ($g->isRadial()) {
                $gx1 = $this->scale->deviceX((float) $g->x1, $this->offsetX);
                $gy1 = $this->scale->deviceY((float) $g->y1, $this->offsetY);
                $gx2 = $this->scale->deviceLength((float) $g->x2);
                $gy2 = 0.0;
            } else {
                $gx1 = $this->scale->deviceX((float) $g->x1, $this->offsetX);
                $gy1 = $this->scale->deviceY((float) $g->y1, $this->offsetY);
                $gx2 = $this->scale->deviceX((float) $g->x2, $this->offsetX);
                $gy2 = $this->scale->deviceY((float) $g->y2, $this->offsetY);
            }
            [$n, $colors, $stops] = $this->packGradient($g);
            drift_skia_set_gradient(
                $this->handle,
                $g->isRadial() ? 1 : 0,
                $gx1, $gy1, $gx2, $gy2,
                $n, $colors[0], $colors[1], $colors[2], $colors[3],
                $stops[0], $stops[1], $stops[2], $stops[3],
            );
            $this->sourceActive = true;
        }
        $dash = $paint->dash;
        if ($dash !== null) {
            // DashPattern 是逻辑长度（RasterCanvas::drawLine 那边把弧长换算回逻辑单位再取模）；
            //   桥收到的是设备空间。
            drift_skia_set_dash(
                $this->handle,
                $this->scale->deviceLength((float) $dash->on),
                $this->scale->deviceLength((float) $dash->off),
                $this->scale->deviceLength((float) $dash->phase),
            );
            $this->sourceActive = true;
        }
    }

    /** 渐变打包成桥要的 4 色标 / 4 位置（空位置按均匀分布补，长度量升序） */
    private function packGradient(Gradient $g): array
    {
        $src = $g->colors;
        $srcStops = $g->stops;
        $n = count($src);
        $colors = [0, 0, 0, 0];
        $stops = [0.0, 0.0, 0.0, 0.0];
        for ($i = 0; $i < 4; $i++) {
            // 补位槽一律 clamp 到最后一个真实色标：直接按 i/(n-1) 算会在 n<4 时
            //   补出 2.0、3.0 越界位置（Skia 色标位置必须落在 0..1，越界会静默错色）。
            $k = min($i, $n - 1);
            $colors[$i] = $src[$k]->toArgb();
            $stops[$i] = $srcStops === [] ? ($n > 1 ? (float) ($k / ($n - 1)) : 0.0) : $srcStops[$k];
        }
        return [$n, $colors, $stops];
    }

    private function clearPaintSource(): void
    {
        if (!$this->sourceActive) {
            return;
        }
        drift_skia_clear_source($this->handle);
        $this->sourceActive = false;
    }

    /**
     * 绘制原语的分类计时（只服务 M4 的 paint 内部拆分）。
     *
     * 口径统一：`op:*` = **跨界调用 + C++ 侧光栅**那一小段，PHP 侧的准备
     * （取整、打包、遍历盒树）留在 paint 段的残差里。唯一的例外是
     * `op:glyph-pack`（纯 PHP，单独记才能分清"该少画字"和"该少跨界"）。
     *
     * ★ 记进 `SurfaceProfile::$ops` 而不是 `$ns`：op 的时间在 `paint` 段**内部**，
     *   混进段账会让调试链的「段外」被算成负数（见 `SurfaceProfile::$ops`）。
     * ★ 不用 `SurfaceProfile::time()`：那要包一个闭包，生产路径上每个 op 都分配一个
     *   Closure 对象 —— `$on` 为 false 也省不掉分配。这里内联「取时钟 → 调桥 → 记账」，
     *   关着的时候只有一次静态 bool 读。
     * ★ 段名用 `op:` 前缀：不进 `FrameStage` 表（那张表管帧循环顺序，op 没有顺序约束）。
     */
    private function opAdd(string $stage, int $t0, int $area = 0): void
    {
        if ($t0 !== 0) {
            SurfaceProfile::addOp($stage, \hrtime(true) - $t0, $area);
        }
    }

    /** 逻辑 → 设备（唯一的量化点） */
    private function toDevice(Rect $rect): Rect
    {
        if ($this->devMode) {
            // 偏移已在 CTM 里 ⇒ 只做 dpr 换算（仍是唯一的量化点，不引入第二套口径）
            return $this->scale->quantizeRect($rect);
        }

        return $this->scale->deviceRect($rect, $this->offsetX, $this->offsetY);
    }
}
