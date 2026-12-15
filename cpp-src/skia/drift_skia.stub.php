<?php

/**
 * Drift 的 Skia 桥接 ABI。
 *
 * ★ 每个函数都是空体：TypePHP 读它拿签名生成 C++ 声明头，实现在
 *   `cpp-src/skia/drift_skia.cc`（加 `php_` 前缀）。改一边必须同步另一边 ——
 *   签名不一致是链接期静默失败；判据见 `tools/abi-check.php`。
 * ★ 句柄是不透明 int，`0` = 创建失败，后续调用对 `0` 静默忽略（这一帧没画，不是应用该崩）。
 * ★ 坐标一律物理像素：逻辑→物理只在 PHP 侧 `Scale::quantizeRect()` 做一次，本桥不再量化。
 *
 * 本桥只画不贴屏：画完由 `drift_skia_read_pixels()` 取回 RGBA，交 `drift_win_present()` 上屏。
 */

/**
 * 建一张离屏光栅画布，返回句柄；`0` = 失败。
 *
 * `$backgroundRgba` 是 `Color::toArgb()` 的产物（`0xAARRGGBB`）——
 * **必须给**：Skia 的 bitmap 初值不确定，不清底色的话窗口会是黑的/花的，
 * 而布局与绘制完全正确 ⇒ 现象像"渲染没跑"（`RasterCanvas` 踩过同款）。
 */
function drift_skia_canvas_create(int $width, int $height, int $backgroundRgba): int {}

/** 释放画布。对 `0` 幂等；重复释放同一个句柄是**编程错误**（会命中已释放的槽位检查并忽略） */
function drift_skia_canvas_destroy(int $canvas): void {}

/**
 * 压入裁剪矩形（与当前裁剪求交，**物理像素**）。与 `popClip()` 必须配对。
 *
 * ★ 内部各做一次 save()/restore()：Skia 的裁剪是 save 状态的一部分。
 */
function drift_skia_push_clip(int $canvas, float $x, float $y, float $w, float $h): void {}

function drift_skia_pop_clip(int $canvas): void {}

/*
 * 变换分两段：纯平移走 PHP 侧 offset 快路，真仿射下推 Skia 的 CTM。
 * 文字必须吃 CTM，否则"卡片能转、卡片上的字不转"。
 * 切换点只有 `SkiaCanvas::enterDeviceMode()` 一处，两段不混用：混用就是
 * "先取整再变换"与"先变换再取整"的半个像素账。
 * save/restore 必须下推：CTM 是 Skia 保存栈的一部分，漏弹会让后续绘制带着上一个盒的旋转。
 */

/** 压入 Skia 保存栈（与 `drift_skia_restore` 配对）。只给 `SkiaCanvas` 的变换模式用 */
function drift_skia_save(int $canvas): void {}

function drift_skia_restore(int $canvas): void {}

/**
 * 追加平移（**物理像素**）。
 *
 * ★ 只在 `enterDeviceMode()` 里用一次：把 PHP 侧已累加的逻辑偏移换成设备偏移下推。
 *   常规平移不走这里（那是零成本快路）。
 */
function drift_skia_translate(int $canvas, float $dx, float $dy): void {}

/**
 * 追加仿射变换（`concat`：`CTM' = CTM · M`）。
 *
 * 参数是 2×3 矩阵 `[a b c d tx ty]`，语义 `x' = a·x + c·y + tx`、`y' = b·x + d·y + ty`。
 * ★ `tx/ty` 已是**物理像素**（PHP 侧乘过 dpr），其余四个无量纲。
 * ★ 不在这里做 save：撤销靠调用方配对的 `save` / `restore`。
 */
function drift_skia_concat(
    int $canvas,
    float $a,
    float $b,
    float $c,
    float $d,
    float $tx,
    float $ty,
): void {}

/**
 * 画一个轴对齐矩形（物理像素）。
 *
 * `$radius` 是圆角半径（`0` ⇒ 直角）；`$stroke` 为真 ⇒ 描边（`$strokeWidth` 生效），
 * 为假 ⇒ 填充。`$rgba` 是 `Color::toArgb()`（`0xAARRGGBB`，alpha 参与 source-over 混合）。
 */
function drift_skia_draw_rect(
    int $canvas,
    float $x,
    float $y,
    float $w,
    float $h,
    float $radius,
    int $rgba,
    bool $stroke,
    float $strokeWidth,
): void {}
/**
 * 椭圆（外接矩形内切）。PHP 侧负责逻辑→设备量化与偏移叠加（§6.1），
 * 桥收到的永远是设备坐标；strokeWidth 不乘 dpr，与 draw_rect 同口径。
 */
function drift_skia_draw_ellipse(
    int $canvas,
    float $x,
    float $y,
    float $w,
    float $h,
    int $rgba,
    bool $stroke,
    float $strokeWidth,
): void {}

/**
 * 线段（两端点，设备坐标）。只支持描边；宽度口径同 draw_rect。
 */
function drift_skia_draw_line(
    int $canvas,
    float $x1,
    float $y1,
    float $x2,
    float $y2,
    int $rgba,
    float $strokeWidth,
): void {}

/**
 * P3 · 把当前渐变源写入画布（线性 / 径向）。坐标已是**设备像素**
 * （PHP 侧按 `toDevice` 同变换把逻辑端点转设备，与 draw 函数收到的坐标一致）。
 * 最多 4 个色标：$c0..$c3 是 `Color::toArgb()`，$s0..$s3 是升序 [0,1] 位置；
 * $n 为实际色标数（>4 截断、<2 按 2 处理）。每笔 draw 之前设、之后 clear_source。
 */
function drift_skia_set_gradient(
    int $canvas,
    int $radial,
    float $x1, float $y1, float $x2, float $y2,
    int $n, int $c0, int $c1, int $c2, int $c3,
    float $s0, float $s1, float $s2, float $s3,
): void {}

/** P3 · 把当前虚线源写入画布（$on/$off/$phase 均为逻辑像素）。 */
function drift_skia_set_dash(int $canvas, float $on, float $off, float $phase): void {}

/** P3 · 清空画布当前源（每笔 draw 之后调用，避免源泄漏到下一笔）。 */
function drift_skia_clear_source(int $canvas): void {}

/**
 * P4 · 矢量路径填充 / 描边（设备像素）。`$count` 命令数；`$verbs` 每命令 1 字节
 * （MOVE=1 / LINE=2 / QUAD=3 / CLOSE=4 / CUBIC=5）；`$coords` 每命令 6 个
 * little-endian IEEE754 float（x1,y1,x2,y2,x3,y3）共 24 字节（短命令空槽补 0）
 * —— 与 x64 原生 float 同字节序。
 * 渐变 / 虚线走画布级 source（与 draw_rect 同纪律）。
 */
function drift_skia_draw_path(
    int $canvas,
    int $count,
    string $verbs,
    string $coords,
    int $rgba,
    bool $stroke,
    float $strokeWidth,
): int {}

/**
 * P4 · 上传一幅图像到身份缓存（`$id` 是 `ImageHandle` 的进程内自增号）。
 *
 * ★ 同一 `$id` 只建一次 `SkImage`：`RasterFromPixmapCopy` 的整幅拷贝与
 *   unpremul→premul 转换因此只发生一次，而不是每帧每图一次。
 * ★ 像素不可变（`ImageHandle` 是只读的），所以 id 复用即内容复用。
 * ★ 命中时不重复建；缓存有字节上限，按最近使用淘汰。
 */
function drift_skia_image_upload(int $id, string $rgba, int $width, int $height): void {}

/**
 * P4 · 按身份画图。`$sx,$sy,$sw,$sh` 源子矩形（仅 `$hasSrc` 为真时用）；
 * `$dx,$dy,$dw,$dh` 目标矩形（设备像素）。整幅缩放 / 子区缩放都在 C++ 侧消化。
 *
 * ★ 返回是否命中缓存：`false` ⇒ 调用方先 `drift_skia_image_upload()` 再重试
 *   （只有 miss 那一次才把像素过桥，命中时只传几何）。
 */
function drift_skia_draw_image(
    int $canvas,
    int $id,
    float $sx, float $sy, float $sw, float $sh,
    float $dx, float $dy, float $dw, float $dh,
    bool $hasSrc,
): bool {}

/**
 * P4 · 阴影（投影形状几何 + 偏移 + 模糊 + 浓度）。`$x,$y,$w,$h` 被投影矩形（设备像素）；
 * `$argb` 阴影色（alpha = 浓度）；`$radius` 被投影形状圆角；`$dx,$dy` 偏移；
 * `$blur` 模糊半径（0 ⇒ 硬边）。
 *
 * ★ `$blur > 0` 走**遮罩缓存**：模糊结果只是 `(w,h,radius,blur,argb)` 的函数，
 *   每帧重算一次完整高斯模糊纯属重复劳动（真机量到 8 次/帧 1.5ms，占 paint 段 33%）。
 *   缓存的是**已着色的 premul 图像**，绘制时就是一次 blit ⇒ 视觉等价：实测全窗
 *   最大通道差 1/255，只落在模糊尾巴上。
 * ★ 探针开关 `DRIFT_NO_SHADOW_CACHE=1` 退回不缓存的画法 —— 量前后对照要用
 *   **同一份二进制**，否则机器状态漂移会冒充优化收益。
 * ★ 离屏表面建不出来（尺寸/内存极端）时按老路画，不丢阴影。
 */
function drift_skia_draw_shadow(
    int $canvas,
    float $x, float $y, float $w, float $h,
    int $argb, float $radius, float $dx, float $dy, float $blur,
): void {}

/** P4 · 压入合成层（整体不透明度 0..1，设备像素无关）。与 `pop_layer()` 配对。 */
function drift_skia_push_layer(int $canvas, float $opacity): void {}

/** P4 · 弹出合成层（canvas->restore()）。 */
function drift_skia_pop_layer(int $canvas): void {}

/**
 * 模糊**背景**（毛玻璃底）：`(x,y,w,h)` 设备像素内的"已画内容"被模糊，之后画的
 * 一切保持清晰。一次性操作，无配对（不进栈深度计数）。
 * `$sigma <= 0` / 矩形退化 ⇒ 不做任何事。
 */
function drift_skia_blur_backdrop(
    int $canvas,
    float $sigma,
    float $x, float $y, float $w, float $h,
): void {}

/**
 * P4 · 压入路径裁剪（与当前裁剪求交，单设备像素）。复用裁剪栈，弹栈仍用 `pop_clip()`。
 * `$verbs`/`$coords` 打包格式同 `draw_path`。
 */
function drift_skia_push_clip_path(
    int $canvas,
    int $count,
    string $verbs,
    string $coords,
): void {}

/**
 * 画**一段 run 的全部字形**：`$data` 是 `$count` 条 12 字节记录（交错布局）。
 *
 * 几何仍全部来自 PHP（笔位、基线都是排版给的）—— 本函数只施加，不塑形。
 * 批量化换的是跨边界次数（N → 1）与 `SkFont`/`SkPaint` 的构造次数，不是分工。
 *
 * ★ 记录布局与 `pack('lff', 码位, 笔位, 基线)` 逐字节对应（int32 + 两个 float32，
 *   两端同机 ⇒ 机器字节序直接互通）。`$data` 短于 `$count × 12` 时整段不画并写
 *   stderr（画半个 run 比不画更难查，静默不画同样难查）。
 *
 * ★ `$family` 当前**未使用**（Drift 的确定性字体没有真实对应物，一律用目录字体），
 *   留着是为了 M4 的 `SkiaTextMetricsProvider` 落地时不用改 ABI。
 *   `$bold` 现在就用（选 Regular / Bold 字面）。
 *
 * ★ 字号是**物理像素**（= 逻辑字号 × dpr）—— 字形光栅在设备分辨率上做（§8.2 坑 2）。
 */
function drift_skia_draw_glyphs(
    int $canvas,
    string $family,
    bool $bold,
    float $fontSize,
    int $rgba,
    string $data,
    int $count,
): void {}

/**
 * 取回本帧像素：**逐像素 RGBA、自上而下、无行填充**（与 `RasterCanvas::toRgba()` 同格式）。
 *
 * ★ 与 `drift_win_present()` 的入参**逐字同格式**，所以取回之后直接转交即可 ——
 *   不需要在 PHP 侧再做一次 RGBA↔BGRA 换算（那是壳的私事，见 `drift_win32.cc`）。
 */
function drift_skia_read_pixels(int $canvas): string {}

/**
 * 目录字体是否已就绪（诊断用）。
 *
 * ★ 字体加载失败**不中止**（与 `Errors::installFatalBox` 同档：它是渲染能力问题，
 *   不是应用状态问题），但必须**可观测** —— 否则现象是"矩形都画对了、字全没了"，
 *   看起来像排版 bug。`SkiaCanvas` 在首次 `drawParagraph` 时问一次并记 Diagnostic。
 */
function drift_skia_font_ready(): bool {}
