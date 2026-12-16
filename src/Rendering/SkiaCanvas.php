<?php
declare(strict_types=1);

namespace Drift\Rendering;

use Drift\Errors;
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
use function drift_skia_concat;
use function drift_skia_clear_source;
use function drift_skia_draw_glyphs;
use function drift_skia_draw_image;
use function drift_skia_draw_path;
use function drift_skia_draw_rect;
use function drift_skia_draw_shadow;
use function drift_skia_font_ready;
use function drift_skia_image_upload;
use function drift_skia_pop_clip;
use function drift_skia_pop_layer;
use function drift_skia_push_clip;
use function drift_skia_push_clip_path;
use function drift_skia_push_layer;
use function drift_skia_read_pixels;
use function drift_skia_restore;
use function drift_skia_save;
use function drift_skia_set_dash;
use function drift_skia_set_gradient;
use function drift_skia_translate;

/**
 * Skia 光栅画布（与 `RasterCanvas` 同命令流 / 变换 / 量化，差别只在谁写出像素）。
 * 没有可用的 Skia 句柄时（创建失败）所有绘制静默跳过：这一帧没画，不是应用该崩；
 * `isValid()` 会如实回答，供上层记 Diagnostic。
 * @api
 */
final class SkiaCanvas implements Canvas
{
    /** 0 = 创建失败（见类注释：静默跳过，不中止） */
    private int $handle = 0;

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

    /** 当前是否真挂着渐变/虚线源（只有挂了才发 clear_source，免得每次 draw 多一次桥调用） */
    private bool $sourceActive = false;

    /** 字体未就绪只报一次 —— 每帧报会把日志刷掉 */
    private bool $fontWarned = false;

    public function __construct(
        private readonly int $width,
        private readonly int $height,
        ?Color $background = null,
        ?Scale $scale = null,
    ) {
        $this->scale = $scale ?? Scale::identity();

        // 先落局部标量再传：三元分支里的属性读取会被推成 Variant，与 Int 形参不匹配。
        $bg = $background ?? Color::white();
        $argb = $bg->toArgb();

        $this->handle = drift_skia_canvas_create($width, $height, $argb);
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
     * 画布句柄 —— 只给壳侧直贴路径用（`drift_win_present_skia()`）：让壳直接读
     * Skia 表面贴屏，像素不进 PHP（否则每帧两次 swizzle + 4MB 跨界）。
     * 0 = 创建失败 ⇒ 调用方（`Win32Presenter` 直贴）回落到"这一帧不贴"，不是错误。
     * @api platform 只有 `src/Platform/Win32/Win32Presenter` 会读它
     */
    public function handle(): int
    {
        return $this->handle;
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

        $this->warnIfFontMissing();

        // 文本必须吃画布变换：父盒给的位置是靠 translate() 递下来的
        //   （与 RasterCanvas 同一条坑）。
        $originX = $x + $this->offsetX;
        $originY = $y + $this->offsetY;

        $paintArgb = $paint->color->toArgb();

        foreach ($paragraph->lines as $line) {
            $baselineLogical = $originY + $line->baseline;
            $pen = $originX + $line->offsetX;

            foreach ($line->runs as $run) {
                $count = \count($run->glyphs);
                if ($count === 0) {
                    continue;
                }

                // 每个 run 自己的颜色与字号（富文本）；`-1` = 用整段 Paint。
                //   单段路径恒 `-1` 且 style === 段落 style ⇒ 逐字节不变。
                $pixelSize = $this->scale->deviceLength((float) $run->style->size);
                $argb = $run->argb >= 0 ? $run->argb : $paintArgb;

                // ★ 数组攒 + implode，不能 `$data .= pack(...)`：二进制串在 AOT 下
                //   循环内累加拼接会写坏（同 `packPath()` 那条坑）⇒ 真机字全没、解释器全过。
                // ★ 与 `RasterCanvas::blendBitmap()` 同口径：字形原点量化到设备像素，
                //   字形的 offsetX/offsetY 在逻辑空间叠加后**一次**量化。
                $tp = SurfaceProfile::$on ? \hrtime(true) : 0;
                $parts = [];
                $penStart = $pen;
                foreach ($run->glyphs as $glyph) {
                    $parts[] = \pack(
                        'lff',
                        $glyph->codepoint,
                        round($this->scale->deviceX((float) ($pen + $glyph->offsetX))),
                        round($this->scale->deviceY((float) ($baselineLogical + $glyph->offsetY))),
                    );
                    $pen += $glyph->advance;
                }
                $data = \implode('', $parts);
                // 面积用 run 的步进宽 × 设备字号：字形盒高约等于字号，够量具分档
                $runArea = (int) \round($this->scale->deviceLength($pen - $penStart) * $pixelSize);
                // 打包是纯 PHP（每字一次 round+pack）⇒ 与跨界分开记：
                //   合在一起就分不清"该少画字"还是"该少跨界"。
                $this->opAdd('op:glyph-pack', $tp);

                $family = $run->face->familyName();
                $bold = $run->face->weight()->isBold();

                $t = SurfaceProfile::$on ? \hrtime(true) : 0;
                drift_skia_draw_glyphs(
                    $this->handle,
                    $family,
                    $bold,
                    $pixelSize,
                    $argb,
                    $data,
                    $count,
                );
                $this->opAdd('op:glyph', $t, $runArea);
            }
        }
    }


    /** Core 两 op + P3 渐变/虚线 + P4 Optional（PATH/IMAGE/SHADOW/LAYER）+ Extended CLIP_PATH。
     *  平铺叶子常量，不复用 ALL_MASK：AOT 对常量链会生成引用未声明临时量的坏代码。 */
    public function capabilities(): int
    {
        return CanvasCapabilities::CAP_ELLIPSE | CanvasCapabilities::CAP_LINE
            | CanvasCapabilities::CAP_GRADIENT | CanvasCapabilities::CAP_DASH
            | CanvasCapabilities::CAP_PATH | CanvasCapabilities::CAP_IMAGE
            | CanvasCapabilities::CAP_SHADOW | CanvasCapabilities::CAP_LAYER
            | CanvasCapabilities::CAP_CLIP_PATH | CanvasCapabilities::CAP_BACKDROP;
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
        if ($this->handle === 0) {
            return;
        }
        if ($path->isEmpty()) {
            return;
        }

        [$count, $verbs, $coords] = $this->packPath($path);
        $widthPx = $this->scale->deviceLength((float) $paint->strokeWidth);
        $argb = $paint->color->toArgb();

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
        // 先按身份问一次：命中就只过几何（几十字节），miss 才把像素过桥。
        //   同一 `ImageHandle` 跨帧复用，滚动列表里省掉的是每帧整幅重传 + 重拷贝。
        $drawn = drift_skia_draw_image(
            $this->handle,
            $image->id(),
            $sx, $sy, $sw, $sh,
            $device->left, $device->top, $device->width, $device->height,
            $hasSrc,
        );
        if (!$drawn) {
            drift_skia_image_upload($image->id(), $image->rgba(), $image->width, $image->height);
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
     * 字体未就绪时记一条 Diagnostic（只记一次）。
     * 必须可观测：字体加载失败的现象是"矩形全对、字全没了"，看起来像排版 bug。
     */
    private function warnIfFontMissing(): void
    {
        if ($this->fontWarned) {
            return;
        }
        $this->fontWarned = true;

        if (!drift_skia_font_ready()) {
            Errors::report(
                'Skia 后端找不到可用字体（包内 fonts/ 与系统字体都没命中）⇒ 文字不绘制；'
                . '要跨机确定性就随包附带 fonts/，否则检查系统字体是否可用',
                Errors::DIAGNOSTIC,
            );
        }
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
