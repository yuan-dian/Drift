<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\App\Io\IoPoller;
use Drift\App\Restoration\RestorationBucket;
use Drift\App\Restoration\RestorationStore;
use Drift\Commands\CommandRouter;
use Drift\Errors;
use Drift\Input\AcceleratorTable;
use Drift\Platform\Clipboard;
use Drift\Platform\Dialog;
use Drift\Platform\Launcher;
use Drift\Platform\Notifier;
use Drift\Platform\Tray;
use Drift\Text\DeterministicFontManager;
use Drift\Text\DeterministicMetricsProvider;
use Drift\Text\DeterministicShaper;
use Drift\Text\FontCollection;
use Drift\Text\FontLocator;
use Drift\Text\LazyFontCollection;
use Drift\Text\NativeTextShaping;
use Drift\Text\TextMetricsProvider;
use Drift\Text\TtfFace;
use Drift\Theme\ThemeData;

/**
 * 应用作用域：一个进程一份的东西住这里，一个窗口一份的留在 `Application`。
 * 共享的是全局命令表、主题、度量、后台端口、IO 轮询、加速键表。
 * 每个槽惰性建（构造不解析字体、不建线程池），取值只在本类一处，
 * 默认值即"零配置也能跑"那一套（与 `Application` 原默认一致）。
 * 换后端在组合根显式 `setXxx()`，不在子类覆写（可覆写会留下"两个队列"的静默版本）。
 * @api
 */
final class AppScope
{
    /** 全局命令表（`Application` 的 router 以它为父） */
    private ?CommandRouter $commands = null;

    private ?ThemeData $theme = null;

    private ?TextMetricsProvider $metrics = null;

    private ?AcceleratorTable $accelerators = null;

    /** 显式设置的后台端口（`null` + `$taskHostDecided` = 明确不用后台任务） */
    private ?TaskHost $taskHost = null;

    /** 有没有人对 `taskHost` 表过态（`false` ⇒ 用默认的 `SyncTaskHost`） */
    private bool $taskHostDecided = false;

    /** 默认端口：惰性建一次，读 getter 不改变提交策略 */
    private ?TaskHost $defaultTaskHost = null;

    /** 网络图缓存配置；先于 `setTaskHost()` 设置也生效，避免装配顺序静默吃掉配置 */
    private string $imageCacheDir = '';

    private ?\Closure $imageCacheKey = null;

    /** 图片端口实例（本 scope 持有；随 taskHost / 缓存配置重新装配，attach 时绑到本窗管线） */
    private ?ImageAssets $imageAssets = null;

    /** 对话框端口（`null` = 本平台没实现；`Environment` 会据此报 Diagnostic） */
    private ?Dialog $dialog = null;

    /** 剪贴板端口（同上） */
    private ?Clipboard $clipboard = null;

    /** 外部地址打开端口（同上） */
    private ?Launcher $launcher = null;

    /** 托盘图标端口（同上；应用级一份） */
    private ?Tray $tray = null;

    /** 系统通知端口（同上） */
    private ?Notifier $notifier = null;

    /**
     * 托盘菜单项回调（键 = 下发时的 `id`；应用级一份）。
     * 端口只收纯数据，闭包留在这里；壳回灌 id 后由 `AppShell` 查表调用。
     * @var array<int, \Closure|null>
     */
    private array $trayMenuHandlers = [];

    private ?IoPoller $io = null;

    /** 异步 HTTP 门面（一个进程一份；惰性建，含帧内 curl_multi 后端） */
    private ?\Drift\App\Io\AsyncHttp $asyncHttp = null;

    /** 完成事件归属队列（一个进程一份；帧内 curl 与后台任务共用，A185） */
    private ?\Drift\App\Io\SettleQueue $settles = null;

    /** 业务状态恢复（一个进程一份；未装配 ⇒ 不持久化） */
    private ?RestorationStore $restoration = null;

    /** 已登记到本 scope 的窗口数（`enter()` 自增） */
    private int $windows = 0;

    /**
     * 构造只收不可变的那两项（主题 / 加速键表 —— 纯值，给了就定了）。
     * `taskHost` 不进构造器：它有三态（没给 / 给了 null / 给了一个端口），收进
     * `setTaskHost()` 让三态由"调没调过"表达。
     */
    public function __construct(
        ?ThemeData $theme = null,
        ?AcceleratorTable $accelerators = null,
    ) {
        $this->theme = $theme;
        $this->accelerators = $accelerators;
    }

    /** 语义糖：`AppScope::make()` 与 `new AppScope()` 等价 */
    public static function make(): self
    {
        return new self();
    }

    // ── 全局命令表 ──────────────────────────────────────────────────────

    /**
     * 应用级命令表（父表）—— `Application` 构造时以它为父建本窗的 router。
     * $scope->commands()->on('app.quit', new QuitCommand($window));
     * 父链让"注册一次、所有窗口可派发"成立，本窗同名命令就近优先覆盖。
     */
    public function commands(): CommandRouter
    {
        return $this->commands ??= CommandRouter::make();
    }

    // ── 主题 ────────────────────────────────────────────────────────────

    /** 当前主题（未设置 ⇒ `ThemeData::light()`） */
    public function theme(): ThemeData
    {
        return $this->theme ??= ThemeData::light();
    }

    /**
     * 换主题 —— 共享它的每个窗口下一帧都读到新值（`theme()` 是取值口）。
     * 不做广播：平台 `ThemeChangedEvent` 逐窗口投递，本类只负责"值只有一处"。
     */
    public function setTheme(ThemeData $theme): self
    {
        $this->theme = $theme;

        return $this;
    }

    // ── 度量（字体只解析一次）────────────────────────────────────────────

    /**
     * 布局确定性的注入点 —— 整个进程一份。
     * 度量接真字体（`TtfFace` 解析 cmap + hmtx），位图面降级为 `soft` 后端的字形源。
     * `TtfFace` 注册在最前（全字集），位图两面跟在后面服务 TTF 也没有的字。
     * 找不到字体文件 ⇒ 退纯位图（记 Diagnostic，不是静默）。
     * 惰性：构造不碰字体文件，第一次问才解析。
     */
    public function metrics(): TextMetricsProvider
    {
        if ($this->metrics !== null) {
            return $this->metrics;
        }

        $latin = DeterministicFontManager::latinFace();
        $cjk = DeterministicFontManager::cjkFace();

        $manager = new DeterministicFontManager();
        $exe = WorkerProcess::executable();
        $exeDir = $exe === '' ? null : \dirname($exe);
        $fontFiles = FontLocator::fontFiles($exeDir);
        $registered = 0;
        foreach ($fontFiles as $fontPath) {
            $ttf = TtfFace::fromFile($fontPath, [$latin, $cjk], 'sans');
            if ($ttf !== null) {
                $manager->registerFace($ttf);
                if ($ttf->colorFormat() !== null) {
                    $manager->registerFallback($ttf);
                }
                ++$registered;
            }
        }
        if ($registered === 0) {
            Errors::report(
                '没有可用的真实字体文件（包内 fonts/ 与常见系统字体都没命中）⇒ 文本先用内置位图面，缺字时再按需枚举系统字体',
                Errors::DIAGNOSTIC,
            );
        }

        $manager->registerFace($latin);
        $manager->registerFace($cjk);

        // 系统字体面（含 TTC）不在这里同步扫：按字体自带家族名注册供命名家族与样式匹配，
        // 彩色字体（emoji）另挂全局回退链。首次需要命名家族或缺字时才枚举（A322）；
        // 启动时扫全系统字体在本机实测 ~300ms（341 face），是首帧 attach 的大头。
        $base = $manager->collection();
        $collection = new LazyFontCollection(
            static fn(): FontCollection => $base,
            static function () use ($manager, $exeDir, $latin, $cjk): FontCollection {
                foreach (FontLocator::faceFiles($exeDir) as [$fontPath, $faceIndex]) {
                    $ttf = TtfFace::fromFile($fontPath, [$latin, $cjk], null, $faceIndex);
                    if ($ttf !== null) {
                        $manager->registerFace($ttf);
                        if ($ttf->colorFormat() !== null) {
                            $manager->registerFallback($ttf);
                        }
                    }
                }

                return $manager->collection();
            },
        );

        $this->metrics = new DeterministicMetricsProvider(
            $collection,
            \function_exists('drift_text_shape')
                ? new DeterministicShaper(new NativeTextShaping())
                : new DeterministicShaper(),
        );

        return $this->metrics;
    }

    // ── 加速键 ──────────────────────────────────────────────────────────

    /**
     * 加速键表（路由链第 ① 环）。
     * 可以共享：加速键是"按键组合 → 命令名"的声明式映射，不持有窗口状态；
     * 真正的窗口隔离发生在命令派发（`Application::dispatch()`）。
     */
    public function accelerators(): AcceleratorTable
    {
        return $this->accelerators ??= AcceleratorTable::make();
    }

    public function setAccelerators(AcceleratorTable $accelerators): self
    {
        $this->accelerators = $accelerators;

        return $this;
    }

    // ── 后台端口 ────────────────────────────────────────────────────────

    /**
     * 后台执行端口 —— 一个进程一个池。
     *
     * ★ 读它**不改变提交策略**：未表态时惰性建默认 `SyncTaskHost`，显式 `null`
     *   才是"本应用不用后台任务"（`frame()` 整段跳过 drain）。
     */
    public function taskHost(): ?TaskHost
    {
        if ($this->taskHostDecided) {
            return $this->taskHost;
        }

        return $this->defaultTaskHost ??= new SyncTaskHost();
    }

    /**
     * 当前提交策略：默认 `SyncTaskHost`（结果入队、下一帧回贴），显式 `null` =
     * 拒绝，给了端口 = 后台。
     *
     * ★ 默认不再是 `TaskDispatch::sync()`：那会让 `submit()` 在 attach 前后有
     *   两种时序。`sync()` 只用于显式覆盖（`submitWith()`）。
     *
     * @api
     */
    public function dispatch(): TaskDispatch
    {
        $host = $this->taskHost();

        return $host === null ? TaskDispatch::reject() : TaskDispatch::background($host);
    }

    /**
     * 换后端（组合根一行）：`->setTaskHost(new ProcessTaskHost(4))`。
     * ★ 必须在第一个窗口 `attach()` 之前调 —— 端口在 `attach()` 时被 `PumpHost`
     *   取走并缓存，中途换掉会让"入队 / drain"分属两个队列。
     */
    public function setTaskHost(?TaskHost $taskHost): self
    {
        // attach 时 `PumpHost` 已取走端口并缓存；之后换会让入队与 drain 分属两个队列。
        // 装配期错误直接抛 —— 比"静默半套"好查。
        if ($this->windows > 0) {
            throw new \LogicException(
                'AppScope：后台端口必须在第一个窗口 attach() 之前装配 —— '
                . 'attach 时 PumpHost 已取走端口并缓存，之后换会让入队与 drain 分属两个队列',
            );
        }

        $this->taskHost = $taskHost;
        $this->taskHostDecided = true;

        // 异步图片跟着后台端口一起装配 —— 组合根不用多写一行，业务也不用注入服务。
        $this->imageAssets = new ImageAssets($this->taskHost(), $this->imageCacheDir, $this->imageCacheKey);

        // 门面若已惰性建好，更新同一个实例：它持有 host 的快照，不更新会让大请求
        // 继续走旧的 SyncTaskHost（在 UI 线程同步跑阻塞 HTTP）。不换实例 ⇒
        // PumpHost 缓存的引用不分叉（与其 attach 纪律一致）。
        $this->asyncHttp?->setDispatch($this->dispatch());

        return $this;
    }

    /**
     * 装配同 exe 的后台进程池 —— 组合根一行，收掉"取 argv[0] / 建 host / 预热 / 装端口"四步。
     *
     * ★ 四步原先在每个用后台的应用里逐字重抄，且顺序有契约：预热必须在第一个窗口
     *   `attach()` 之前（否则首条任务要等进程启动），`setTaskHost()` 也必须在
     *   `attach()` 之前（端口在那时被 `PumpHost` 取走并缓存）。收在这里，顺序只写一处。
     * ★ 取不到 exe（解释器 / 未给 argv[0]）⇒ `setTaskHost(null)`：本应用不装后台端口，
     *   `submit()` 会给出 rejected Future，不静默起同步 host 掩盖配置问题（见三态）。
     *
     * @param array<string, callable(array<string, mixed>): Job> $registry 名字 → 重建工厂（两侧同一份）
     * @param int $maxWorkers 池上限（默认 1 = 串行；并发页才调大）
     * @param bool $prewarm 是否预热一个 worker（默认 true）
     *
     * @api
     */
    public function useBackgroundJobs(
        array $registry,
        int $maxWorkers = 1,
        bool $prewarm = true,
    ): self {
        $exe = WorkerProcess::executable();
        if ($exe === '') {
            return $this->setTaskHost(null);
        }

        $host = new ProcessTaskHost(
            [$exe, WorkerProcess::SWITCH],
            $registry,
            $maxWorkers,
        );
        if ($prewarm) {
            $host->prewarm();
        }

        return $this->setTaskHost($host);
    }

    /**
     * 网络图缓存：目录 + 签名 URL 的稳定键回调，组合根一行配好。
     *
     * ★ 回调做纯文本变换（剥掉每次都变的签名 query），结果随 Job 参数进 worker；
     *   worker 不用注册同一个回调。必须与 `setTaskHost()` 一样在第一个窗口
     *   `attach()` 之前调；两者顺序无关（装配时统一取 `taskHost()`）。
     */
    public function setImageCache(string $cacheDir = '', ?\Closure $cacheKey = null): self
    {
        if ($this->windows > 0) {
            throw new \LogicException(
                'AppScope：图片缓存必须在第一个窗口 attach() 之前装配 —— 已挂载窗口的图片端口不会重建',
            );
        }

        $this->imageCacheDir = $cacheDir;
        $this->imageCacheKey = $cacheKey;
        $this->imageAssets = new ImageAssets($this->taskHost(), $cacheDir, $cacheKey);

        return $this;
    }

    /**
     * 本 scope 的图片端口（`null` = 还没装配）。
     *
     * @internal `AppShell::attach()` 把它绑到本窗 `Pipeline`；业务用 `Image::make()->asset()`
     */
    public function imageAssets(): ?ImageAssets
    {
        return $this->imageAssets;
    }

    // ── 平台端口 ────────────────────────────────────────────────────────

    /**
     * 对话框端口 —— 一个进程一份。
     *
     * ★ 不进构造器：它在**建窗之前**由组合根从 `Platform::dialog()` 取，而
     *   scope 可能在更早的地方就被 `AppScope::make()` 建好了。三态（没给 /
     *   给了 null / 给了端口）与 `taskHost` 同一个形状，用"调没调过"表达。
     * ★ `null` 不是错误：本平台确实可能没有对话框（X11 的 zenity 缺席），
     *   `Environment` 在第一个消费者出现时才留 Diagnostic。
     */
    public function dialog(): ?Dialog
    {
        return $this->dialog;
    }

    public function setDialog(?Dialog $dialog): self
    {
        $this->dialog = $dialog;

        return $this;
    }

    /** 剪贴板端口 —— 一个进程一份（`CF_UNICODETEXT` 是全局的，分窗口没有意义） */
    public function clipboard(): ?Clipboard
    {
        return $this->clipboard;
    }

    public function setClipboard(?Clipboard $clipboard): self
    {
        $this->clipboard = $clipboard;

        return $this;
    }

    /** 外部地址打开端口 —— 一个进程一份（无窗口状态） */
    public function launcher(): ?Launcher
    {
        return $this->launcher;
    }

    public function setLauncher(?Launcher $launcher): self
    {
        $this->launcher = $launcher;

        return $this;
    }

    /** 托盘图标端口 —— 一个进程一份（应用级图标，不是每窗口一个） */
    public function tray(): ?Tray
    {
        return $this->tray;
    }

    public function setTray(?Tray $tray): self
    {
        $this->tray = $tray;

        return $this;
    }

    /** 系统通知端口 —— 一个进程一份 */
    public function notifier(): ?Notifier
    {
        return $this->notifier;
    }

    public function setNotifier(?Notifier $notifier): self
    {
        $this->notifier = $notifier;

        return $this;
    }

    /** @return array<int, \Closure|null> 托盘菜单项回调（键 = 下发时的 `id`） */
    public function trayMenuHandlers(): array
    {
        return $this->trayMenuHandlers;
    }

    /** @param array<int, \Closure|null> $handlers */
    public function setTrayMenuHandlers(array $handlers): self
    {
        $this->trayMenuHandlers = $handlers;

        return $this;
    }

    // ── 非阻塞 IO ───────────────────────────────────────────────────────

    /**
     * 非阻塞 I/O 轮询器 —— 一个进程一个，监听表只有一份。
     * ★ 不共享就是错：两个 `IoPoller` 各自 watch 同一个 fd ⇒ 同一次可读派发两次回调。
     */
    public function io(): IoPoller
    {
        return $this->io ??= new IoPoller();
    }

    /**
     * 完成事件归属队列 —— 一个进程一份。
     *
     * ★ 为什么在 scope 而不在传输后端：**两个消费者**都要它 —— 帧内 curl
     *   （`CurlMultiTransport`）与后台任务（`PumpHost`）。各持一份就是两条路各一套
     *   归属，其中一条迟早会漏（A185 就是"只修了 curl 那条"）。
     *
     * @internal 框架内部；应用侧不碰
     */
    public function settles(): \Drift\App\Io\SettleQueue
    {
        return $this->settles ??= new \Drift\App\Io\SettleQueue();
    }

    // ── 异步 HTTP ────────────────────────────────────────────────────────

    /**
     * 异步 HTTP 门面 —— 一个进程一份，与 `io()` 同构。
     *
     * ★ 惰性建且**自动接上本 scope 的 taskHost**：大 body / multipart 要分流到
     *   进程池，端口从同一处取，避免"两个池"。在 `setTaskHost()` 之后第一次
     *   `asyncHttp()` 才建，所以能拿到最终端口；组合根应用顺序无感。
     *
     * @api
     */
    public function asyncHttp(): \Drift\App\Io\AsyncHttp
    {
        if ($this->asyncHttp === null) {
            $this->asyncHttp = new \Drift\App\Io\AsyncHttp(
                $this->dispatch(),
                null,
                null,
                $this->settles(),
            );
        }

        return $this->asyncHttp;
    }

    /**
     * 换传输后端（组合根一行）。
     *
     * ★ 更新同一个门面实例：PumpHost 在 attach 时缓存它，换实例会让 submit 与
     *   pump 分属两个后端（请求永不结算）。有在途请求时后端会拒绝换（见门面）。
     */
    public function setHttpTransport(\Drift\App\Io\HttpTransport $transport): self
    {
        if ($this->asyncHttp === null) {
            $this->asyncHttp = new \Drift\App\Io\AsyncHttp($this->dispatch(), $transport, null, $this->settles());
        } else {
            $this->asyncHttp->setTransport($transport);
        }

        return $this;
    }

    /**
     * 装配网络中间件（组合根一行，追加语义）。
     *
     * 与 `setHttpTransport()` 同一条约束：更新同一实例，不换门面 —— PumpHost
     * 缓存的是它，换实例会让 submit 与 pump 分属两个门面。
     *
     * 只作用于 `AsyncHttp`；Job 里直接调 `Http::get()` 的路径不经过中间件
     * （worker 不执行 `start()`，见 `HttpMiddleware` 的说明）。
     *
     * @api
     */
    public function setHttpMiddleware(\Drift\App\Io\HttpMiddleware ...$middleware): self
    {
        $this->asyncHttp()->useMiddleware(...$middleware);

        return $this;
    }

    // ── 业务状态恢复 ────────────────────────────────────────────────────

    /** 组合根在建应用之前装配；store 构造即恢复，应用构造时读 bucket 已有值。 */
    public function setRestoration(RestorationStore $store): self
    {
        $this->restoration = $store;

        return $this;
    }

    /** 应用侧唯一入口：显式 DI，不做向上查找（§9.1 否决 `BuildContext::of()`）。 */
    public function restoration(): ?RestorationBucket
    {
        return $this->restoration?->bucket();
    }

    /** @internal `WindowSet` 在退出时取它写回一次 */
    public function restorationStore(): ?RestorationStore
    {
        return $this->restoration;
    }

    // ── 窗口登记（主题一致性检查的唯一理由）──────────────────────────────

    /**
     * 登记一个窗口（`Application::attach()` 调一次）。
     * ★ 第一个窗口把它的主题灌进 scope，后续窗口必须与之一致，不一致报 `DIAGNOSTIC`。
     *   守的是"一半深色一半浅色"：某窗口覆写 `theme()` 而别的没覆写就会发生。
     * ★ 只在 `attach()` 检查一次：`theme()` 在帧内被读多次，把检查放进去是热路径。
     * ★ 用 `!=` 而非 `!==`：`ThemeData` 是值对象，两个 `ThemeData::light()` 是
     *   两个实例但同一主题，按实例比较会误报不一致。
     * @return int 本 scope 已登记的窗口数（含本次，`1` = 第一个）
     */
    public function enter(ThemeData $theme): int
    {
        $window = ++$this->windows;

        // 装配处没给主题 ⇒ 第一个窗口说了算；给了 ⇒ 窗口覆写必须与之一致。
        // ★ 不再对第一窗用 `??=` 静默兜底：那会让"第一窗覆写被吃掉、第二窗才报"，
        //   同一个错误两种待遇。
        if ($this->theme === null) {
            $this->theme = $theme;

            return $window;
        }

        if ($this->theme != $theme) {
            Errors::report(sprintf(
                'AppScope：第 %d 个窗口的 theme() 与共享主题不一致 —— 主题放进 AppScope，不要覆写 Application::theme()',
                $window,
            ), Errors::DIAGNOSTIC);
        }

        return $window;
    }

    /** 已登记的窗口数 */
    public function windows(): int
    {
        return $this->windows;
    }

    /**
     * 收尾：停掉后台任务端口。**幂等**，组合根在**所有窗口关完**后调一次。
     *
     * ★ 调用点只有 `WindowSet::run()` 的 finally：那里是"所有窗口关完"的唯一明确时刻。
     *   不调 ⇒ 依赖进程退出时 fclose 管道；worker 跑长任务时不读 stdin ⇒ 跑完才退，
     *   关窗后 CPU 还在烧、任务管理器留孤儿进程（N8）。
     * ★ 各后端的"停"语义不同（进程池 terminate / 线程池 join / 同步后端空），
     *   由 `TaskHost::shutdown()` 各自声明。
     * ★ 清掉两个持有位并置 `taskHostDecided`：收尾后 `taskHost()` 返回 null，
     *   与"显式不用后台"同形，不会再惰性造一个 `SyncTaskHost`。
     *
     * @api 组合根不用直接调 —— `WindowSet::run()` 已经接了
     */
    public function dispose(): void
    {
        $host = $this->taskHostDecided ? $this->taskHost : $this->defaultTaskHost;
        $host?->shutdown();

        $this->taskHost = null;
        $this->defaultTaskHost = null;
        $this->taskHostDecided = true;
    }
}
