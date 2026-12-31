<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\Errors;
use Drift\Platform\ExitReason;
use Drift\Platform\Platform;
use Drift\Platform\PlatformHooks;

/**
 * **组合根的窗口表**：建窗 → 还原几何 → 定表面 → `attach` → 登记，最后交给 `EventLoop`。
 * 三条"漏掉即静默"的契约：还原几何必须在 `resize()` 之前；`resize()` 用读回的客户区
 * 而非常量；`attach()` 前表面尺寸必须非 0（否则首帧被丢弃）。
 * 进程级静态钩子（fatal box / resize pump）由平台 `hooks()` 端口提供，本类构造时装、
 * `run()` 的 `finally` 卸 —— 捕获的闭包持有整条应用图，不卸 = 关窗必崩。
 * 次序固定：createWindow → makeApp+beforeRestore → restore → surface →
 * beforeAttach → resize(实际客户区) → attach(内含首帧) → **show**。
 * ★ `show()` 排在 `attach()` **之后**：首帧没上屏就显示，客户区是未绘制的空白
 *   （自绘窗口无系统背景刷）⇒ 用户看到"黑窗闪一下才出内容"。
 * @api 组合根一行：`(new WindowSet($platform, 'app'))->open(...)->run()`
 */
final class WindowSet
{
    /** @var array<int, Window> 键 = 句柄。**只增不减**：关掉的窗口也要 persist */
    private array $windows = [];

    /** 无窗口后台应用：零窗口也保活（`background()` 登记，进程一个） */
    private ?Application $background = null;

    private readonly PlatformHooks $hooks;

    private readonly AppPaths $paths;

    private readonly string $statePath;

    /**
     * @param Platform $platform 任意平台实现（本类不认识 Win32）
     * @param string $appName 应用身份（只声明一次）：状态文件落在 `<configDir>/<appName>/window.state`。
     *   本类经 `AppPaths` 拼路径；平台给不出配置目录则 `$statePath` 为 `''`（跳过持久化）。
     * @param null|\Closure():void $release 循环与持久化之后调一次：**额外的业务级清理**。
     *   进程级静态钩子不再走这里 —— 平台 `hooks()` 自己装、自己卸，组合根不必再传卸载闭包。
     * @param null|AppPaths $paths 测试/特殊部署注入基础目录；生产不传，由 `$appName` 经平台推导。
     */
    public function __construct(
        private readonly Platform $platform,
        string $appName,
        private readonly ?\Closure $release = null,
        ?AppPaths $paths = null,
    ) {
        // 正常路径用平台的基础目录；测试/特殊部署可用 $paths 注入临时目录，不碰真实配置区。
        $this->paths = $paths ?? AppPaths::forApp($platform, $appName);
        $this->statePath = $this->paths->windowState();
        $this->hooks = $platform->hooks();
        $this->hooks->install();
        $this->hooks->setResizePump(function (int $windowHandle): void {
            $this->repaintForResize($windowHandle);
        });
    }

    /**
     * 测试 / 特殊部署：直接给基础目录，绕过平台的 `configDir()`。
     * 组合根不该用这个 —— 应用身份一样只写一次，但基础目录由平台说了算。
     */
    public static function at(
        Platform $platform,
        string $baseDir,
        string $appName,
        ?\Closure $release = null,
    ): self {
        return new self($platform, $appName, $release, AppPaths::at($baseDir, $appName));
    }

    /** 应用专属目录下的另一份文件（业务状态等），与窗口几何共用同一身份、互不覆盖 */
    public function file(string $name): string
    {
        return $this->paths->file($name);
    }

    /**
     * 建一个窗口、还原它的几何、装一个应用，登记进表。
     * @param string $slot 窗口槽位名 —— **跨运行稳定**（写进状态文件），与句柄无关；
     *   两个窗口用同一槽位 ⇒ 后写覆盖先写（下次启动只有一个还原，**不报错**）。
     * @param \Closure(): Application $makeApp 造这个窗口的应用。**不传句柄**：`Application` 构造不该知道窗口。
     * @param string $title 窗口标题；**空串（默认）⇒ 用 `$app->title()`**，
     *   末尾这个实参只是窗口级覆盖（同应用开两窗要不同标题时才有用）。
     * @param null|\Closure(Window):void $beforeRestore 建窗之后、还原几何之前（无边框改客户区，须在还原前；此时 `surface()` 为 null）
     * @param null|\Closure(Window):void $beforeAttach 表面就绪之后、首帧之前（材质/底色 —— 否则先闪默认外观）
     */
    public function open(
        string $slot,
        int $width,
        int $height,
        \Closure $makeApp,
        string $title = '',
        ?\Closure $beforeRestore = null,
        ?\Closure $beforeAttach = null,
    ): Window {
        $host = $this->platform->window();

        // 先造应用、再建窗：标题要在 createWindow() 那一刻定下，建完再 setTitle() 会先闪默认标题；
        // 应用不依赖句柄，提前造无副作用。
        $app = $makeApp();
        if (!$app instanceof Application) {
            // 闭包返回错类型时，现在还没建窗口就报 Fatal（原先窗口已建出、还 show 了）。
            Errors::report('WindowSet：makeApp 没有返回 Application 实例');
        }

        // 空串 = 没给（默认值）：直接拿去建窗会得到无标题窗口，统一回落到应用的 title()。
        if ($title === '') {
            $title = $app->title();
        }

        $handle = $host->createWindow($title, $width, $height);

        $window = new Window($handle, $app, $host);

        if ($beforeRestore !== null) {
            $beforeRestore($window);
        }

        // 先拿屏幕端口：恢复几何要按当前显示器工作区做可见性适配（`WindowStateStore::fitToWorkAreas`）。
        $screen = $this->platform->screen($handle);

        $state = new WindowStateStore($this->statePath, $slot);
        $state->restore($host, $handle, $screen);

        $provider = $this->platform->surface($handle);
        if ($provider === null) {
            Errors::report('平台没给出渲染表面（窗口句柄无效）');

            return $window;   // 不可达：`report()` 走中止序列，不返回
        }

        $surface = $provider->surface();
        $window->mount($surface, $screen, $state);

        if ($beforeAttach !== null) {
            $beforeAttach($window);
        }

        // ★ 读回的**实际**客户区，不是 `$width/$height` 常量：还原之后尺寸多半已变。
        //   照常量排 ⇒ 还原了窗口、画面还按旧尺寸排（四周拉伸，不报错）。
        $actual = $host->clientSize($handle);
        $dpr = $screen->scale();
        $surface->resize(
            (int) round($actual->width * $dpr),
            (int) round($actual->height * $dpr),
            $dpr,
        );

        // 首帧时间戳必须取平台单调钟：套里只有一个时基，壳不能自己造一个 0 起点
        // （attach 前的 `after()` 与首帧起手的动画都按它起算）。
        $app->attach($surface, $screen->viewport(), null, $this->platform->now());

        // ★ **首帧之后才显示窗口**：建窗时窗口类 `hbrBackground = NULL`
        //   （自绘），客户区在第一次 present 之前是**未绘制**的 —— DWM 没有内容可合成，
        //   用户看到的就是"黑窗闪一下再出内容"。把 `show()` 挪到 `attach()`（内含首帧）
        //   之后，`ShowWindow` + `UpdateWindow` 触发的 `WM_PAINT` 直接从帧缓存
        //   （`WindowSlot::frame`）贴出内容，窗口一出现就是画好的。
        //   ★ 隐藏窗口上 `present()` 的贴屏结果可能被丢弃，但**帧缓存一定留下来了** ——
        //   这正是"先 attach 后 show"能成立的前提，别把 present 当成唯一的落点。
        $host->show($handle);

        $this->windows[$handle] = $window;

        return $window;
    }

    /**
     * 登记**无窗口后台应用**：不建树、不挂表面，零窗口也保活，接应用级事件（托盘 / 托盘菜单 /
     * 激活载荷 / 主题）并泵 `after()` 定时器与后台任务；退出调 `Application::quit()`。
     *
     * ★ 必须给独立实例：不能与任何 `open()` 打开的窗口应用是同一个对象（应用先 `attach()` 再
     *   登记会被 `attachBackground()` 当场拒绝）。
     * ★ 进程一个：循环的「应用级」收件人只有一个；第二个登记是接线错误，直接报。
     */
    public function background(Application $app): self
    {
        if ($this->background !== null) {
            Errors::report('WindowSet::background()：一个进程只能登记一个后台应用');
        }
        $this->background = $app;
        $app->attachBackground($this->platform->now());

        return $this;
    }

    /**
     * 把窗口几何与业务恢复状态各写回一次（幂等：`RestorationStore` 只在 dirty 时写）。
     *
     * ★ 正常退出由 `run()` 的 finally 调；原生同步退出钩子（Win32 `WM_QUERYENDSESSION`）
     *   也会在进程被系统结束前调一次 —— 两条路径共用，不只靠 finally。
     */
    private function flushPersistentState(): ?AppScope
    {
        $host = $this->platform->window();
        $restoration = null;
        $scope = null;
        foreach ($this->windows as $handle => $window) {
            $window->state()?->persist($host, $handle);
            // 进程一份：多窗口共享同一个 AppScope ⇒ 取到的一定是同一个 store
            $restoration ??= $window->app()->scope()->restorationStore();
            $scope ??= $window->app()->scope();
        }
        $scope ??= $this->background?->scope();
        $restoration ??= $scope?->restorationStore();
        $restoration?->persist();

        return $scope;
    }

    /**
     * 跑主循环，然后**必然**做两件收尾：逐窗写回几何、卸静态钩子。
     * 用 `finally`：`EventLoop::run()` 抛异常时几何仍要写回，钩子更必须卸 —— 否则崩溃变"崩两次"。
     * ★ persist 遍历 `$windows` 而非循环里剩下的表：**已关的窗口也要存**
     *   （`WindowHost::position()` 对死句柄回填"最后已知几何"）；不为它写就等于什么都不记。
     */
    public function run(): void
    {
        $apps = [];
        foreach ($this->windows as $handle => $window) {
            $apps[$handle] = $window->app();
        }

        // 平台发起的退出请求（Win32 同步询问 / X11 / macOS）：先问全部应用，同意则落盘再放行。
        $this->hooks->setExitHandler(function (ExitReason $reason): bool {
            $apps = [];
            foreach ($this->windows as $handle => $window) {
                $apps[$handle] = $window->app();
            }
            if (!EventLoop::approveExit($apps, $this->background, $reason)) {
                return false;
            }
            $this->flushPersistentState();

            return true;
        });

        try {
            EventLoop::run($this->platform, $apps, $this->background);
        } finally {
            $this->hooks->setExitHandler(null);
            $scope = $this->flushPersistentState();

            // 后台应用的 willDestroy() 由 EventLoop::run() 的 finally 收（幂等），与窗口同路径。
            // 这里只管几何写回与 scope 收尾。

            // 清表 + 强制回收：组合根的树是环（应用→Element→Widget→闭包→应用），只能靠 GC；
            // 不主动放手，AOT 在 PHP shutdown 解引用已销毁类元数据会崩。单窗口也做（一次 GC 便宜）。
            $this->windows = [];
            \gc_collect_cycles();

            // 业务清理抛异常也要收端口：`release` 可能正在等后台任务，
            // 它失败时 worker 更需要停（N8）。
            try {
                if ($this->release !== null) {
                    ($this->release)();
                }
            } finally {
                $scope?->dispose();
            }

            $this->hooks->release();
        }
    }

    /**
     * 拖动边缘时的轻量重绘（**按句柄分发**）—— 壳的 `drift_resize_hook_pump()` 入口。
     * 接线在构造时由平台 `hooks()->setResizePump()` 完成，本类不认识具体平台；
     * 句柄不在表里 ⇒ 静默跳过：该窗口不是本组合根建的（或已销毁）。
     * ★ **不能**用"客户区 0×0"判活 —— 最小化也是 0×0，那是合法状态。
     */
    public function repaintForResize(int $windowHandle): void
    {
        $window = $this->windows[$windowHandle] ?? null;
        if ($window === null) {
            return;
        }

        $surface = $window->surface();
        $screen = $window->screen();
        if ($surface === null || $screen === null) {
            return;
        }

        $dpr = $screen->scale();
        $vp = $screen->viewport();
        $surface->resize(
            (int) round($vp->maxWidth * $dpr),
            (int) round($vp->maxHeight * $dpr),
            $dpr,
        );
        $window->app()->repaintForResize($vp);
    }

    /** @return array<int, Window> 键 = 句柄（供探针 / 诊断遍历；`EventLoop` 用 `run()`） */
    public function windows(): array
    {
        return $this->windows;
    }
}
