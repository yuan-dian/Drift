<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Core\Readable;

/**
 * 把一个**读点**绑成一棵可独立重建的子树。
 *
 * ```php
 * // 页面上"已选 N 项"这一行：只有它跟着选择集重建，表格不动
 * Bind::make(fn (BuildContext $ctx): Widget => Text::make('已选 ' . $this->selection->get()->count() . ' 项'))
 *
 * // 需要在 build 上下文里取主题色时，同一个闭包就能拿到 $ctx
 * Bind::make(fn (BuildContext $ctx): Widget => Row::make()
 *     ->background($ctx->color(StatusTone::Error->surfaceToken()))
 *     ->children([Text::make($this->store->error())]))
 * ```
 *
 * ## 什么时候需要它
 *
 * `State` 的 `build()` 里读 `Cell` / `Computed` 就已经会自动重建了 —— 粒度是
 * **那个 State 的整棵子树**（页面级）。`Bind` 把粒度收窄到**它自己这一层**：
 * 读一个格子、只重跑这一小段。
 *
 * | 写法 | 粒度 | 用在哪 |
 * |---|---|---|
 * | 页面 `build()` 里直接 `get()` | 整页 | 默认；状态少、页面小 |
 * | `Bind::make(fn ($ctx) => …)` | 这一段 | 热点，且要主题色 |
 * | `Bind::of($src, $this->panel(...))` | 这一段 | 热点，源是 `Readable` |
 * | `Bind::on($store->name(...), $this->panel(...))` | 这一段 | 热点，源是 Store 的**读方法** |
 *
 * ★ **`of` 与 `on` 的分界**：能拿到 `Readable` 就用 `of`；Store 只导出返回值
 *   （`authLabel(): string`）就用 `on` —— 后者不必为了订阅去改 Store 的公开面。
 * ★ **闭包用方法引用**（`$this->panel(...)`）：读点只剩一行，且回调可单测。
 *   方法引用绑 `$this`，卸载时由 {@see self::releaseBuilder()} 断开。
 *
 * ★ **`make` 的 builder 收一个 `BuildContext`**：与 `build()` / `LayoutBuilder` 同一
 *   条约定，主题只在 ctx 上。只映射值的读点用 `of` —— 它不收 ctx，也就没有占位形参。
 * ★ **不需要手写切片**：`Bind` 里的 builder 读了什么就依赖什么，依赖由框架采集
 *   给出（漏写依赖这个失效模式不存在）。
 * ★ **壳是 Element，不是盒**：`Bind` 走 `build()`，自己不产盒、不加边距 ——
 *   排版由子树决定（与 `LayoutBuilder` 同一条约定）。多一个 Element 约 0.45µs/帧，
 *   拿它换"只重建一格"是划算的；不需要细粒度就别包。
 * ★ **别在 builder 里写格子**：build 期写会从当帧活锁成每帧重建（`Cell::set()`
 *   当场报 `E-FLUSH-CYCLE`）。
 * ★ **每个 Element 拿一份描述副本**：卸载释放 builder 只能改私有副本，不能改用户复用的模板。
 *
 * @api
 */
final class Bind extends StatefulWidget
{
    /** @var \Closure(): Widget|\Closure(BuildContext): Widget */
    private \Closure $builder;

    /** builder 是否收 `BuildContext`：`of` 的映射不需要，就不给它占位形参 */
    private bool $wantsContext;

    private function __construct(\Closure $builder, bool $wantsContext)
    {
        $this->builder = $builder;
        $this->wantsContext = $wantsContext;

        parent::__construct();
    }

    /** @param \Closure(BuildContext): Widget $builder */
    public static function make(\Closure $builder): self
    {
        return new self($builder, true);
    }

    /**
     * 值的映射：`$map` **只收值**（1 个形参）。
     *
     * ```php
     * Bind::of($this->rows, fn (array $rows): Widget => Text::make('已选 ' . \count($rows) . ' 项'))
     * Bind::of($store->flow(), $this->flowPanel(...))   // 具名方法比匿名闭包好测试
     * ```
     *
     * ★ 形参个数**固定**：AOT 按声明校验实参，多传即 Fatal（{@see \Drift\Dev\Lint\Rules\CallbackArity}）。
     *   要 `BuildContext` 用 {@see self::ofCtx()}，别在这里写第二个参数。
     * ★ 读仍在 build 期发生 ⇒ 依赖由基座采集，本类不挂订阅、不缓存。
     * ★ 不做类型检查：`Readable::get()` 是 `mixed`，标注写错在 `$map` 调用处**响亮**失败。
     *
     * @param \Closure(mixed): Widget $map
     */
    public static function of(Readable $source, \Closure $map): self
    {
        return new self(static fn (): Widget => $map($source->get()), false);
    }

    /**
     * 同 {@see self::of()}，`$map` 多收一个 `BuildContext`（主题色 / 语言解析）。
     *
     * ★ 两个入口而不是"按 arity 自动判断"：反射在 AOT 下不可用，且实参个数必须与声明一致。
     *
     * @param \Closure(mixed, BuildContext): Widget $map
     */
    public static function ofCtx(Readable $source, \Closure $map): self
    {
        return new self(static fn (BuildContext $ctx): Widget => $map($source->get(), $ctx), true);
    }

    /**
     * 读函数的映射：`$read` 是**零参可调用**，在 build 期被调用 ⇒ 它内部读的
     * `Cell` / `Computed` 照常被采集，订阅与 {@see self::of()} 完全一致。
     *
     * ```php
     * // Store 只导出返回值（`authLabel(): string`）时，不必为 UI 改成导出 Cell
     * Bind::on($this->login->authLabel(...), $this->authNote(...))
     * ```
     *
     * ★ `of` 收**源**、`on` 收**读函数**，不合并成联合类型：合并后 IDE 只提示
     *   `Readable|callable`，而 `callable` 在 AOT 下的降级形态没验过。
     * ★ `$read` 和方法引用是同一条持有链，卸载时随 builder 一起释放
     *   （{@see self::releaseBuilder()}）—— 别把它另存到别处。
     *
     * @param callable(): mixed $read
     * @param \Closure(mixed): Widget $map
     */
    public static function on(callable $read, \Closure $map): self
    {
        $readFn = \Closure::fromCallable($read);

        return new self(static fn (): Widget => $map($readFn()), false);
    }

    /** @internal 只有 `BindState::build()` 调；按它决定传 0 个还是 1 个实参 */
    public function wantsContext(): bool
    {
        return $this->wantsContext;
    }

    /**
     * 卸载时释放 builder，打破「Widget → 闭包 → 页面」的持有链。
     *
     * ★ 方法引用（`$this->panel(...)`）与 `fn () => $this->…` 都绑 `$this`；不释放的话
     *   页面对象图会拖到 shutdown 才析构，引擎最后一步会以非 0 退出（探针判据 ⑤）。
     * ★ 只应改 Element 的私有副本（见 {@see self::copyForElement()}）。
     *
     * @internal 只有 `BindState::dispose()` 调
     */
    public function releaseBuilder(): void
    {
        $this->builder = static fn (): Widget => SizedBox::zero();
        $this->wantsContext = false;
    }

    /** @internal 只有 `BindState::build()` 调 */
    public function builderClosure(): \Closure
    {
        return $this->builder;
    }

    /**
     * builder 必须在卸载时断开；给 Element 一份私有副本，
     * 这样同一 Bind 挂两处时释放一处不会影响另一处。
     *
     * @internal
     */
    public function copyForElement(): Widget
    {
        $this->seal();
        return clone $this;
    }

    public function createState(): State
    {
        return new BindState();
    }
}
