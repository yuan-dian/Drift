<?php
declare(strict_types=1);

namespace App\Users;

use Drift\App\Application;
use Drift\App\AppScope;
use Drift\App\TaskHost;

use App\Users\Jobs\FetchUsersJob;
use App\Users\Routes\UserDetailRoute;
use Drift\App\Restoration\RestorableValue;
use Drift\Commands\CommandHandler;
use Drift\Input\AcceleratorTable;
use Drift\Input\KeyChord;
use Drift\Routing\NamedRoute;
use Drift\Routing\Route;
use Drift\Routing\Router;
use Drift\Text\Locale;
use Drift\Widget\EnvironmentValues;
use Drift\Widget\Widget;

use App\Users\Commands\AppCommands;
use App\Users\Commands\NavigationCommands;
use App\Users\Commands\NavigationGate;
use App\Users\Commands\SignupCommands;
use App\Users\Commands\UserCommands;
use App\Users\Store\AppStore;
use App\Users\Store\SignupForm;
use App\Users\Store\UserSource;
use App\Users\Store\UserStore;

/**
 * 应用（§A.2.5）：title / buildRoot / commands / accelerators。
 *
 * ★ 基类只有 `__construct(iterable $handlers = [])` · `buildRoot()` · `title()` ·
 *   `commands()` · `theme()` · `metrics()` · `attach()` · `frame()` · `dispatch()` ·
 *   `router()` ⇒ 三条硬约束（§23.2 O-18 方案 A）：
 *   ① 三个覆写**全是 public**（子类收窄可见性 ⇒ PHP Fatal）；
 *   ② **没有 `boot()`** —— 依赖装配就在**构造点**（O-15 方案 E）；
 *   ③ `commands()` 返回 `iterable<string, CommandHandler>` 字典 —— 链的第 ③ 环
 *      由 `Application::attach()` 用 `router()->on()` 自动拼好。
 */
final class UsersApplication extends Application
{
    private AppStore $app;

    private UserStore $users;

    private SignupForm $form;

    private UserSource $src;

    // ★ M2 起不再持 `?TaskHost` 字段：它归 `AppScope`（一个进程一个池），
    //   本类只在构造器里把它递给基类的第一行 —— 少一个"两份都像真的"的副本。

    /** @internal `buildRoot()` 被调次数（"Root 只组合"的观测面：框架只该调一次） */
    private int $rootBuilds = 0;

    /**
     * 依赖装配：**就在这里**（没有 boot()）。
     *
     * ★ 后端由组合根注入（§11.7 / §A.3.9）：`Bootstrap` 决定给内存源还是线程池源
     *   ⇒ 换后端 = 组合根一行，页面与 store 代码零改动。
     * ★ handler **不在这时**注册：框架在 `attach()` 里才调 `commands()`，那一刻
     *   字段才就位 ⇒ 声明式注册只写一处。
     */
    /**
     * @param null|TaskHost $host 非 null ⇒ 首屏取数走**后台**（§17.4.5：进程池 / 同步队列）；
     *   null ⇒ 同步 `UserSource`（解释器与旧测试用）。★ 组合根的"一行"就在这里。
     * @param string $apiBase 后台取数的服务地址（默认 mock 后端；测试传随机端口）
     * @param null|Locale $locale 界面语言（组合根协商后递进来）；不给 = 中文
     */
    public function __construct(
        UserSource $src,
        ?TaskHost $host = null,
        string $apiBase = FetchUsersJob::DEFAULT_BASE,
        ?AppScope $scope = null,
        ?Locale $locale = null,
    ) {
        // ★ M2（2026-10-30）：后台端口是**应用级**的（一个进程一个池）⇒ 放进
        //   作用域，不再靠覆写 `taskHost()` 把它递给帧循环。装配处递了 scope
        //   就以它为准（多窗口：N 个 Application 共用一个）。
        parent::__construct([], $scope ?? AppScope::make()->setTaskHost($host));

        // ★ i18n 的装配点（A148/A149）：界面语言由组合根协商后递进来。
        //   本示例的**应用文案**还没翻 —— 它们就是源码里的中文缺省；跟着语言走的是
        //   **框架文案**（窗口按钮的无障碍名、下拉/日期占位、异步三态）。
        //   要翻应用文案就在快照上再挂一张表：
        //   `->withKey(Messages::class, new ArrayMessages([...]))`，写法见多语言指南。
        //   ★ 建一次并留着：`withEnv()` 按快照身份判等，每次现造一份会让"没变"判不出来。
        $this->setEnvironment(EnvironmentValues::of($locale ?? new Locale('zh-CN')));

        $this->src = $src;

        // 业务状态：bucket 是唯一真相源，导航存档 / 表单 / 搜索框都注册进来。
        $bucket = $this->scope()->restoration();
        $savedNav = $bucket === null ? [] : $bucket->read('nav', []);
        $navState = $bucket === null ? null : new RestorableValue($bucket, 'nav');
        // 解码器按 Route::kind() 注册，显式列举带参数路由类（AOT 静态可达、无动态类名）。
        $codecs = [
            UserDetailRoute::kind() => static fn (array $data): ?Route => UserDetailRoute::fromArray($data),
        ];
        $nav = Router::fromArray(
            is_array($savedNav) ? $savedNav : [],
            new NamedRoute('users'),
            null,
            $codecs,
        );

        $this->app = new AppStore($nav, $navState);
        $this->users = new UserStore($this->src, $host, $apiBase);
        $this->form = new SignupForm();
        if ($bucket !== null) {
            $this->form->bindRestoration($bucket);
            $this->users->bindRestoration($bucket);
        }

        // 首屏：进 Loading（用户看得到）→ 结果由 frame 的 drain 段回贴（§11.5 / §17.4.2）
        $this->users->load();
    }

    public function title(): string
    {
        return '用户管理';
    }

    public function buildRoot(): Widget
    {
        $this->rootBuilds++;

        return UsersRoot::make($this->app, $this->users, $this->form, $this->environment())
            // Enter 提交与按钮共用 form.submit（校验/序列化/回跳只写一份）
            ->submitHandler(fn() => $this->dispatch('form.submit'));
    }

    // ── @internal 测试与 devtools 读法（M3 出口判据的断言面） ──────────

    public function rootBuilds(): int
    {
        return $this->rootBuilds;
    }

    public function appStore(): AppStore
    {
        return $this->app;
    }

    public function userStore(): UserStore
    {
        return $this->users;
    }

    public function signupForm(): SignupForm
    {
        return $this->form;
    }

    /**
     * 动作缝注册表（§11.4.3）：可枚举、可 lint、可单测。
     *
     * ★ M2（2026-10-30）：原来这里还有一个 `taskHost()` 覆写，把注入的
     *   `ProcessTaskHost` 递给帧循环。那个口子**现在已经没有**（`final`）——
     *   后台端口归 `AppScope`，在构造器第一行就递给基类了 ⇒ 从结构上不可能
     *   再出现"两个实例、两套队列"（第一版就是这样：worker 早回了结果，
     *   UI 却永远 `Loading`，不报错、不卡帧）。
     *
     * @return iterable<string, CommandHandler> `命令名 => handler 实例`
     */
    public function commands(): iterable
    {
        // ★ 方案 E（§23.2 O-15 裁决）：依赖在构造点 new 出来 ⇒ 不需要 provide() / 反射。
        //   多命令共用同一 handler ⇒ 提局部变量（不提会 new 出多个实例）。
        $nav = new NavigationCommands($this->app);
        $user = new UserCommands($this->users, $this->app);
        $signup = new SignupCommands($this->form, $this->src, $this->app, $this->users);
        $appCmds = new AppCommands($this->app);

        return [
            'nav.users' => $nav,
            'nav.signup' => $nav,
            'nav.settings' => $nav,
            'nav.back' => $nav,
            'user.del' => $user,
            'user.detail' => $user,
            'users.refresh' => $user,
            'form.submit' => $signup,
            'app.quit' => $appCmds,
            'app.theme' => $appCmds,
        ];
    }

    /** 门控与 handler 同表注册；键不在 commands() 里会留诊断。 */
    public function commandGates(): iterable
    {
        return ['nav.back' => new NavigationGate($this->app)];
    }

    /**
     * 应用级加速键（§9.1 路由链第 ① 环，在焦点之前）。
     *
     * ★ `AcceleratorTable` 2026-10-16 已落地（§4.2 `src/Input/` 行）—— 这一条
     *   正是 §19 M3 出口判据"Ctrl+S 等加速键可用"的落点。
     */
    public function accelerators(): AcceleratorTable
    {
        return AcceleratorTable::make()
            ->bind(KeyChord::ctrl('R'), 'users.refresh')
            ->bind(KeyChord::ctrl('S'), 'form.submit')
            ->bind(KeyChord::ctrl('N'), 'nav.signup')
            ->bind(KeyChord::alt('Left'), 'nav.back')
            ->bind(KeyChord::f(5), 'users.refresh');
    }
}
