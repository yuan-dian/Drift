<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Text;

use Drift\App\Application;
use Drift\Dev\Smoke\Frame\SurfaceProbe;
use Drift\Dev\Tests\Support\HeadlessPlatform;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Input\ThemeChangedEvent;
use Drift\Text\ArrayMessages;
use Drift\Text\Locale;
use Drift\Text\LocaleNegotiator;
use Drift\Text\Messages;
use Drift\Widget\BuildContext;
use Drift\Widget\Element;
use Drift\Widget\EnvironmentValues;
use Drift\Widget\StatelessWidget;
use Drift\Widget\Text;
use Drift\Widget\Widget;

/**
 * 换语言 ⇒ 已挂载的树**真的换表**（与主题切换同一条下发路径）。
 *
 * 两条判据：① `setEnvironment()` 之后子层重画出新语言的文案（只换根不算）；
 * ② 语境值没变时下发**不重建**（`with*()` 按身份短路 —— 这条咬的是"每次都造
 * 新 `BuildContext`"那个静默性能坑）。
 */
final class LocaleSwitchTest extends SmokeTestCase
{
    public function testSetEnvironmentRewritesMountedTree(): void
    {
        $app = new BilingualApplication();
        $app->attach(new SurfaceProbe(), BoxConstraints::loose(new Size(300.0, 200.0)));

        check('语言 · 挂载后按应用表出中文', $this->label($app) === '关闭', $this->label($app));
        check('语言 · 根 context 拿到应用快照', $app->root()?->context()->locale()?->tag === 'zh-CN');

        $app->setEnvironment(EnvironmentValues::of(new Locale('en')));

        // 应用表里没有这条 ⇒ 由框架随包 en 表补上（应用没写过「关闭」这个字符串）
        check('语言 · setEnvironment 后已挂载的树按随包表重画', $this->label($app) === 'Close', $this->label($app));
        check('语言 · 子层 context 也换了（递归下发，不是只换根）', $this->labelLocale($app) === 'en');

        $app->setEnvironment(EnvironmentValues::of(new Locale('zh-CN')));
        check('语言 · 切回中文（回退源码默认文案）', $this->label($app) === '关闭', $this->label($app));

        $this->flushChecks();
    }

    public function testUnchangedEnvironmentDoesNotRebuild(): void
    {
        $app = new BilingualApplication();
        $app->attach(new SurfaceProbe(), BoxConstraints::loose(new Size(300.0, 200.0)));

        $builds = $app->builds;
        $app->setEnvironment($app->environmentValues());
        check('语言 · 同一份快照重复下发不重建', $app->builds === $builds, (string) $app->builds);

        // 主题事件但主题没变：语境值也没变 ⇒ 两个旋钮都短路，一次重建都不该发生
        $app->dispatchInput(new ThemeChangedEvent());
        check('语言 · 主题事件没改主题 ⇒ 不重建', $app->builds === $builds, (string) $app->builds);

        $app->setEnvironment(EnvironmentValues::of(new Locale('en')));
        check('语言 · 真换了才重建', $app->builds === $builds + 1, (string) $app->builds);

        $this->flushChecks();
    }

    /**
     * 协商结果一路走到已挂载的树：平台偏好 → `LocaleNegotiator` → 快照 → 框架随包表。
     *
     * ★ 用**没有应用表**的应用：这条链验的是框架文案，应用表会把它盖掉。
     */
    public function testNegotiatedLocaleReachesTheTree(): void
    {
        $platform = (new HeadlessPlatform())->withUiLanguages(['en-GB', 'zh-CN']);
        $locale = LocaleNegotiator::negotiate(['zh-CN', 'en'], $platform->uiLanguages());

        $app = new BareLocaleApplication();
        $app->attach(new SurfaceProbe(), BoxConstraints::loose(new Size(300.0, 200.0)));
        check('协商 · 挂载前是中文缺省（对照）', $this->label($app) === '关闭', $this->label($app));

        $app->setEnvironment(EnvironmentValues::of($locale ?? new Locale('zh-CN')));

        check('协商 · 系统 en-GB ⇒ en ⇒ 框架文案出英文', $this->label($app) === 'Close', $this->label($app));

        $this->flushChecks();
    }

    private function label(Application $app): string
    {
        $text = findElement($app->root(), static fn(Element $e): bool => $e->widget() instanceof Text)?->widget();

        return $text instanceof Text ? $text->content() : '?';
    }

    private function labelLocale(Application $app): string
    {
        $text = findElement($app->root(), static fn(Element $e): bool => $e->widget() instanceof Text);

        return $text?->context()->locale()?->tag ?? '?';
    }
}

/** 只读语境值的一屏：无状态节点 ⇒ 换环境时立即重建（不必等帧末 settle）。 */
final class LocaleLabel extends StatelessWidget
{
    public function __construct(private readonly \Closure $onBuild)
    {
        parent::__construct();
    }

    public function build(BuildContext $ctx): Widget
    {
        ($this->onBuild)();

        return Text::make($ctx->text('modal.close', '关闭'));
    }
}

/** 装了一门语言的应用：应用表只翻自己的键，框架文案留给随包表。 */
final class BilingualApplication extends Application
{
    /** `build()` 次数 —— "没变不重建"的观测面 */
    public int $builds = 0;

    public function __construct()
    {
        parent::__construct();

        // ★ 构造期装一次并**缓存**：`withEnv()` 按快照身份判等，每次现造一份会让
        //   "没变"永远判不出来（`setEnvironment()` 的幂等也就没了）。
        $this->setEnvironment(EnvironmentValues::of(new Locale('zh-CN'))
            ->withKey(Messages::class, new ArrayMessages(['modal.close' => '关闭'])));
    }

    public function buildRoot(): Widget
    {
        return new LocaleLabel(function (): void {
            $this->builds++;
        });
    }
}

/** 没有应用表的应用：框架文案只能靠随包表（应用表会把它盖掉）。 */
final class BareLocaleApplication extends Application
{
    public function __construct()
    {
        parent::__construct();

        $this->setEnvironment(EnvironmentValues::of(new Locale('zh-CN')));
    }

    public function buildRoot(): Widget
    {
        return new LocaleLabel(static function (): void {
        });
    }
}
