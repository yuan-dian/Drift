<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Errors;
use Drift\Geometry\EdgeInsets;
use Drift\Input\CursorShape;
use Drift\Input\FocusNode;
use Drift\Rendering\Color;
use Drift\Rendering\Modifier;
use Drift\Widget\Interaction\InteractionSpec;
use Drift\Widget\Semantics\SemanticsSpec;
use Drift\Widget\Traits\WidgetFocus;
use Drift\Widget\Traits\WidgetInteraction;
use Drift\Widget\Traits\WidgetModifiers;
use Drift\Widget\Traits\WidgetSemantics;

/**
 * 所有控件的根基类。
 * fluent-first：全部 API 活在同一个类上，链式方法以 `mutate()` 开头、`return $this` 收尾。
 * 挂载时 Element 调 `seal()` 封存，封存后再写 ⇒ Fatal。
 * @api
 */
abstract class Widget
{
    // ── 四个能力面（修饰 / 焦点 / 交互 / 语义，由 trait 合入，仍是 `Widget` 的实例方法）──

    use WidgetModifiers;

    use WidgetFocus;

    use WidgetInteraction;

    use WidgetSemantics;

    /** @internal 0 = 可配置（构建期）；1 = 已封存（挂载后） */
    private int $sealed = 0;

    /**
     * 修饰字段的集合（padding / 尺寸 / 背景 / 边框 / 圆角 / 阴影 / 合成 / 弹性意图）。
     * **永远非空**（构造器里 `new Modifier()`）：`Element::syncBox()` 无条件把它递给盒，
     *   调用方不必判空。修饰是**声明**，与 `cursor()` / `focusOrder()` 同一层。
     */
    private Modifier $mods;

    /** @internal null = 无 Key ⇒ diff 身份由位置决定 */
    private ?Key $key = null;

    /** @internal null = 未声明焦点（不可聚焦 / 用文档序） */
    private ?FocusNode $focus = null;

    /** @internal null = 未声明光标形状（继承命中链上更近的祖先） */
    private ?CursorShape $cursor = null;

    /** @internal 本控件是否**天然可聚焦**（输入控件在构造器里声明） */
    private bool $focusable = false;

    /**
     * 交互声明（拖动 / 悬停 / 捕获 / 键盘 / 提示 / 浮层）。
     * **永远非空**（构造器里取共享空实例）：输入路由与浮层管理无条件读它，不必判空。
     */
    private InteractionSpec $interaction;

    /**
     * 语义声明（角色 / 名字 / 值 / 状态）。
     * `null` = 没声明任何语义 —— 没声明就不建语义节点，所以也不必先付 12 个字段。
     */
    private ?SemanticsSpec $sem = null;

    /**
     * ★ 子类必须调 `parent::__construct()`。
     * @api
     */
    public function __construct()
    {
        // 共享的空实例（不是每次 new）：没碰过修饰的控件在相邻两帧拿到**同一个对象**
        // ⇒ `RenderBox::setMods()` 能整段 O(1) 跳过。见 `Modifier::empty()`。
        $this->mods = Modifier::empty();
        // 同一条纪律：没接过交互的控件共用一份空声明（写侧 clone 后改副本）。
        $this->interaction = InteractionSpec::none();
    }

    /**
     * ★ 克隆 = 复制一份**可再配置的描述** ⇒ 封存位必须归零。
     * `$sealed` 是 `private int`，`clone` 会连它一起复制 ⇒ 克隆已挂载（已封存）的
     *   Widget，`->padding(...)` 里的 `mutate()` 会直接 Fatal。任何"**包一层**"的
     *   包装器都要 `clone $child` 再贴自己的东西，否则共享引用漏给另一处。
     * @internal
     */
    public function __clone()
    {
        $this->sealed = 0;
    }

    /**
     * 给本控件一个跨位置稳定的身份。
     * 不给 ⇒ 身份由在 `children([...])` 里的位置决定；给了 ⇒ 重排也能保住 `State`。
     * `Each` 的 key 是**必填**的，因为列表重排最需要它。
     * @api
     */
    public function key(string|int $value): static
    {
        $this->mutate();
        $this->key = new Key($value);

        return $this;
    }

    /**
     * 子层拿到的渲染环境。
     * 默认原样递下去。**只有"面覆盖"型节点才覆写**（`ThemeScope` 换主题、
     * `EnvironmentScope` 换语境值）。
     * 签名收 `BuildContext` 而不是具体主题类型；`src/Widget/BuildContext.php` 是
     * `Widget → Theme` 唯一的文件级例外（见 `DependencyDirection::FILE_EXCEPTIONS`）。
     * @internal Element 挂载 / 更新时调它，用户不需要。
     */
    public function childContext(BuildContext $context): BuildContext
    {
        return $context;
    }

    /**
     * 造 Element —— **唯一入口**。
     * 收口成一处 `instanceof`，而不是让每个控件子类各写一遍 `return new
     *   XxxElement($this)`（漏抄不会报错，只会静默走错元素类型）。要特殊元素的（容器）可覆写。
     * @internal 用户不该自己 new Element。
     */
    public function createElement(): Element
    {
        return $this instanceof StatefulWidget
            ? new StatefulElement($this)
            : new StatelessElement($this);
    }

    /**
     * 交给 Element 的描述副本。默认零拷贝；`Bind` 覆盖它 —— 卸载释放 builder
     * 只能改元素私有副本，不能改用户可能复用的模板。
     *
     * @internal
     */
    public function copyForElement(): Widget
    {
        return $this;
    }

    /**
     * diff 用的身份：`null` = 由位置决定。
     * @internal Element 调和时读它，用户不需要（给了 Key 就已经生效）。
     */
    public function identity(): ?Key
    {
        return $this->key;
    }

    /**
     * 挂载时由 Element 调用：把描述封存为不可变。
     * 幂等 —— 同一实例复用到多处是**合法**的（Widget 是纯描述，各处各有自己的
     *   Element），所以这里不做 owner 校验。`Column::make()->children([$t, $t])` 合法。
     * @internal 不进公共面：用户不需要它，"挂载时自动封存"已覆盖全部合法场景。
     */
    final public function seal(): void
    {
        $this->sealed = 1;
    }

    /** @internal */
    final public function isSealed(): bool
    {
        return $this->sealed === 1;
    }

    /**
     * 链式修饰的统一入口 —— 一个口径一个落点，不是每方法各写一遍守卫。
     * 封存后写入 ⇒ 响亮失败（Fatal 级，release 也中止）。
     * 应用自定义 Widget 写自己的链式方法时**必须**调它，否则能绕过封存、在挂载后改字段。
     * @api
     */
    final protected function mutate(): void
    {
        if ($this->sealed === 1) {
            Errors::report('Widget 已封存，禁止再修改：' . static::class);
        }
    }

    // ── 焦点声明 ──────────────────────────────────────────────────────
    // 这三个是**声明**，不是状态："现在谁聚焦"住在 Drift\App\FocusManager。
    //   Widget 挂载后不可变，把可变焦点塞进来会撞纪律。


    // ── 修饰：字段，不是节点 ──────────────────────────────────────────
    // 全部走同一个 `$this->mods`（值对象，**换新不就地改**）⇒ `Element::syncBox()`
    //   只递一个引用给盒，不必为每个修饰加一条传递路径。
    // 命名上两处刻意避让（撞名是类声明期 Fatal）：`size()` 被字号/尺寸占用 ⇒ 尺寸修饰
    //   叫 `boxSize()`；`center()` 被 `Dock` 槽位占用 ⇒ 居中修饰叫 `centerContent()`。
    // 仍必须覆写的只有两类：`padding`（容器要拿它参与排布数学，塞回 `$mods` 会双份内距）、
    //   `width`/`height`（控件尺寸就是它的语义，如 `Divider` 粗细、`Image` 自然尺寸）。

    /** @internal `Element::syncBox()` 递它；永远非空 */
    public function mods(): Modifier
    {
        return $this->mods;
    }

    /**
     * 本控件展开出的子控件（`ProxyElement` 的唯一输入）。
     * 新控件覆写自己的方法即可（不必回头改 `ProxyElement`）。
     * 默认 `[]`：容器控件（`Column` / `Row` / `Dock`）走各自的 Element，不经过这里。
     * @internal `ProxyElement` 调；应用侧不该用
     * @return list<Widget>
     */
    public function expandChildren(): array
    {
        return [];
    }


}
