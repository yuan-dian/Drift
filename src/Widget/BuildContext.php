<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Rendering\Color;
use Drift\Text\Locale;
use Drift\Text\Messages;
use Drift\Text\Placeholders;
use Drift\Text\TextMetricsProvider;
use Drift\Text\TextRole;
use Drift\Rendering\ColorToken;
use Drift\Rendering\MetricToken;
use Drift\Theme\ThemeData;
use Drift\Theme\ThemeExtension;

/**
 * `build()` 的入参：本次构建所处的渲染环境。
 *
 * ★ 三条边界：只读（无 setter）、无业务数据（否则读值与订阅都能藏在 `$ctx`
 *   后面绕过 dead-subscription 判据）、无向上查找（不做 provider soup）。
 * ★ 语境值（`EnvironmentValues`）不是业务数据：它由组合根注入、整棵子树共享、
 *   没有订阅语义（locale 变了靠根重建，不靠控件自己监听）。Store / ApiClient
 *   这类带订阅的东西仍走构造参数，别塞进来。
 * ★ 响应式两条判据别混用：窗口档位用 `windowSize()`，本层可用空间用
 *   `LayoutBuilder` 的 `BoxConstraints`。`$width` / `$height` 是应用根的窗口约束，
 *   整棵树共用、档内不更新，既不是本容器空间也不该拿来做断点。
 *
 * @api
 */
final readonly class BuildContext
{
    /**
     * 窗口档位：跨档才重建，档内不重建 —— 所以它**永不过期**，而 `$width` 会。
     *
     * @see WindowSize
     */
    private WindowSize $windowSize;

    /** 语境值快照（locale / 消息表 / 应用自定义）；空快照是常态。 */
    private EnvironmentValues $env;

    /**
     * @param float $width  应用根的窗口约束宽（逻辑单位），整棵树共用、档内不更新；
     *        本层可用空间用 `LayoutBuilder`，断点用 `windowSize()`
     * @param float $height 应用根的窗口约束高（同上）
     * @param ThemeData $theme 沿 Element 父链解析后的结果（不是查找入口）
     * @param TextMetricsProvider $metrics 布局确定性的注入点：Widget 问度量不问平台，
     *        所以测试能喂固定度量、golden 能复现
     * @param WindowSize|null $windowSize 不给就按 `$width` 推
     * @param EnvironmentValues|null $env 语境值；不给就是空快照
     */
    public function __construct(
        public float $width,
        public float $height,
        private ThemeData $theme,
        private TextMetricsProvider $metrics,
        ?WindowSize $windowSize = null,
        ?EnvironmentValues $env = null,
    ) {
        $this->windowSize = $windowSize ?? WindowSize::fromWidth($width);
        $this->env = $env ?? EnvironmentValues::empty();
    }

    public function theme(): ThemeData
    {
        return $this->theme;
    }

    /**
     * 窗口档位。响应式布局的**唯一**判据（`$width` 在档内是陈旧的，别拿它做判断）。
     *
     * @api
     */
    public function windowSize(): WindowSize
    {
        return $this->windowSize;
    }

    /**
     * 换窗口尺寸与档位，其余不变。
     *
     * @internal 只有 `Drift\App\Application` 调它 —— 窗口尺寸不是控件能声明的东西。
     */
    public function withWindow(float $width, float $height, WindowSize $windowSize): self
    {
        return new self($width, $height, $this->theme, $this->metrics, $windowSize, $this->env);
    }

    /**
     * 换一份主题，其余不变。
     *
     * @internal 只有 `ThemeScope`（面覆盖）与 `Application`（换主题下发）调它 ——
     *           Widget 侧不得拿这个方法造自己的主题（那等于让控件自己决定配色）。
     */
    public function withTheme(ThemeData $theme): self
    {
        return new self($this->width, $this->height, $theme, $this->metrics, $this->windowSize, $this->env);
    }

    /**
     * 换一份语境值快照，其余不变。
     *
     * @internal 只有 `EnvironmentScope`（面覆盖）调它。根注入不走这里 ——
     *           `AppShell` 建根 `BuildContext` 时直接传构造参数。
     */
    public function withEnv(EnvironmentValues $env): self
    {
        return new self($this->width, $this->height, $this->theme, $this->metrics, $this->windowSize, $env);
    }

    /**
     * 当前语境值快照。
     *
     * @internal `EnvironmentScope` 合并用；Widget 侧读具体值请用 `locale()` / `messages()` / `env()`。
     */
    public function envValues(): EnvironmentValues
    {
        return $this->env;
    }

    /**
     * 取一项语境值；没装 ⇒ `null`。
     *
     * 不是向上查找：值在挂载时已解析进快照，这里只做一次按键。
     *
     * @param class-string $key 用 `Foo::class`，别手拼字符串
     */
    public function env(string $key): ?object
    {
        return $this->env->get($key);
    }

    /**
     * 当前语言；应用没装 i18n ⇒ `null`。
     *
     * 回退策略由调用方定（常见是回退到默认语言再回退到 key）。
     */
    public function locale(): ?Locale
    {
        $locale = $this->env->get(Locale::class);

        return $locale instanceof Locale ? $locale : null;
    }

    /** 当前消息表；应用没装 i18n ⇒ `null`。 */
    public function messages(): ?Messages
    {
        $messages = $this->env->get(Messages::class);

        return $messages instanceof Messages ? $messages : null;
    }

    /**
     * 取一条本地化文案：装了消息表且给了这条 key 就用它，否则用 `$fallback`。
     *
     * ★ 用 `has()` 而不是直接 `translate()`：后者缺条目返回 key 本身（那是给
     *   "漏了翻译"用的可见失败），控件这里要的是**回退自己的默认文案**。这条
     *   判断每个接 i18n 的控件都要写一遍，所以收进 `BuildContext`。
     * ★ `$args` 同时作用于文案与 `$fallback`：没装 i18n 时回退文案里的 `:name`
     *   也要替换，否则界面上直接露出占位符。两支互斥，不会二次替换。
     *
     * @param array<string, int|float|string> $args 占位符 `:name` 的取值
     */
    public function text(string $key, string $fallback, array $args = []): string
    {
        $messages = $this->messages();

        if ($messages !== null && $messages->has($key)) {
            return $messages->translate($key, $args);
        }

        return Placeholders::apply($fallback, $args);
    }

    public function metrics(): TextMetricsProvider
    {
        return $this->metrics;
    }

    public function color(ColorToken $token): Color
    {
        return $this->theme->color($token);
    }

    public function metric(MetricToken $token): float
    {
        return $this->theme->metric($token);
    }

    /**
     * 文本语义角色 → 字号 / 颜色（`Text` / `Button` 的标签都走这里）。
     * `BuildContext` 是 Widget 层唯一被允许碰主题的入口；控件自己 `new ThemeData`
     * 会让 Widget → Theme 变成架构依赖，而不是一次取值。
     */
    public function textSize(TextRole $role): float
    {
        return $this->theme->textSize($role);
    }

    public function textColor(TextRole $role): Color
    {
        return $this->theme->textColor($role);
    }

    /**
     * 取应用侧自定义 token（对标 Flutter `Theme.of(ctx).extension<T>()`）。
     *
     * ★ 不是向上查找：值已在 `theme()` 里解析完，这里只做一次按键读取。
     *   参数只接受 `Foo::class` 这种编译期常量，别手拼字符串。
     */
    public function extension(string $class): ?ThemeExtension
    {
        return $this->theme->extension($class);
    }
}
