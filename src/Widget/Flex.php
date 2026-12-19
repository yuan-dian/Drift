<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Geometry\EdgeInsets;
use Drift\Geometry\EdgeInsetsDirectional;
use Drift\Geometry\FlexAlign;
use Drift\Geometry\MainAlign;
use Drift\Geometry\TextDirection;
use Drift\Layout\Overflow;
use Drift\Layout\RenderBox;
use Drift\Layout\RenderFlex;

/**
 * `Column` / `Row` 的共同基座 —— 差别只有一个方向布尔（§13.1 的 `RenderFlex`）。
 *
 * ★ **继承而非两份拷贝**：两个类的糖方法必须逐字相同，抄两份必然漂移
 *   （GUI 仓的教训）。也不用 trait 共享 —— §15.7 纪律：trait 混入多个类在 AOT 下
 *   展开成什么没验过，继承已验。
 *
 * ★ **结构节点**：布局在 `RenderFlex`，修饰走 `Widget` 基类字段，两者由
 *   `Element::syncBox()` 汇到同一个盒。
 *
 * @api
 */
abstract class Flex extends MultiChildRenderObjectWidget
{
    /** @var list<Widget> */
    protected array $children = [];
    protected float $spacing = 0.0;
    protected EdgeInsets $padding;
    protected ?EdgeInsetsDirectional $paddingDir = null;
    protected FlexAlign $cross = FlexAlign::Start;

    /**
     * 主轴剩余空间的落位。默认 `Start` —— 与没有这个字段时的排布逐像素一致。
     * ★ 不是 `grow` 的替代：`grow` 是"占剩余"，`main` 是"剩余没人要时放哪里"。
     *   有 `grow` 子时剩余已被分光，`main` 自然退化为什么都不做。
     */
    protected MainAlign $main = MainAlign::Start;

    /**
     * C5：会超的容器必须**显式声明**。默认 Report 而不是 Clip —— 溢出在这种容器上
     * 几乎总是布局错误，静默裁剪让错误活到用户面前（G2 绝不静默）。要裁剪就
     * 明确写 `->overflow(Overflow::Clip)`。
     */
    protected Overflow $overflow = Overflow::Report;

    protected function __construct()
    {
        parent::__construct();
        $this->padding = EdgeInsets::zero();
    }

    /** true = `Column`（主轴竖）；false = `Row`（主轴横） */
    abstract protected function isVertical(): bool;

    /** @param list<Widget> $children */
    public function children(array $children): static
    {
        $this->mutate();
        $this->children = $children;

        return $this;
    }

    /**
     * `make` 的落地：构造入口与链式走**同一份**实现，抄两份必然漂移。
     *
     * 构造只收骨架（子 + 主轴间距）；对齐 / 内距 / 溢出留在链上 —— 那些是调参，
     * 而且链上方法有 `@deprecated` 通道，参数名没有（PHP 不能给参数起别名）。
     *
     * @param list<Widget> $children
     */
    protected function configure(array $children, float $spacing): static
    {
        return $this->children($children)->spacing($spacing);
    }

    /** 主轴相邻子的间距（不含 padding） */
    public function spacing(float $value): static
    {
        $this->mutate();
        $this->spacing = $value;

        return $this;
    }

    public function padding(EdgeInsets|EdgeInsetsDirectional $value): static
    {
        $this->mutate();
        if ($value instanceof EdgeInsetsDirectional) {
            $this->paddingDir = $value;
            $this->padding = EdgeInsets::zero();
        } else {
            $this->padding = $value;
            $this->paddingDir = null;
        }

        return $this;
    }

    /** 四边同值的便捷写法 —— 几何面，不是盒样式（§15.7） */
    public function paddingAll(float $value): static
    {
        return $this->padding(EdgeInsets::all($value));
    }

    public function cross(FlexAlign $value): static
    {
        $this->mutate();
        $this->cross = $value;

        return $this;
    }

    /**
     * 主轴对齐（剩余空间放哪里）。
     *
     * ```php
     * Row::make()->main(MainAlign::SpaceBetween)   // 左右贴边、间隙均分
     * Column::make()->main(MainAlign::Center)      // 内容竖向居中
     * ```
     *
     * ★ 与 `cross()` 分家是因为两轴的合法值不同（`Stretch` 只在交叉轴、`Space*` 只在
     *   主轴）；合成一个枚举会让每个消费点各写一遍"这个 case 在这里不合法"。
     */
    public function main(MainAlign $value): static
    {
        $this->mutate();
        $this->main = $value;

        return $this;
    }

    public function overflow(Overflow $value): static
    {
        $this->mutate();
        $this->overflow = $value;

        return $this;
    }

    public function createRenderObject(BuildContext $context): RenderBox
    {
        $direction = $context->textDirection();
        $padding = $this->paddingDir !== null ? $this->paddingDir->resolve($direction) : $this->padding;

        return new RenderFlex(
            $this->isVertical(),
            $this->spacing,
            $padding,
            $this->cross,
            $this->overflow,
            $this->main,
            $direction,
        );
    }

    /**
     * 六元配置全同 ⇒ 复用盒；任一项不同交回框架造新盒（配置真变本来就要全排一遍）。
     *
     * 子列表不在这里比：`syncBox()` 时子 Element 还没重建，拿不到新子盒 ——
     * 结构变化由 `MultiChildElement::adoptBoxes()` 发现并标脏。
     *
     * ★ **只认 `RenderFlex` 本身**：`AppBar` 的盒是它的子类（有 `$box` 样式字段），
     *   父类判等看不见子类字段 ⇒ 允许子类复用会把那份配置静默丢掉。
     */
    #[\Override]
    public function updateRenderObject(RenderBox $box, BuildContext $context): bool
    {
        if (\get_class($box) !== RenderFlex::class) {
            return false;
        }

        $direction = $context->textDirection();
        $padding = $this->paddingDir !== null ? $this->paddingDir->resolve($direction) : $this->padding;

        return $box->matchesConfiguration(
            $this->isVertical(),
            $this->spacing,
            $padding,
            $this->cross,
            $this->overflow,
            $this->main,
            $direction,
        );
    }

    /** @return list<Widget> */
    public function buildChildren(BuildContext $context): array
    {
        return $this->children;
    }
}
