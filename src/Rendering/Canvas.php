<?php
declare(strict_types=1);

namespace Drift\Rendering;

use Drift\Geometry\DamageRegion;
use Drift\Geometry\Matrix2D;
use Drift\Geometry\Rect;
use Drift\Text\Paragraph;

/**
 * 绘制目标。真机由 `RenderSurface::beginFrame()` 按后端交出（默认 `SkiaCanvas`）；
 * `RasterCanvas` 供测试与预览；`RecordingCanvas` 把命令录进 `DisplayList`，
 * 供 `LayerCache` 与离屏夹具回放。
 *
 * 坐标：父级绘制子盒前已 translate 到盒原点，`paint` 以 (0,0) 为盒左上角。
 * 单位：矩形与坐标是**逻辑坐标**（画布加偏移、乘 dpr、量化）；`$radius`、
 * `Paint::$strokeWidth`、虚线、阴影各长度、`$sigma`、字号是**逻辑长度**（画布只乘 dpr）。
 * 实现一律经 `Scale`（`deviceRect` / `deviceX` / `deviceY` / `deviceLength`）换算，
 * 后端之间只传设备单位。
 * 能力按 profile 登记在 `CanvasCapabilities`；`capabilities()` 返回能力表，调用方查一次即可。
 *
 * @api extension
 */
interface Canvas
{
    /**
     * 压入状态作用域，与 `restore()` 配对；帧末自证检查未配对的压栈。
     *
     * 块内的 `pushClip` / `pushLayer` 一律显式配 `popClip` / `popLayer`：
     * 两个后端回收未闭合状态的时机不同，显式配对才能同时通过两者的帧末自证。
     */
    public function save(): void;

    public function restore(): void;

    public function translate(float $dx, float $dy): void;

    /**
     * 追加仿射变换，语义同 Skia `concat`：`CTM' = CTM · matrix`，后调用的更内层。
     * 注意这与 `Matrix2D::then()` 的链式读法相反。
     *
     * 纯平移的矩阵走 `translate()`（各实现短路累加 PHP 侧偏移），只有真变换才切换
     * 坐标模式 —— 这是不破坏既有像素基线的前提。
     *
     * 必须与 `save()` / `restore()` 配对：真变换会切进设备坐标模式，
     * 只有配对的 `restore()` 能把 CTM 退回。
     */
    public function transform(Matrix2D $matrix): void;

    /**
     * 压入裁剪矩形（与当前裁剪求交）。不碰偏移。
     */
    public function pushClip(Rect $rect): void;

    /**
     * 压入矩形并集裁剪（与当前裁剪求交）。复用 `pushClip` 的裁剪栈，弹出仍用 `popClip()`。
     *
     * 整帧损伤只压栈不改裁剪；空区裁光一切。局部重绘按它一次裁剪重放整张命令流。
     */
    public function pushClipRegion(DamageRegion $region): void;

    public function popClip(): void;

    /** `$radius` 是逻辑长度；`$radius = 0` ⇒ 直角 */
    public function drawRect(Rect $rect, Paint $paint, float $radius = 0.0): void;

    /**
     * 画一个已排好的段落，原点为段落左上角。
     *
     * 命令里存 `Paragraph` 引用而非位图 ⇒ 字形在回放时才产生，录制代价与字形数无关。
     * 几何（`baseline` / 字形 `offsetX`）由排版给出，画布只施加、不重算，且必须在
     * 逻辑空间叠加后**一次**量化。
     */
    public function drawParagraph(Paragraph $paragraph, Paint $paint, float $x = 0.0, float $y = 0.0): void;

    /**
     * 能力表（op → exact / approximate / unsupported）。
     *
     * 录制画布返回**回放端**的能力，默认取 `soft-raster`，不是全量。
     */
    public function capabilities(): CapabilityTable;

    /** 内接椭圆，Core 层。 */
    public function drawEllipse(Rect $rect, Paint $paint): void;

    /**
     * 线段，Core 层。`Paint` 为 Fill 风格时抛 `E-OP-UNSUPPORTED` —— 线段没有内外圈。
     */
    public function drawLine(float $x1, float $y1, float $x2, float $y2, Paint $paint): void;

    /** 矢量路径，Extended 层。几何在逻辑空间，吃画布的 `translate()`。 */
    public function drawPath(Path $path, Paint $paint): void;

    /**
     * 图像：`$src` 子矩形画到 `$dst`，`$src` 为 null ⇒ 整幅缩放。
     * 缩放算法由后端决定（`RasterCanvas` 只有最近邻）。
     */
    public function drawImage(ImageHandle $image, ?Rect $src, Rect $dst): void;

    /** 阴影，Optional 层（当前仅 Skia 支持）。它是原语：字段层转调这里，不要另造半透明矩形。 */
    public function drawShadow(Shadow $shadow): void;

    /**
     * 绘制一个保留层（属性按当前值生效）。录制端记一条引用命令，真画布端直接展开回放。
     */
    public function drawLayer(Layer $layer): void;

    /**
     * 绘制一张已录好的命令流；语义等同 `$picture->replay($this)`。
     *
     * 有设备光栅缓存的画布可以按整张位图合成（内容未变、平移对齐设备像素网格时），
     * 这样动画帧只重合成不重光栅；缓存未命中或不宜缓存时退回逐条回放。
     */
    public function drawPicture(DisplayList $picture): void;

    /**
     * 压入合成层（`opacity` 0..1），与 `popLayer()` 配对。当前 offset / clip 照常生效。
     *
     * 未配对的层会让后续绘制整体变透且无人知晓；帧末自证会检查这个深度。
     */
    public function pushLayer(float $opacity): void;

    public function popLayer(): void;

    /**
     * 压入路径裁剪（与当前裁剪求交），Extended 层。复用 `pushClip` 的栈，弹出仍用 `popClip()`。
     */
    public function pushClipPath(Path $path): void;

    /**
     * 把**已经画上去的背景**在 `$rect` 内模糊（毛玻璃）。
     *
     * ① 只模糊背景：之后画的内容是清晰的，文字必须在调用**之后**画，否则一起糊掉
     *    （与 `pushLayer()` 的"整体变透"是两件事）。
     * ② 范围是 `$rect`，不是当前裁剪 —— 矩形外一个像素都不动。
     * ③ 一次性操作，无 pop、不进 `assertBalanced()` 深度计数。
     *
     * `$sigma <= 0` 或矩形退化 ⇒ 空操作。Raster 后端近似为"不模糊"，`CAP_BACKDROP` 仍置位。
     */
    public function blurBackdrop(float $sigma, Rect $rect): void;

    /** 帧末自证：未配对的状态压栈必须归零，否则会污染同一帧后续兄弟盒的绘制。 */
    public function assertFrameBalanced(): void;
}
