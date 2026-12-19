<?php
declare(strict_types=1);

namespace Drift\Rendering;

use Drift\Errors;
use Drift\Geometry\Alignment;
use Drift\Geometry\AlignmentDirectional;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\EdgeInsets;
use Drift\Geometry\EdgeInsetsDirectional;
use Drift\Geometry\TextDirection;
use Drift\Geometry\FlexAlign;
use Drift\Geometry\Matrix2D;
use Drift\Geometry\Rect;
use Drift\Geometry\Size;

/**
 * 修饰字段的集合（值对象：不可变、按值比较、可共享）。
 * 它是样式聚合核心：修饰经这里一次性交给盒。
 * 类内直读私有字段，不叫访问器方法（属性读比方法调用廉价）。
 *
 * @api
 */
final class Modifier
{
    // ── 布局维（D_LAYOUT）───────────────────────────────────────────
    private float $padLeft = 0.0;

    private float $padTop = 0.0;

    private float $padRight = 0.0;

    private float $padBottom = 0.0;

    /** 方向化内边距声明（`start`/`end`）；`resolveDirection()` 解析成物理后清空 */
    private ?EdgeInsetsDirectional $padDirectional = null;

    /** NAN = 未设（用内容的自然尺寸）；`0.0` 是"宽 0"这个**合法值** */
    private float $width = \NAN;

    private float $height = \NAN;

    /**
     * 宽度区间（`NAN` = 该端不设）。与 `$width` 是**两件事**：定值把约束收成一点，
     * 区间只把父窗口收窄 —— 子仍可在区间内按内容取尺寸。
     *
     * ★ 不做成 `ConstrainedBox` 控件：`width` / `height` / `boxSize` / `aspect` 已是修饰
     *   字段，约束区间是同一件事的区间形态，不是新概念。做成包装控件反而引入顺序陷阱
     *   （`Expanded(ConstrainedBox(x))` 与 `ConstrainedBox(Expanded(x))` 行为不同）。
     * ★ 区间在 `tighten()` 里**先于**定值施加 ⇒ `width(500)` 配 `widthIn(0, 400)` 得 400
     *   （区间是本地更紧的窗口，与"父更紧时听父的"同一条规则）。
     */
    private float $minWidth = \NAN;

    private float $maxWidth = \NAN;

    private float $minHeight = \NAN;

    private float $maxHeight = \NAN;

    /**
     * 宽高比（宽 ÷ 高）；`NAN` = 未设。
     * 与 `width`/`height` 同族：由 `tighten()` 交给 `BoxConstraints::applyAspect()`，
     * 不是新渲染盒（修饰是字段，不是节点）。
     */
    private float $aspect = \NAN;

    /**
     * 内容在盒内的对齐锚点（Align 的字段形态）。
     * 与 `alignSelf` 不同：`alignSelf` 只在 Flex 父里被消费，无 Flex 父即是死字段；
     * 而 `Align` 常作页面根。对齐是"把直接子盒平移"，由基类 layout() 收尾步施加。
     * `null` = 未声明；九宫格是连续的，`center` 只是 Alignment::center() 一个点。
     */
    private ?Alignment $align = null;

    /** 方向化对齐声明（`start`/`end`）；`resolveDirection()` 解析成物理后清空 */
    private ?AlignmentDirectional $alignDirectional = null;

    // ── 绘制维（D_PAINT）────────────────────────────────────────────
    /**
     * 盒样式的**声明**（用户 `->background()` / `->border()` / `->radius()` 说的那几句）。
     * `null` = 一个轴都没声明 ⇒ 解析整段可跳过（绝大多数盒走这条，零分配）。
     *
     * ★ 与 `$style` 分开是必须的：声明每根轴都能"没设"，解析值每根轴都有值。
     *   合成一个字段时"没设"只能借 `0.0` / `null` 兼职，于是 `->radius(0)` 表达不出
     *   直角（静默回退主题值），`->radius(12)` 又会把底与边一起顶掉（见 `BoxSpec`）。
     */
    private ?BoxSpec $boxSpec = null;

    /**
     * 盒样式的**已解析值**（主题基线 + 声明），只由 `Element::syncBox()` 经
     * `withBoxStyle()` 写。绘制 / `diff()` / `lerp()` 只读这一份 ⇒ 都不必碰 null。
     */
    private BoxStyle $style;

    /**
     * 阴影层（`list<BoxShadow>`，空数组 = 不画；顺序即绘制顺序）。
     *
     * ★ 存列表而不是"一个浓度 + 一个层数"：CSS / Flutter 的多层阴影每层各有颜色
     *   与偏移，压成一个标量就再也表达不出"近处一层实、远处一层虚"。
     * ★ 不用 `?BoxShadow`：`null` 与"空列表"是同一件事，两种空态只会让 `diff()` 多一个分支。
     */
    private array $shadows = [];

    // ── 合成维（D_COMPOSE）──────────────────────────────────────────
    // 这 3 个是初值，不是"当前值"：setMods() 读一次去初始化盒上的
    // composeOpacity/composeDx/composeDy，此后动画走 setCompose() 直接写盒，
    // 不再回到这里。rebuild 后"回到声明的值"依赖此，不能删。
    private float $opacity = 1.0;

    private float $translateX = 0.0;

    private float $translateY = 0.0;

    // ── 交互维（D_INTERACT）──────────────────────────────────────────
    //
    // ★ 必须住修饰符，不能让每个控件自己加 disabled 字段：它要喂命中 / 焦点 /
    //   语义 / 绘制四处，漏一处即"看着灰了但点得动"。修饰符是四处共同上游。
    //
    private bool $disabled = false;

    /**
     * 惰性（HTML `inert` 同义）：整棵子树**不接指针、不进焦点表、不进语义树**，
     * 但**照常排版与绘制**。
     *
     * ★ 与 `disabled` 是两件事，别合并：禁用是"存在但不可用"—— 读屏要念"已禁用"，
     *   点击被它**吸收**（不该穿透到它下面的东西）；惰性是"对交互完全透明"——
     *   点击**穿透**到下层，读屏当它不存在。转场期退场的旧页正是后者：它还画着，
     *   但已经是历史，点它、Tab 到它、念它都是错的。
     * ★ 也不等于 `skipFocus()`：那只挡 Tab 序，指针照样点得动。
     */
    private bool $inert = false;

    /**
     * 禁用时是否由框架统一变淡（RenderBox::DISABLED_ALPHA）。
     * 默认 true（多数控件无禁用态配色，整体变淡是唯一表达）。会自绘禁用外观的
     * 控件（ToggleBase/Slider/Segment 换 Muted 标签）须置 false，否则再叠 0.38
     * 的 alpha，深灰字会淡到几乎看不见。由 Widget::paintsDisabledLook() 声明、
     * Element::syncBox() 落实（withoutDim()）。
     */
    private bool $dim = true;

    // ── 主轴弹性意图 ──────────────────────────────────────────────
    private int $grow = 0;

    private int $shrink = 0;

    private float $basis = \NAN;

    private ?FlexAlign $alignSelf = null;  // null = 未设，跟父容器的 crossAlign

    // ── 层叠定位意图（`Stack` 的 `Positioned`）────────────────────────
    //
    // 与上面四个是同一类东西：都是给父容器的布局意图，只有 RenderFlex 或
    // RenderStack 才读，没有那个父即是死字段、不报错。
    // NAN = 该边未声明（与 $width/$basis 同一条"用 NAN 而非 ?float"的账）。
    //
    private float $insetLeft = \NAN;

    private float $insetTop = \NAN;

    private float $insetRight = \NAN;

    private float $insetBottom = \NAN;

    /** `withInset()` 的边序 —— 与 CSS 的 left/top/right/bottom 同序 */
    public const int INSET_LEFT = 0;

    public const int INSET_TOP = 1;

    public const int INSET_RIGHT = 2;

    public const int INSET_BOTTOM = 3;

    // ── 合成变换 ─────────────────────────────────────────────
    //
    // 这是绘制期的变换，与上面那族的"父意图"无关：不进布局、不改约束、不改子盒尺寸，
    // 只是画时整个子树被仿射一下；视觉会溢出（放大 2 倍盖到邻居）是标准语义非缺陷。
    // $transformCentered 是"绕盒中心"的意图标记，不是另一份矩阵：盒尺寸布局期才知，
    // 矩阵只能在 RenderBox::effectiveTransform() 里现算（T(c)·M·T(-c)）。
    //
    private ?Matrix2D $transform = null;

    private bool $transformCentered = false;

    // ── 绘制裁剪（D_PAINT）──────────────────────────────────────────
    /**
     * 内容裁到盒矩形（含内边距）。
     * 与 Overflow 不同：Overflow 是布局期 C5 策略（放不下时报错还是夹住），
     * clip 是绘制期"画时裁掉"。会超的容器两者都要：只声明 Overflow::Clip 是不报错，
     * 不裁仍画到盒外。装饰（背景/边框/圆角/阴影）不被裁：阴影本就画到盒外。
     */
    private bool $clip = false;

    /**
     * 本盒是否声明为重绘边界。
     * 不是视觉属性，与 clip 同类；放这里因 setMods() 已是 Widget→盒的唯一落点，
     * 再开通道就多一处"记得同步"的地方。
     */
    private bool $repaintBoundary = false;

    public function __construct()
    {
        // 已解析值的初值 = "什么也不画"（声明侧初值是 null）
        $this->style = self::blankStyle();
    }

    /**
     * 共享的"无任何修饰"实例（`Widget` 构造用它当默认值）。
     *
     * ★ 这是**唯一**允许被多个所有者共享的 `Modifier` 实例：本类所有写方法都是 `clone`
     *   后改副本（唯一的原地赋值在构造器里），共享读安全。
     * ★ 好处：相邻两帧都没碰过修饰时，`$new === $old` ⇒ `RenderBox::setMods()` 整段
     *   投影 O(1) 跳过（省掉两趟全字段比较 + 十几个字段落值）。
     */
    public static function empty(): self
    {
        return self::$sharedEmpty ??= new self();
    }

    private static ?self $sharedEmpty = null;

    /**
     * 共享的"空盒样式"（构造器用它当已解析值的初值）。
     *
     * ★ `BoxStyle` 是 readonly ⇒ 共享安全。共享后 `diff()` 能靠身份 O(1) 判"样式没动"：
     *   `BoxStyle::equals()` 要逐字段比，渐变那维还是深比较。
     */
    private static function blankStyle(): BoxStyle
    {
        return self::$blankStyle ??= BoxStyle::none();
    }

    private static ?BoxStyle $blankStyle = null;

    // ── 读：布局（`RenderBox::layout()` 每帧读）─────────────────────

    /** 四边全 0 ⇒ false（省一次 save/translate + 一次子盒遍历） */
    public function hasPadding(): bool
    {
        return $this->padDirectional !== null
            || $this->padLeft !== 0.0
            || $this->padTop !== 0.0
            || $this->padRight !== 0.0
            || $this->padBottom !== 0.0;
    }

    public function padLeft(): float
    {
        return $this->padLeft;
    }

    public function padTop(): float
    {
        return $this->padTop;
    }

    public function padRight(): float
    {
        return $this->padRight;
    }

    public function padBottom(): float
    {
        return $this->padBottom;
    }

    /** 四边打包（给 `BoxConstraints::deflate()` / `Size::inflate()` 用） */
    public function insets(): EdgeInsets
    {
        return new EdgeInsets($this->padLeft, $this->padTop, $this->padRight, $this->padBottom);
    }

    /**
     * 尺寸修饰收紧约束：设了的那一轴变成紧的那一轴，且先夹进父给的区间。
     * 父更紧时听父的：约束是父给的，子无权突破（tight(100) 里塞 width(200)
     * 不能让 BoxConstraints 抛 "min>max"），那是 Fatal。
     * 两轴都没设 ⇒ 原样返回入参，给绝大多数没设尺寸的盒省一次分配。
     */
    public function tighten(BoxConstraints $c): BoxConstraints
    {
        $hasW = !\is_nan($this->width);
        $hasH = !\is_nan($this->height);
        $hasAspect = !\is_nan($this->aspect);
        $hasRange = !\is_nan($this->minWidth) || !\is_nan($this->maxWidth)
            || !\is_nan($this->minHeight) || !\is_nan($this->maxHeight);
        if (!$hasW && !$hasH && !$hasAspect && !$hasRange) {
            return $c;
        }

        if ($hasW || $hasH || $hasRange) {
            $minW = $c->minWidth;
            $maxW = $c->maxWidth;
            $minH = $c->minHeight;
            $maxH = $c->maxHeight;

            // 属性读取先落局部标量：AOT 下分支里直接读属性会被推成 Variant，
            // 与 float 形参不匹配 ⇒ C2440。
            // 区间先于定值：它是本地窗口，定值是窗口里的一个点。
            if (!\is_nan($this->minWidth)) {
                $v = $this->minWidth;
                if ($v > $maxW) {
                    $v = $maxW;
                }
                if ($v > $minW) {
                    $minW = $v;
                }
            }

            if (!\is_nan($this->maxWidth)) {
                $v = $this->maxWidth;
                if ($v < $minW) {
                    $v = $minW;   // 反向声明（min > max）时下限胜，不抛 min>max
                }
                if ($v < $maxW) {
                    $maxW = $v;
                }
            }

            if (!\is_nan($this->minHeight)) {
                $v = $this->minHeight;
                if ($v > $maxH) {
                    $v = $maxH;
                }
                if ($v > $minH) {
                    $minH = $v;
                }
            }

            if (!\is_nan($this->maxHeight)) {
                $v = $this->maxHeight;
                if ($v < $minH) {
                    $v = $minH;
                }
                if ($v < $maxH) {
                    $maxH = $v;
                }
            }

            if ($hasW) {
                $w = $this->width;
                if ($w > $maxW) {
                    $w = $maxW;
                }
                if ($w < $minW) {
                    $w = $minW;
                }
                $minW = $w;
                $maxW = $w;
            }

            if ($hasH) {
                $h = $this->height;
                if ($h > $maxH) {
                    $h = $maxH;
                }
                if ($h < $minH) {
                    $h = $minH;
                }
                $minH = $h;
                $maxH = $h;
            }

            $c = new BoxConstraints($minW, $maxW, $minH, $maxH);
        }

        // 比例在显式尺寸之后施加：已紧的那一轴优先，另一轴由比例推出
        if ($hasAspect) {
            $ratio = $this->aspect;
            $c = $c->applyAspect($ratio);
        }

        return $c;
    }

    /** 该轴是否显式定了尺寸（`NAN` = 未设） */
    public function hasBoxWidth(): bool
    {
        return !\is_nan($this->width);
    }

    public function hasBoxHeight(): bool
    {
        return !\is_nan($this->height);
    }

    /** 显式宽度（`NAN` = 未设；调用前先 `hasBoxWidth()`） */
    public function boxWidth(): float
    {
        return $this->width;
    }

    public function boxHeight(): float
    {
        return $this->height;
    }

    /** 是否设了宽高比（`NAN` = 未设） */
    public function hasAspect(): bool
    {
        return !\is_nan($this->aspect);
    }

    /** 宽高比（`NAN` = 未设；调用前先 `hasAspect()`） */
    public function aspect(): float
    {
        return $this->aspect;
    }

    /** 父约束 → 内容盒约束（内边距内缩） */
    public function deflate(BoxConstraints $c): BoxConstraints
    {
        return $c->deflate($this->insets());
    }

    /** 内容尺寸 → 盒尺寸（内边距加回） */
    public function inflate(Size $size): Size
    {
        return $size->inflate($this->insets());
    }

    /** 内容是否裁到盒矩形（`Widget::clip()` / `Overflow::Clip` 的落点） */
    public function hasClip(): bool
    {
        return $this->clip;
    }

    /** 是否声明为重绘边界（未变则重放上次命令，跳过整棵子树的 `paint()`） */
    public function repaintBoundary(): bool
    {
        return $this->repaintBoundary;
    }

    /** 内容对齐锚点（`null` = 未声明 ⇒ `layout()` 不动子盒偏移） */
    public function alignment(): ?Alignment
    {
        return $this->align;
    }

    // ── 读：主轴意图（`RenderBox::setMods()` 每次造盒读一次）────────

    public function flexGrow(): int
    {
        return $this->grow;
    }

    public function flexShrink(): int
    {
        return $this->shrink;
    }

    public function flexBasis(): float
    {
        return $this->basis;
    }

    public function flexAlign(): ?FlexAlign
    {
        return $this->alignSelf;
    }

    // ── 读：层叠定位意图（`RenderStack::performLayout()` 每次布局读）────

    /** 有没有声明任何一边的定位（`Positioned` 用它判"这个子该被定位"） */
    public function hasInset(): bool
    {
        return !\is_nan($this->insetLeft)
            || !\is_nan($this->insetTop)
            || !\is_nan($this->insetRight)
            || !\is_nan($this->insetBottom);
    }

    /** `NAN` = 该边未声明 */
    public function insetLeft(): float
    {
        return $this->insetLeft;
    }

    public function insetTop(): float
    {
        return $this->insetTop;
    }

    public function insetRight(): float
    {
        return $this->insetRight;
    }

    public function insetBottom(): float
    {
        return $this->insetBottom;
    }

    // ── 读：绘制（`RenderBox::paint()` 每帧读）─────────────────────

    /**
     * 盒样式声明；`null` = 一个轴都没声明。
     * 控件解析自己的盒样式时读它（`RenderBoxWidget::resolveBoxStyle()`），
     * 拿 `boxStyle()` 会把"主题基线"当成"用户设过"。
     */
    public function boxSpec(): ?BoxSpec
    {
        return $this->boxSpec;
    }

    /**
     * 已解析的盒样式；什么也不画 ⇒ null（零成本路径）。
     *
     * 只给"读最终画成什么样"的地方用（`RenderBox::outlineRadius()`）。判据是
     * `isNone()` 且无圆角：只设了圆角仍要给样式 —— 焦点环要靠它跟着变方/变圆。
     */
    public function boxStyle(): ?BoxStyle
    {
        $style = $this->resolvedStyle();

        if ($style->isNone() && $style->radius === 0.0) {
            return null;
        }

        return $style;
    }

    /**
     * 画的时候真正用的那份样式。
     *
     * 正常路径 = `Element::syncBox()` 经 `withBoxStyle()` 落的已解析值（每盒每重建一次）。
     * 直接构造的 Modifier（单测 / 探针）没人替它解析 ⇒ 就地按"无主题基线"解析，
     * 否则 `paintBehind()` 静默什么都不画 —— 那是最难查的一类空白。
     *
     * ★ 边界：落了已解析值之后再改声明，本方法返回的仍是那份落值（不重算）；刷新只在
     *   下一次 `Element::syncBox()`。别在 `withBoxStyle()` 之后又调 `with*()`。
     */
    private function resolvedStyle(): BoxStyle
    {
        if ($this->boxSpec !== null && $this->style === self::blankStyle()) {
            return $this->boxSpec->resolve($this->style);
        }

        return $this->style;
    }

    /**
     * 落已解析的盒样式（主题基线 + 声明已合成）。**唯一写入口是 `Element::syncBox()`**。
     *
     * 自绘 chrome 的控件不走这里 —— 它们在 `createRenderObject()` 里自己解析并画，
     * 盒上再落一份就会画两遍（描边不幂等，同色画两遍不等于一遍）。
     *
     * @internal
     */
    public function withBoxStyle(BoxStyle $style): self
    {
        if ($this->style === $style) {
            return $this;
        }

        $copy = clone $this;
        $copy->style = $style;

        return $copy;
    }

    /**
     * 派生一份去掉盒样式**声明**的副本，其余字段原样保留。
     *
     * 自绘 chrome 的控件（`Button` / `AppBar` / `PopupPanel`）在 `createRenderObject()`
     * 里自己解析并画盒样式；同一份声明再交给盒，`RenderBox::paint()` 会再画一遍
     * （描边不幂等，半透明底叠加偏暗，且不报错）。
     *
     * ★ 剥的是**声明**而不是解析值：解析值本来就没人往这份 mods 上写过。剥声明只有
     *   一行（`boxSpec = null`），没有字段列表可漏 —— 旧 `withoutBoxVisual()` 逐字段
     *   剥视觉四维时漏了渐变，正是"列表会漏"的样板。
     * ★ 阴影不在这里：Button 的浮起影子走 `paintBehind()`，与 `hoverElevation` 是两套。
     */
    public function withoutBoxSpec(): self
    {
        if ($this->boxSpec === null) {
            return $this;
        }

        $copy = clone $this;
        $copy->boxSpec = null;

        return $copy;
    }

    /** 无底 / 渐变 / 边框 / 阴影 ⇒ false（省一次 `paintBehind()` 调用） */
    public function hasVisual(): bool
    {
        return !$this->resolvedStyle()->isNone() || $this->shadows !== [];
    }

    /**
     * 阴影层（空数组 = 不画；顺序即绘制顺序）。
     * 与 `boxStyle()` 同类：给"要把用户声明的影子转给内层盒"的自绘控件用。
     *
     * @return list<BoxShadow>
     */
    public function shadows(): array
    {
        return $this->shadows;
    }

    /**
     * 装饰绘制 —— 由 RenderBox::paint() 在画内容之前调一次。
     * 顺序不能反（阴影在盒外 ⇒ 先画，否则被底盖掉）：阴影 → 底+边（`BoxChrome`）。
     */
    public function paintBehind(Canvas $canvas, Size $size): void
    {
        $rect = new Rect(0.0, 0.0, $size->width, $size->height);
        $style = $this->resolvedStyle();

        foreach ($this->shadows as $shadow) {
            ShadowPainter::paint($canvas, $rect, $style->radius, $shadow);
        }

        BoxChrome::paint($canvas, $rect, $style);
    }

    /**
     * 本修饰在盒外可能画到的范围（阴影扩散 + 描边半宽）。
     * 损伤区用它保证只大不小；不做像素级精确。
     */
    public function paintBounds(Rect $box): Rect
    {
        $rect = $box;
        $style = $this->resolvedStyle();
        $stroke = $style->hasBorder() ? $style->borderWidth : 0.0;
        if ($stroke > 0.0) {
            $rect = Rect::fromLtrb(
                $rect->left - $stroke,
                $rect->top - $stroke,
                $rect->right() + $stroke,
                $rect->bottom() + $stroke,
            );
        }
        foreach ($this->shadows as $s) {
            $grow = \max(0.0, $s->spread) + $s->blur * 2.0 + 4.0;
            $l = $box->left - $grow + \min(0.0, $s->dx);
            $t = $box->top - $grow + \min(0.0, $s->dy);
            $r = $box->right() + $grow + \max(0.0, $s->dx);
            $b = $box->bottom() + $grow + \max(0.0, $s->dy);
            $rect = $rect->union(Rect::fromLtrb($l, $t, $r, $b));
        }

        return $rect;
    }

    // ── 读：合成（`RenderBox::setMods()` 每次造盒读一次）────────────

    /** `opacity == 1` 且平移为 0 ⇒ false（走 `paintComposed()` 的零开销快路） */
    public function hasCompose(): bool
    {
        return $this->opacity < 1.0 || $this->translateX !== 0.0 || $this->translateY !== 0.0;
    }

    /**
     * 所有字段都是默认值（没有任何修饰）。
     * ★ 每一个字段都必须出现在这里：漏一个 ⇒ 那个修饰在"不产盒"的控件上静默失效
     *   （不报错、不写日志、只是没效果）。ModifierTest 用反射枚举全部 with*() 守着。
     * 不放进热路径：layout()/paint() 走 hasPadding()/hasVisual()/hasCompose() 窄判据。
     * 用途：Element::syncBox() 判"控件声明了修饰但不产盒"——须响亮失败而非静默丢掉。
     */
    public function isDefault(): bool
    {
        return !$this->hasPadding()
            && \is_nan($this->width)
            && \is_nan($this->height)
            && \is_nan($this->aspect)
            && \is_nan($this->minWidth)
            && \is_nan($this->maxWidth)
            && \is_nan($this->minHeight)
            && \is_nan($this->maxHeight)
            // 声明侧判"设过没有"：`$style` 是解析值，主题基线也会让它非空 ⇒ 拿它判会把
            // "什么都没声明的 Card"报成"声明了修饰"。
            && ($this->boxSpec === null || $this->boxSpec->isBlank())
            // 解析值也可能是别人落的（`withBoxStyle()`），同样算"有修饰"
            && $this->style === self::blankStyle()
            && $this->shadows === []
            && $this->opacity === 1.0
            && $this->translateX === 0.0
            && $this->translateY === 0.0
            && $this->grow === 0
            && $this->shrink === 0
            && \is_nan($this->basis)
            && $this->alignSelf === null
            && !$this->hasInset()
            && $this->align === null
            && $this->alignDirectional === null
            && !$this->clip
            && !$this->repaintBoundary
            && !$this->disabled
            && !$this->inert
            && $this->dim
            && $this->transform === null
            && $this->padDirectional === null
            && !$this->transformCentered;
    }

    /** 几何维变了：尺寸或子盒偏移可能变 ⇒ 必须重排（重排必然重画） */
    public const int DIFF_GEOMETRY = 1;

    /** 绘制维变了：本盒命令流里的像素变了 ⇒ 本盒与**所有外层**边界都要重录 */
    public const int DIFF_VISUAL = 2;

    /**
     * 合成维变了：只影响 `paintComposed()` 在 `paintOrReplay()` **之外**现算的量
     * （保留层属性 `TransformLayer` / `OpacityLayer`）⇒ 本盒缓存里没有它，就地改层即可。
     */
    public const int DIFF_COMPOSE = 4;

    /**
     * 变了**哪几维**（位掩码，`RenderBox::setMods()` 唯一消费者）。
     *
     * ★ 返回掩码而不是"最重要的那一维"：绘制与合成可以同时变（改底色 + 改透明度）。
     *   消费者照旧只判 `&`，但将来合成维要自己的动作时不会静默丢。
     * ★★ 几何维**短路**（只返回 `DIFF_GEOMETRY` 一位）：重排必然重画，且 `setMods()`
     *   在分支**之前**就无条件调过 `applyCompose()` ⇒ 另外两维的动作已被包含。这也是
     *   本方法存在的理由 —— `geometryEquals()` + `equals()` 分开调会把几何维比两遍。
     * ★★ `NAN` 必须显式处理：`width` / `height` / `aspect` / `basis` 的默认值是 NAN，
     *   而 `NAN !== NAN` ⇒ 裸比较会把"两个默认修饰"判成不同 ⇒ 每次重建都标脏全树，
     *   盒复用等于白做。`sameFloat()` 把"两边都是 NaN"认定为相同。
     * ★ `align` / `transform` 用 `==` 深比较（小值对象）：万一将来混进 NAN 字段，
     *   退化成"总是不等" —— 只损失缓存命中，不会漏排。
     * ★ 新增字段必须归进某一维，漏掉 ⇒ 那一维的变化静默不生效（不报错）。
     *   `testEveryFieldParticipatesInDiff` 挡"漏归类"，`testDiffClassifiesEveryWithMethod`
     *   挡"归错维" —— 两条都要有。
     */
    public function diff(Modifier $other): int
    {
        if (!self::sameFloat($this->padLeft, $other->padLeft)
            || !self::sameFloat($this->padTop, $other->padTop)
            || !self::sameFloat($this->padRight, $other->padRight)
            || !self::sameFloat($this->padBottom, $other->padBottom)
            || !self::sameFloat($this->width, $other->width)
            || !self::sameFloat($this->height, $other->height)
            || !self::sameFloat($this->aspect, $other->aspect)
            || !self::sameFloat($this->minWidth, $other->minWidth)
            || !self::sameFloat($this->maxWidth, $other->maxWidth)
            || !self::sameFloat($this->minHeight, $other->minHeight)
            || !self::sameFloat($this->maxHeight, $other->maxHeight)
            || $this->align != $other->align
            || $this->alignDirectional != $other->alignDirectional
            || $this->padDirectional != $other->padDirectional
            || $this->grow !== $other->grow
            || $this->shrink !== $other->shrink
            || !self::sameFloat($this->basis, $other->basis)
            || $this->alignSelf !== $other->alignSelf
            || !self::sameFloat($this->insetLeft, $other->insetLeft)
            || !self::sameFloat($this->insetTop, $other->insetTop)
            || !self::sameFloat($this->insetRight, $other->insetRight)
            || !self::sameFloat($this->insetBottom, $other->insetBottom)
        ) {
            return self::DIFF_GEOMETRY;
        }

        // 比**解析后**的样式：画出来的是它，声明本身不上画布。于是"声明变了但解析结果
        // 一样"（改了某个被主题覆盖的轴）不会白重绘，而"只写声明、没人解析"的手搭
        // Modifier 也能正确判出变化（`resolvedStyle()` 会就地按无基线解析）。
        $styleA = $this->resolvedStyle();
        $styleB = $other->resolvedStyle();
        $sameStyle = $styleA === $styleB || $styleA->equals($styleB);

        $diff = 0;

        if (!$sameStyle
            || $this->shadows != $other->shadows
            || $this->disabled !== $other->disabled
            || $this->inert !== $other->inert
            || $this->dim !== $other->dim
            || $this->repaintBoundary !== $other->repaintBoundary
            || $this->clip !== $other->clip
        ) {
            $diff |= self::DIFF_VISUAL;
        }

        // ★ `transform` 归合成维：它住保留层字段，`applyTransform()` 自己登记损伤并
        //   `bumpPaintEpoch()` ⇒ 纯变换动画不失效外层缓存。
        if ($this->opacity !== $other->opacity
            || $this->translateX !== $other->translateX
            || $this->translateY !== $other->translateY
            || $this->transformCentered !== $other->transformCentered
            || $this->transform != $other->transform
        ) {
            $diff |= self::DIFF_COMPOSE;
        }

        return $diff;
    }

    /**
     * **几何**等价（`clip` / `transform` 只影响绘制，不在此列）。
     *
     * ★ 判"要不要重排"请直接用 `diff()`：几何相等时本方法还得把绘制维比完才返回。
     *
     * @api
     */
    public function geometryEquals(Modifier $other): bool
    {
        return ($this->diff($other) & self::DIFF_GEOMETRY) === 0;
    }

    /**
     * **全字段**等价（几何 + 绘制）。
     *
     * @api
     */
    public function equals(Modifier $other): bool
    {
        return $this->diff($other) === 0;
    }

    /**
     * 两个修饰之间的插值（隐式动画的唯一算式，`RenderAnimatedProxy` 每帧调）。
     *
     * ★ **以 `$to` 为底 `clone`，只覆盖可插值的字段** ⇒ 新增字段默认取目标值
     *   （不插值），不会像"逐字段列举"那样静默丢一维。
     * ★ `NAN`（未设尺寸 / 比例）没有数值可插 ⇒ 取目标：从"自然尺寸"到"定值"
     *   是**跳**不是长。要它长就给两端都定值。
     * ★ 渐变 / 虚线 / `transform` 没有中间态 ⇒ 取目标（图案插值等于编一个谁都没
     *   声明过的图案）。底色 / 边框色走 `BoxStyle::lerp()`，那边把 `null` 当全透明。
     * ★ `inset` / 弹性意图 / `disabled` 一类是**意图**不是观感，取目标 —— 让
     *   `disabled` 慢慢生效是错的行为，不是少的动画。
     *
     * @api
     */
    public static function lerp(Modifier $from, Modifier $to, float $t): self
    {
        if ($t >= 1.0) {
            return $to;   // 收口帧精确落到目标，不留浮点尾巴
        }

        $m = clone $to;

        $m->padLeft = self::mix($from->padLeft, $to->padLeft, $t);
        $m->padTop = self::mix($from->padTop, $to->padTop, $t);
        $m->padRight = self::mix($from->padRight, $to->padRight, $t);
        $m->padBottom = self::mix($from->padBottom, $to->padBottom, $t);

        if (!\is_nan($from->width) && !\is_nan($to->width)) {
            $m->width = self::mix($from->width, $to->width, $t);
        }
        if (!\is_nan($from->height) && !\is_nan($to->height)) {
            $m->height = self::mix($from->height, $to->height, $t);
        }
        if (!\is_nan($from->aspect) && !\is_nan($to->aspect)) {
            $m->aspect = self::mix($from->aspect, $to->aspect, $t);
        }

        $alignFrom = $from->align;
        $alignTo = $to->align;
        if ($alignFrom !== null && $alignTo !== null) {
            $m->align = new Alignment(
                self::mix($alignFrom->x, $alignTo->x, $t),
                self::mix($alignFrom->y, $alignTo->y, $t),
            );
        }

        // 两端都取"画的时候真正用的那份"：直接构造的 Modifier 只有声明，
        // 拿裸字段插值会把 0→8 的圆角插成 0（画面不动且不报错）。
        $m->style = BoxStyle::lerp($from->resolvedStyle(), $to->resolvedStyle(), $t);
        $m->shadows = self::lerpShadows($from->shadows, $to->shadows, $t);

        $m->opacity = self::mix($from->opacity, $to->opacity, $t);
        $m->translateX = self::mix($from->translateX, $to->translateX, $t);
        $m->translateY = self::mix($from->translateY, $to->translateY, $t);

        return $m;
    }

    /** 线性插值；`$t` 超出 `0..1` 不夹取（调用方只喂 `0..1`，夹一次等于白算） */
    private static function mix(float $a, float $b, float $t): float
    {
        return $a + ($b - $a) * $t;
    }

    /**
     * 逐层插值；层数取 `max`，缺的一侧用对侧参数 + 最淡浓度补齐。
     *
     * ★ 取 `max` 而不是 `min`：少一层就"整层凭空出现"比慢慢浮现扎眼得多。
     * ★ 补的是"最淡"而不是"透明"：`BoxShadow` 拒绝 alpha 0（那层什么都不会留下），
     *   1/255 与 0 在屏幕上没有区别。
     *
     * @param list<BoxShadow> $from
     * @param list<BoxShadow> $to
     * @return list<BoxShadow>
     */
    private static function lerpShadows(array $from, array $to, float $t): array
    {
        $n = \max(\count($from), \count($to));
        $out = [];

        for ($i = 0; $i < $n; $i++) {
            $hasFrom = $i < \count($from);
            $hasTo = $i < \count($to);

            if ($hasFrom && $hasTo) {
                $out[] = BoxShadow::lerp($from[$i], $to[$i], $t);
            } elseif ($hasFrom) {
                $out[] = BoxShadow::lerp($from[$i], self::faintest($from[$i]), $t);
            } else {
                $out[] = BoxShadow::lerp(self::faintest($to[$i]), $to[$i], $t);
            }
        }

        return $out;
    }

    /** 同参数、最淡浓度的副本（多层插值的补齐端） */
    private static function faintest(BoxShadow $shadow): BoxShadow
    {
        return new BoxShadow(
            $shadow->color->withAlpha(1),
            $shadow->dx,
            $shadow->dy,
            $shadow->blur,
            $shadow->spread,
        );
    }

    /** NAN 视为相等（语义是"没设"），其余严格比较 */
    private static function sameFloat(float $a, float $b): bool
    {
        if (\is_nan($a)) {
            return \is_nan($b);
        }

        return $a === $b;
    }

    // ── 读：合成变换（`Element::syncBox()` → `RenderBox::applyTransform()`）──

    public function transform(): ?Matrix2D
    {
        return $this->transform;
    }

    /** 变换是否以盒中心为原点（`rotate()` / `scale()` 用） */
    public function transformCentered(): bool
    {
        return $this->transformCentered;
    }

    /**
     * 声明绘制期仿射变换。
     * $aroundCenter 为真时矩阵作用于盒中心（rotate()/scale() 走这条）：真实矩阵
     * 等布局完成才知道尺寸，此处只存"意图"，由 RenderBox::effectiveTransform() 现算。
     * 传 identity() 等于不声明（isDefault() 仍为真）——调用方不必自己判。
     */
    public function withTransform(Matrix2D $matrix, bool $aroundCenter = false): self
    {
        $c = clone $this;

        if ($matrix->isIdentity()) {
            $c->transform = null;
            $c->transformCentered = false;

            return $c;
        }

        $c->transform = $matrix;
        $c->transformCentered = $aroundCenter;

        return $c;
    }

    public function composeOpacity(): float
    {
        return $this->opacity;
    }

    public function composeDx(): float
    {
        return $this->translateX;
    }

    public function composeDy(): float
    {
        return $this->translateY;
    }

    /** 禁用（状态位，不是动画量 —— 改了要 rebuild 而不是 `setCompose()`） */
    public function disabled(): bool
    {
        return $this->disabled;
    }

    /** 惰性：子树照常排版绘制，但不接指针、不进焦点、不进语义（见字段注） */
    public function inert(): bool
    {
        return $this->inert;
    }

    /** 禁用时是否由框架统一变淡（`false` = 控件自己画禁用外观，见字段注） */
    public function dimsWhenDisabled(): bool
    {
        return $this->dim;
    }

    // ── 写：值对象换新（每次 clone 一次，原对象不动）──────────────
    // 全部返回 self 而不是 static：本类 final，static 无额外含义，tpc 对 static
    // 返回类型推断更保守。

    public function withPadding(float $left, float $top, float $right, float $bottom): self
    {
        $c = clone $this;
        $c->padLeft = $left;
        $c->padTop = $top;
        $c->padRight = $right;
        $c->padBottom = $bottom;
        $c->padDirectional = null;

        return $c;
    }

    /**
     * 声明方向化内边距（`start`/`end` 按书写方向解析）；与 `withPadding()` 后写覆盖。
     *
     * @internal 由 `WidgetModifiers::padding(EdgeInsetsDirectional)` 写入；
     *           `Element::syncBox()` 调 `resolveDirection()` 解析成物理值
     */
    public function withPaddingDirectional(EdgeInsetsDirectional $insets): self
    {
        $c = clone $this;
        $c->padDirectional = $insets;
        $c->padLeft = 0.0;
        $c->padTop = 0.0;
        $c->padRight = 0.0;
        $c->padBottom = 0.0;

        return $c;
    }

    /** NAN = 该轴不设（用内容的自然尺寸） */
    public function withSize(float $width, float $height): self
    {
        $c = clone $this;
        $c->width = $width;
        $c->height = $height;

        return $c;
    }

    public function withWidth(float $width): self
    {
        $c = clone $this;
        $c->width = $width;

        return $c;
    }

    public function withHeight(float $height): self
    {
        $c = clone $this;
        $c->height = $height;

        return $c;
    }

    /** 宽高比（宽 ÷ 高）；调用方负责校验有限正数 */
    public function withAspect(float $ratio): self
    {
        $c = clone $this;
        $c->aspect = $ratio;

        return $c;
    }

    /** 宽度区间；`NAN` = 该端不设（两端都 NAN = 清掉区间） */
    public function withWidthIn(float $min, float $max): self
    {
        $c = clone $this;
        $c->minWidth = $min;
        $c->maxWidth = $max;

        return $c;
    }

    /** 高度区间；`NAN` = 该端不设 */
    public function withHeightIn(float $min, float $max): self
    {
        $c = clone $this;
        $c->minHeight = $min;
        $c->maxHeight = $max;

        return $c;
    }

    /** 底色（写进声明；"明确无底"用 `Color::transparent()`） */
    public function withFill(Color $color): self
    {
        $c = clone $this;
        $c->boxSpec = ($c->boxSpec ?? BoxSpec::none())->withBackground($color);

        return $c;
    }

    /**
     * 把底色换成渐变（Gradient::vertical() 这类盒内比例的形态）。
     * 与 withFill() 的关系：渐变赢（backgroundPaint() 先看渐变）。两者都设是合法状态，
     * 语义是"底色是这个渐变"，纯色只在渐变被清掉后才回画面——gradient(null) 可无损回退。
     */
    public function withGradient(Gradient $gradient): self
    {
        $c = clone $this;
        $c->boxSpec = ($c->boxSpec ?? BoxSpec::none())->withBackgroundGradient($gradient);

        return $c;
    }

    /** 清掉渐变（回退到 `withFill()` 设的实色，若有） */
    public function withoutGradient(): self
    {
        if ($this->boxSpec === null || $this->boxSpec->backgroundGradient === null) {
            return $this;
        }

        $c = clone $this;
        $c->boxSpec = $c->boxSpec->withoutBackgroundGradient();

        return $c;
    }

    public function withStroke(Color $color, float $width): self
    {
        $c = clone $this;
        $c->boxSpec = ($c->boxSpec ?? BoxSpec::none())->withBorder($color, $width);

        return $c;
    }

    /**
     * 边框换成渐变（盒内比例坐标，与 `withGradient()` 同口径）。
     * 与 `withStroke()` 的关系：渐变赢（`borderPaint()` 先看渐变），实色只在
     * 渐变被清掉后回画面。两者都设是合法状态。
     */
    public function withBorderGradient(Gradient $gradient, float $width): self
    {
        $c = clone $this;
        $c->boxSpec = ($c->boxSpec ?? BoxSpec::none())->withBorderGradient($gradient, $width);

        return $c;
    }

    /** 清掉边框渐变（回退到 `withStroke()` 设的实色，若有） */
    public function withoutBorderGradient(): self
    {
        if ($this->boxSpec === null || $this->boxSpec->borderGradient === null) {
            return $this;
        }

        $c = clone $this;
        $c->boxSpec = $c->boxSpec->withoutBorderGradient();

        return $c;
    }

    /**
     * 边框改虚线（null = 回到实线）。
     * 不动颜色与宽度——两个方法各管一维，调用顺序无关。
     */
    public function withBorderDash(?DashPattern $dash): self
    {
        $c = clone $this;
        $c->boxSpec = ($c->boxSpec ?? BoxSpec::none())->withBorderDash($dash);

        return $c;
    }

    public function withRadius(float $radius): self
    {
        $c = clone $this;
        $c->boxSpec = ($c->boxSpec ?? BoxSpec::none())->withRadius($radius);

        return $c;
    }

    /**
     * 换掉整组阴影层（空数组 = 不画）。
     *
     * ★ 整体换而不是"逐层加"：阴影是**一组**，逐层加会让"去掉中间一层"没有对应
     *   方法，调用方只好重建整条修饰链。
     *
     * @param list<BoxShadow> $shadows 顺序即绘制顺序（后画的盖前面）
     */
    public function withShadows(array $shadows): self
    {
        $c = clone $this;
        $c->shadows = $shadows;

        return $c;
    }

    /**
     * 声明内容对齐锚点。`null` = 撤掉声明。
     * identity 意义上"没有声明"只有 null 一种 ⇒ Alignment::topLeft() 是真声明
     * （把内容钉到起点），不能当默认值省掉。
     */
    public function withContentAlign(?Alignment $align): self
    {
        $c = clone $this;
        $c->align = $align;
        $c->alignDirectional = null;

        return $c;
    }

    /**
     * 声明方向化对齐（`start`/`end` 按书写方向解析）。
     *
     * @internal 由 `WidgetModifiers::alignContent(AlignmentDirectional)` 写入
     */
    public function withContentAlignDirectional(AlignmentDirectional $align): self
    {
        $c = clone $this;
        $c->alignDirectional = $align;
        $c->align = null;

        return $c;
    }

    /**
     * 把方向化声明解析成物理值（方向化字段清空）；没有方向化声明返回 `$this`。
     *
     * @internal 只由 `Element::syncBox()` 在 `setMods()` 前调
     */
    public function resolveDirection(TextDirection $direction): self
    {
        if ($this->padDirectional === null && $this->alignDirectional === null) {
            return $this;
        }
        $c = clone $this;
        if ($c->padDirectional !== null) {
            $insets = $c->padDirectional->resolve($direction);
            $c->padLeft = $insets->left;
            $c->padTop = $insets->top;
            $c->padRight = $insets->right;
            $c->padBottom = $insets->bottom;
            $c->padDirectional = null;
        }
        if ($c->alignDirectional !== null) {
            $c->align = $c->alignDirectional->resolve($direction);
            $c->alignDirectional = null;
        }

        return $c;
    }

    public function withCompose(float $opacity, float $dx, float $dy): self
    {
        $c = clone $this;
        $c->opacity = $opacity;
        $c->translateX = $dx;
        $c->translateY = $dy;

        return $c;
    }

    public function withOpacity(float $opacity): self
    {
        $c = clone $this;
        $c->opacity = $opacity;

        return $c;
    }

    public function withTranslate(float $dx, float $dy): self
    {
        $c = clone $this;
        $c->translateX = $dx;
        $c->translateY = $dy;

        return $c;
    }

    public function withDisabled(bool $on): self
    {
        $c = clone $this;
        $c->disabled = $on;

        return $c;
    }

    public function withInert(bool $on): self
    {
        $c = clone $this;
        $c->inert = $on;

        return $c;
    }

    /**
     * 禁用时不统一变淡——控件自己会画禁用外观。
     * 只由 Element::syncBox() 调（paintsDisabledLook() 声明处），应用不该直接调：
     * 它答"框架要不要替这控件变淡"，不是"这控件禁不禁用"（那是 withDisabled）。
     */
    public function withoutDim(): self
    {
        // 本来就是"不变淡"⇒ 原样返回：保住实例身份，`setMods()` 才能整段跳过。
        // 自绘禁用外观的控件每帧都被 `Element::syncBox()` 走一次这条路。
        if (!$this->dim) {
            return $this;
        }

        $c = clone $this;
        $c->dim = false;

        return $c;
    }

    public function withClip(bool $clip): self
    {
        $c = clone $this;
        $c->clip = $clip;

        return $c;
    }

    public function withRepaintBoundary(bool $on): self
    {
        $c = clone $this;
        $c->repaintBoundary = $on;

        return $c;
    }

    public function withGrow(int $grow): self
    {
        $c = clone $this;
        $c->grow = $grow;

        return $c;
    }

    public function withShrink(int $shrink): self
    {
        $c = clone $this;
        $c->shrink = $shrink;

        return $c;
    }

    public function withBasis(float $basis): self
    {
        $c = clone $this;
        $c->basis = $basis;

        return $c;
    }

    public function withAlignSelf(?FlexAlign $alignSelf): self
    {
        $c = clone $this;
        $c->alignSelf = $alignSelf;

        return $c;
    }

    /**
     * 声明某一边的层叠定位（Positioned 的字段形态）。
     * 一个方法 + 边序常量，而不是四个 withInsetLeft()：四条边是同一概念的四分量
     * （与 withPadding 打包同理），分四方法会让"设了哪几边"在完整性表里占四行。
     * 常量序与 CSS 一致（left/top/right/bottom）。
     * 非法边序响亮失败：静默忽略会表现为 Positioned::right(8) 没生效。
     */
    public function withInset(int $side, float $value): self
    {
        if ($side < self::INSET_LEFT || $side > self::INSET_BOTTOM) {
            Errors::report(sprintf('Modifier：层叠定位的边序必须是 0..3（left/top/right/bottom），收到 %d', $side));
        }

        $c = clone $this;
        if ($side === self::INSET_LEFT) {
            $c->insetLeft = $value;
        } elseif ($side === self::INSET_TOP) {
            $c->insetTop = $value;
        } elseif ($side === self::INSET_RIGHT) {
            $c->insetRight = $value;
        } else {
            $c->insetBottom = $value;
        }

        return $c;
    }
}
