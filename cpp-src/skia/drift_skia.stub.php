<?php

/**
 * Drift 的 Skia 桥接 ABI。
 *
 * ★ 每个函数都是空体：TypePHP 读它拿签名生成 C++ 声明头，实现在
 *   `cpp-src/skia/drift_skia.cc`（加 `php_` 前缀）。改一边必须同步另一边 ——
 *   签名不一致是链接期静默失败；判据见 `tools/abi-check.php`。
 * ★ 句柄是不透明 int，`0` = 创建失败，后续调用对 `0` 静默忽略（这一帧没画，不是应用该崩）。
 * ★ 画布 / 资源表按**渲染上下文**分槽：每窗口（`CanvasSurface`）建一个上下文，
 *   上下文句柄与画布句柄互不混用；跨上下文的状态（字体面 / 阴影遮罩缓存）是共享
 *   纯函数缓存，桥内自带锁。
 * ★ 坐标一律物理像素：逻辑→物理只在 PHP 侧 `Scale::quantizeRect()` 做一次，本桥不再量化。
 *
 * 本桥只画不贴屏：画完由 `drift_skia_read_pixels()` 取回 RGBA，交 `drift_win_present()` 上屏。
 */

/**
 * 建一个渲染上下文（每窗口 / 每个 `CanvasSurface` 一份），返回上下文句柄；`0` = 失败。
 *
 * 画布槽位、表面复用缓存与路径 / 图像 / 层图资源表都归上下文，互不共享；销毁上下文
 * 会一并释放它名下的全部画布与资源（之后过期句柄静默忽略）。
 */
function drift_skia_context_create(): int {}

/** 释放上下文（连同名下画布与资源）。对 `0` / 未知句柄幂等。 */
function drift_skia_context_destroy(int $context): void {}

/**
 * 在上下文里建一张离屏光栅画布，返回画布句柄；`0` = 上下文无效或分配失败。
 *
 * `$backgroundRgba` 是 `Color::toArgb()` 的产物（`0xAARRGGBB`）——
 * **必须给**：Skia 的 bitmap 初值不确定，不清底色的话窗口会是黑的/花的，
 * 而布局与绘制完全正确 ⇒ 现象像"渲染没跑"（`RasterCanvas` 踩过同款）。
 */
function drift_skia_canvas_create(int $context, int $width, int $height, int $backgroundRgba): int {}

/** 释放画布。对 `0` 幂等；重复释放同一个句柄是**编程错误**（会命中已释放的槽位检查并忽略） */
function drift_skia_canvas_destroy(int $canvas): void {}

/**
 * 压入裁剪矩形（与当前裁剪求交，**物理像素**）。与 `popClip()` 必须配对。
 *
 * ★ 内部各做一次 save()/restore()：Skia 的裁剪是 save 状态的一部分。
 */
function drift_skia_push_clip(int $canvas, float $x, float $y, float $w, float $h): void {}

function drift_skia_pop_clip(int $canvas): void {}

/**
 * 压入矩形并集裁剪（**物理像素**，与当前裁剪求交）。与 `pop_clip()` 必须配对。
 *
 * `$rects` 为 `$count` 条 `[x0, y0, x1, y1]`（每条 4 个 little-endian int32，共 16 字节）。
 * `count = 0` ⇒ 空区域裁光一切（仍 save 一层，保证与 pop_clip 配对）。
 */
function drift_skia_push_clip_region(int $canvas, int $count, string $rects): void {}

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

/** 把矩形区域替换为底色（设备像素；局部帧清损伤区，不受当前裁剪影响）。 */
function drift_skia_clear_rect(int $canvas, float $x, float $y, float $w, float $h, int $rgba): void {}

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
 * P4 · 路径几何缓存：按 `$pathId` 建一份 `SkPath`（设备坐标）。预算与释放归设备资源表。
 * 打包格式同 `draw_path`；点数 <= 0 返回 false（调用方退回直画）。
 */
function drift_skia_store_path(int $context, int $pathId, int $count, string $verbs, string $coords): bool {}

/** P4 · 按缓存 id 画路径（不重建几何；渐变 / 虚线仍走画布级 source）。返回 false = id 不存在 */
function drift_skia_draw_stored_path(
    int $canvas,
    int $pathId,
    int $rgba,
    bool $stroke,
    float $strokeWidth,
): bool {}

/** P4 · 释放路径缓存条目（归 `$context`）。未知 id 幂等。 */
function drift_skia_release_path(int $context, int $pathId): void {}

/**
 * P4 · 上传一幅图像到身份缓存（`$id` 是 `ImageHandle` 的进程内自增号）。
 *
 * 同一 `$id` 只建一次 `SkImage`：`RasterFromPixmapCopy` 的整幅拷贝与
 * unpremul→premul 转换因此只发生一次，而不是每帧每图一次。
 * 像素不可变（`ImageHandle` 是只读的），所以 id 复用即内容复用。
 * 预算与淘汰归 PHP 设备资源表；释放走 `drift_skia_release_image()`。
 */
function drift_skia_image_upload(int $context, int $id, string $rgba, int $width, int $height): void {}

/** P4 · 释放图像缓存条目（归 `$context`；设备资源表逐出 / 关闭）。未知 id 幂等。 */
function drift_skia_release_image(int $context, int $imageId): void {}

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
 * 把一张离屏画布快照成设备侧层位图（保留 alpha），登记在 `$imageId` 下。
 *
 * 只给 `SkiaCanvas` 的光栅缓存用：缓存把命令流光栅到离屏画布后快照成 `SkImage`，
 * 之后每帧按设备像素 1:1 合成（`drift_skia_draw_layer_image`）；淘汰 / 设备释放时
 * `drift_skia_release_layer_image`。返回 `false` = 画布无效或快照失败（调用方退回逐条回放）。
 */
function drift_skia_canvas_snapshot_image(int $canvas, int $imageId): bool {}

/** 把层位图按设备像素 1:1 合成到画布 `($x, $y)` 处（source-over）。未知 id 静默跳过。 */
function drift_skia_draw_layer_image(int $canvas, int $imageId, float $x, float $y): void {}

/** 释放层位图（缓存淘汰 / 设备释放；归 `$context`）。未知 id 幂等。 */
function drift_skia_release_layer_image(int $context, int $imageId): void {}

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
 * 画**一段 run 的全部字形**：`$fontKey` 指到具体字体面（`ttf:<字体文件路径>`），
 * `$data` 是 `$count` 条 12 字节记录（交错布局）。
 *
 * 字形身份与几何都来自文本系统：`$fontKey` 定用哪份字体文件（按路径打开并缓存
 * `SkTypeface`），`$glyphId` 是该面内的字形号，笔位/基线由 `Paragraph` 给。
 * 本函数只施加给定字形与位置，**不选面、不回退、不做码位→字形映射**。
 *
 * ★ 记录布局与 `pack('lff', 字形号, 笔位, 基线)` 逐字节对应（int32 + 两个 float32，
 *   两端同机 ⇒ 机器字节序直接互通）。`$glyphId = 0`（缺字）跳过不画（不画 .notdef
 *   方框）。`$data` 短于 `$count × 12` 时整段不画并写 stderr（画半个 run 比不画更难查）。
 * ★ 无法解析 `$fontKey`（不是 `ttf:` 或文件打不开）⇒ 整段不画，同一键只写一次 stderr。
 * ★ 字号是**物理像素**（= 逻辑字号 × dpr）—— 字形光栅在设备分辨率上做（§8.2 坑 2）。
 */
function drift_skia_draw_glyphs(
    int $canvas,
    string $fontKey,
    float $fontSize,
    int $rgba,
    string $data,
    int $count,
): void {}

/**
 * 画一段**预打包**的 run：`$data` 是 `$count` 条 20 字节记录（`l` 字形号 + 两个 `d` 逻辑坐标）。
 *
 * 坐标相对段落原点（已含行对齐偏移与基线），桥按 `round((origin + rel) × dpr)` 取整后
 * 建 TextBlob —— 与 `draw_glyphs`（PHP 侧打包设备坐标）逐字节等价，只是把每字的
 * 取整与打包从每帧 PHP 循环挪到排版期一次 + 桥内解包。
 */
function drift_skia_draw_glyphs_packed(
    int $canvas,
    string $fontKey,
    float $fontSize,
    int $rgba,
    string $data,
    int $count,
    float $originX,
    float $originY,
    float $dpr,
): void {}

/**
 * 取回本帧像素：**逐像素 RGBA、自上而下、无行填充**（与 `RasterCanvas::toRgba()` 同格式）。
 *
 * ★ 与 `drift_win_present()` 的入参**逐字同格式**，所以取回之后直接转交即可 ——
 *   不需要在 PHP 侧再做一次 RGBA↔BGRA 换算（那是壳的私事，见 `drift_win32.cc`）。
 */
function drift_skia_read_pixels(int $canvas): string {}
