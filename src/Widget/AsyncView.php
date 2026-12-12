<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Core\Readable;

/**
 * 异步四态视图：把 `AsyncValue::fold()` 的四支收成一个控件。
 *
 * ```php
 * AsyncView::of($store->page(), fn (AsyncValue $v): Widget => $this->rows($v))
 *     ->error(fn (AsyncValue $v): Widget => RetryCard::make($v->message()));
 * ```
 *
 * ★ **它是 Widget，不是 Widget 工厂**：`build()` 里读源 ⇒ 依赖采集与订阅由基座
 *   `State` 统一做、只重建这一段。早先的 `widget()` 返回一个内部 `Bind`，等于同一
 *   件事多一层闭包 + 一层 Element，且调用点必须记得收尾。`widget()` 保留为
 *   `return $this` 的兼容别名。
 * ★ **`StatefulWidget` 而不是 `StatelessWidget`**：后者没有重进入口，`build()` 里
 *   的读**不订阅**（`Tracker` 只在 `State::build()` 里开帧）⇒ 值变了永远不重建。
 *   这与 `TabView` / `TreeView` 的处境不同：它们的入参由父 `State` 传进来。
 * ★ `data` 支必须给：载荷类型只有调用方知道，框架猜不出来。其余三支有可用默认，
 *   但默认不是空白 —— 四态任何一态都必须有内容，`fold()` 的穷尽性由它守住。
 * ★ 源收 `Readable` 而不是 `AsyncValue`：`get()` 发生在 build 期，读即订阅；
 *   传值会让页面自己建一条订阅，等于把 A19 再实现一遍。
 * ★ 刷新中走 `data` 支的规则不在本类：那是 `AsyncValue::fold()` 的契约，重复一份必漂。
 * ★ 源返回错类型可降级 ⇒ 一条诊断 + 可见错误文本，不 abort。
 * ★ 三支的默认文案按 `BuildContext` 的语言解析（键见 `docs/guides/text-and-theme.md`），
 *   所以默认支在 build 期现造，不在构造期定型。
 * ★ 本类**不产盒** ⇒ 套 `padding()` / `width()` 会响亮失败（`Element::syncBox()` 的
 *   既有判据）。要内距请包 `Padding`，要尺寸请包 `SizedBox` 或套在 `Expanded` 里。
 *
 * @api
 */
final class AsyncView extends StatefulWidget
{
    /** @var \Closure(AsyncValue): Widget|null  null = 用内置文案（按 ctx 的语言解析） */
    private ?\Closure $idle = null;
    /** @var \Closure(AsyncValue): Widget|null */
    private ?\Closure $loading = null;
    /** @var \Closure(AsyncValue): Widget|null */
    private ?\Closure $error = null;

    /** error 默认支的重试动作；null = 错误态只显示消息，不画重试按钮 */
    private ?\Closure $retry = null;

    /** @param \Closure(AsyncValue): Widget $data */
    private function __construct(
        private readonly Readable $source,
        private readonly \Closure $data,
    ) {
        parent::__construct();
    }

    /** @param \Closure(AsyncValue): Widget $data */
    public static function of(Readable $source, \Closure $data): self
    {
        return new self($source, $data);
    }

    /**
     * 给 error 默认支装一个"重试"按钮 —— 省掉每个异步页重抄 `Center(Column(错误+按钮))`。
     *
     * ★ 只在没显式覆写 `error()` 时生效：调用方给了定制 error 支就尊重它（分页页
     *   要在失败时保留旧行，那个形状框架猜不到）。`retryOn()` 与 `error()` 的先后
     *   顺序不敏感 —— 默认值在 build 期才定型。
     * ★ 动作是 0 参闭包（`Button::onPressed` 的约定）；读 running 态的门控由调用方
     *   在闭包外决定不了，故本按钮不自带 enabled——重试调用方自己判重入。
     *
     * @param \Closure(): void $action
     */
    public function retryOn(\Closure $action): self
    {
        $this->mutate();
        $this->retry = $action;

        return $this;
    }

    /** @param \Closure(AsyncValue): Widget $builder */
    public function idle(\Closure $builder): self
    {
        $this->mutate();
        $this->idle = $builder;

        return $this;
    }

    /** @param \Closure(AsyncValue): Widget $builder */
    public function loading(\Closure $builder): self
    {
        $this->mutate();
        $this->loading = $builder;

        return $this;
    }

    /** @param \Closure(AsyncValue): Widget $builder */
    public function error(\Closure $builder): self
    {
        $this->mutate();
        $this->error = $builder;

        return $this;
    }

    /**
     * 兼容别名：`AsyncView` 现在是真 Widget，直接挂即可。
     *
     * @deprecated 直接把 `AsyncView` 当子控件传；保留它只为不破坏既有调用点。
     */
    public function widget(): Widget
    {
        return $this;
    }

    /** @internal 只有 `AsyncViewState::build()` 读 */
    public function source(): Readable
    {
        return $this->source;
    }

    /** @internal 只有 `AsyncViewState::build()` 读 */
    public function dataBuilder(): \Closure
    {
        return $this->data;
    }

    /** @internal 只有 `AsyncViewState::build()` 读 */
    public function idleBuilder(): ?\Closure
    {
        return $this->idle;
    }

    /** @internal 只有 `AsyncViewState::build()` 读 */
    public function loadingBuilder(): ?\Closure
    {
        return $this->loading;
    }

    /** @internal 只有 `AsyncViewState::build()` 读 */
    public function errorBuilder(): ?\Closure
    {
        return $this->error;
    }

    /** @internal 只有 `AsyncViewState::build()` 读 */
    public function retryAction(): ?\Closure
    {
        return $this->retry;
    }

    public function createState(): State
    {
        return new AsyncViewState();
    }
}
