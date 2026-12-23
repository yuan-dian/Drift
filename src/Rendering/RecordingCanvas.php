<?php
declare(strict_types=1);

namespace Drift\Rendering;

use Drift\Errors;
use Drift\Geometry\DamageRegion;
use Drift\Geometry\Matrix2D;
use Drift\Geometry\Rect;
use Drift\Text\Paragraph;

/**
 * 录制画布：把绘制命令写进 `DisplayList`，交给调用方的画布回放。
 *
 * ★ 偏移在录制期折叠：`save/translate/restore` 只维护本地偏移，绘制 op 的坐标直接带偏移。
 *   盒级平移（每个子盒一次 save+translate+restore）于是不再产生命令；只有路径 / 阴影 /
 *   层 / 非平移矩阵这类无法用坐标平移表达的命令，才把当前偏移落地成 `OP_TRANSLATE`。
 * ★ 落地时必须保证回放端能还原：补录 `OP_SAVE` 并在对应 `restore()` 补 `OP_RESTORE`。
 *
 * @api
 */
final class RecordingCanvas implements Canvas
{
    private readonly DisplayList $list;

    /** 对外声称的能力表；默认取回放端（soft-raster），见构造器 */
    private readonly CapabilityTable $capabilities;

    /** 尚未落地的偏移（逻辑坐标）：绘制 op 直接加到坐标上 */
    private float $offsetX = 0.0;

    private float $offsetY = 0.0;

    /** @var list<array{float, float, bool}> 每帧 [保存的 offsetX, offsetY, 是否已补录 OP_SAVE] */
    private array $stack = [];

    public function __construct(
        DisplayList $list,
        ?CapabilityTable $capabilities = null,
        private readonly bool $flattenLists = false,
    ) {
        $this->list = $list;
        // 默认 = 离屏回放端（soft-raster）。全录会让 Optional op（drawShadow）
        // 在回放时 unsupportedOp 响亮失败。
        // ★ 静态工厂不写成参数默认值（AOT 下不安全），用 null 在方法体内解析。
        $this->capabilities = $capabilities
            ?? CanvasCapabilities::forProfile(CanvasCapabilities::PROFILE_SOFT_RASTER);
    }

    public static function create(): self
    {
        return new self(new DisplayList());
    }

    public function displayList(): DisplayList
    {
        return $this->list;
    }

    /**
     * 把一整张子命令流作为**引用**嵌进本流（P2）。
     *
     * 只由 `DisplayList::replay()` 在父边界录制期间调用：子流录完即不可变，
     * 引用在父缓存存活期内稳定。回放端能力由子流录制时自己的 caps 判据保证，
     * 这里无需再查。
     */
    public function drawList(DisplayList $child): void
    {
        // 子流坐标是它自己的局部坐标 ⇒ 父偏移必须先落地，回放端再叠加
        $this->emitTranslate();
        if ($this->flattenLists) {
            $this->list->appendFrom($child);

            return;
        }
        $this->list->record(DisplayList::OP_DRAW_LIST, $child);
    }

    public function save(): void
    {
        $this->stack[] = [$this->offsetX, $this->offsetY, false];
    }

    public function restore(): void
    {
        $frame = \array_pop($this->stack);
        if ($frame === null) {
            // 多余的 restore 照录：回放端配平检查仍要响亮（旧行为）
            $this->list->record(DisplayList::OP_RESTORE);

            return;
        }
        if ($frame[2] === true) {
            $this->list->record(DisplayList::OP_RESTORE);
        }
        $this->offsetX = (float) $frame[0];
        $this->offsetY = (float) $frame[1];
    }

    public function translate(float $dx, float $dy): void
    {
        $this->offsetX += $dx;
        $this->offsetY += $dy;
    }

    /** 纯平移并进偏移；非平移无法用坐标平移表达 ⇒ 先落地偏移，再录 OP_TRANSFORM */
    public function transform(Matrix2D $matrix): void
    {
        if ($matrix->isTranslationOnly()) {
            $this->offsetX += (float) $matrix->tx;
            $this->offsetY += (float) $matrix->ty;

            return;
        }
        $this->emitTranslate();
        $this->list->record(DisplayList::OP_TRANSFORM, $matrix);
    }

    public function pushClip(Rect $rect): void
    {
        $this->list->record(DisplayList::OP_PUSH_CLIP, $this->offsetRect($rect));
    }

    public function pushClipRegion(DamageRegion $region): void
    {
        // 区域裁剪只有整帧/浮层回放才走，录制层不折叠坐标
        $this->emitTranslate();
        $this->list->record(DisplayList::OP_PUSH_CLIP_REGION, $region);
    }

    public function popClip(): void
    {
        $this->list->record(DisplayList::OP_POP_CLIP);
    }

    public function drawRect(Rect $rect, Paint $paint, float $radius = 0.0): void
    {
        $this->foldGradient($paint);
        $this->list->record(DisplayList::OP_DRAW_RECT, $this->offsetRect($rect), $paint, $radius);
    }

    public function drawParagraph(Paragraph $paragraph, Paint $paint, float $x = 0.0, float $y = 0.0): void
    {
        $this->list->record(
            DisplayList::OP_DRAW_PARAGRAPH,
            $paragraph,
            $paint,
            $x + $this->offsetX,
            $y + $this->offsetY,
        );
    }

    /** 声称能力 = 构造时注入的回放端能力表；不是全量。 */
    public function capabilities(): CapabilityTable
    {
        return $this->capabilities;
    }

    public function drawEllipse(Rect $rect, Paint $paint): void
    {
        $this->foldGradient($paint);
        $this->list->record(DisplayList::OP_DRAW_ELLIPSE, $this->offsetRect($rect), $paint);
    }

    public function drawLine(float $x1, float $y1, float $x2, float $y2, Paint $paint): void
    {
        $this->foldGradient($paint);
        $this->list->record(
            DisplayList::OP_DRAW_LINE,
            $x1 + $this->offsetX,
            $y1 + $this->offsetY,
            $x2 + $this->offsetX,
            $y2 + $this->offsetY,
            $paint,
        );
    }

    public function drawPath(Path $path, Paint $paint): void
    {
        // Path 不可平移（无 translate 方法）⇒ 偏移落地，回放端按当前偏移打包
        $this->emitTranslate();
        $this->list->record(DisplayList::OP_DRAW_PATH, $path, $paint);
    }

    public function drawImage(ImageHandle $image, ?Rect $src, Rect $dst): void
    {
        $this->list->record(DisplayList::OP_DRAW_IMAGE, $image, $src, $this->offsetRect($dst));
    }

    public function drawShadow(Shadow $shadow): void
    {
        $this->emitTranslate();
        $this->list->record(DisplayList::OP_DRAW_SHADOW, $shadow);
    }

    public function drawLayer(Layer $layer): void
    {
        // 层内容按当前回放端偏移展开 ⇒ 偏移必须先落地
        $this->emitTranslate();
        $this->list->record(DisplayList::OP_DRAW_LAYER, $layer);
    }

    /** 录制面没有光栅缓存：整张作为 `OP_DRAW_LIST` 引用嵌入（`flattenLists` 时展平）。 */
    public function drawPicture(DisplayList $picture): void
    {
        $picture->replay($this);
    }

    public function pushLayer(float $opacity): void
    {
        $this->list->record(DisplayList::OP_LAYER_PUSH, $opacity);
    }

    public function popLayer(): void
    {
        $this->list->record(DisplayList::OP_LAYER_POP);
    }

    public function pushClipPath(Path $path): void
    {
        $this->emitTranslate();
        $this->list->record(DisplayList::OP_PUSH_CLIP_PATH, $path);
    }

    /** 模糊背景（Extended）—— 录制侧无条件录：Raster 回放时空实现，Skia 回放时真糊 */
    public function blurBackdrop(float $sigma, Rect $rect): void
    {
        $this->list->record(DisplayList::OP_BLUR_BACKDROP, $sigma, $this->offsetRect($rect));
    }

    /** 帧末自证：录制栈与命令流两条都必须配平。 */
    public function assertFrameBalanced(): void
    {
        if ($this->stack !== []) {
            Errors::report(\sprintf(
                'RecordingCanvas 帧末变换栈未配平：%d 层未 restore —— 未闭合的 save 会污染后续兄弟盒',
                \count($this->stack),
            ));
        }
        $this->list->assertBalanced();
    }

    /**
     * 渐变端点由回放端按自己的偏移换算（`applyPaintSource`）⇒ 带渐变的绘制先把偏移落地，
     * 否则折叠后的偏移不在回放端 offset 里，渐变会错位。
     */
    private function foldGradient(Paint $paint): void
    {
        if ($paint->gradient !== null) {
            $this->emitTranslate();
        }
    }

    /** 坐标加当前未落地偏移；零偏移不分配新对象 */
    private function offsetRect(Rect $rect): Rect
    {
        if ($this->offsetX === 0.0 && $this->offsetY === 0.0) {
            return $rect;
        }

        return $rect->translate($this->offsetX, $this->offsetY);
    }

    /**
     * 把当前未落地偏移录成 `OP_TRANSLATE` 并归零。
     *
     * ★ 回放端 `translate` 是累加：落地后回放端 offset 增加，后续折叠坐标只带新增量，
     *   两者相加仍是正确总偏移。还原靠 `OP_RESTORE` ⇒ 落地前必须保证本帧已有 `OP_SAVE`
     *   （没有就补录，`restore()` 据此补 `OP_RESTORE`）。
     */
    private function emitTranslate(): void
    {
        $dx = $this->offsetX;
        $dy = $this->offsetY;
        if ($dx === 0.0 && $dy === 0.0) {
            return;
        }
        $top = \count($this->stack) - 1;
        if ($top >= 0 && $this->stack[$top][2] === false) {
            $this->list->record(DisplayList::OP_SAVE);
            $this->stack[$top][2] = true;
        }
        $this->list->record(DisplayList::OP_TRANSLATE, $dx, $dy);
        $this->offsetX = 0.0;
        $this->offsetY = 0.0;
    }
}
