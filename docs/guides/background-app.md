# 后台应用与托盘常驻

> 本篇解决：怎样写一个零窗口也保活的后台应用——菜单、命令、定时器、事件归属与退出的完整接法，以及容易踩空的地方。

循环不绑在窗口数上：登记一个**独立的**后台 `Application`，没有窗口（或最后一窗关闭后）它仍收托盘事件、跑定时器与任务，直到显式 `quit()`。机制与退出策略见[平台端口](platform-ports.md#零窗口后台循环托盘常驻)和[心智模型](../concepts/model.md#零窗口后台循环)，本页只讲怎么写。

## 什么时候用

- 纯托盘常驻：不建窗口，右键菜单 / 通知 / 周期任务是全部交互。
- 主窗可关但进程要留：关窗后继续收托盘点击、单实例唤起（`onActivation()`）、后台任务。
- 不适用：只是一时要隐藏窗口 ⇒ 用 `WindowHost::hide()` / `show()`；要在运行中新建窗口 ⇒ 不在本能力范围（窗口表是启动快照）。

## 完整接法

### 1. 组合根装托盘端口、登记后台应用

```php
<?php
declare(strict_types=1);

namespace App\Tray;

use Drift\App\AppEntry;
use Drift\App\AppScope;
use Drift\App\WindowSet;
use Drift\Platform\PlatformFactory;

final class Bootstrap extends AppEntry
{
    protected function start(): void
    {
        $platform = PlatformFactory::create();
        $scope = AppScope::make()->setTray($platform->tray());   // 没装端口 ⇒ setTrayMenu() 返回 false

        $set = new WindowSet($platform, 'trayapp');
        $set->background(new TrayBackground($scope));            // 零窗口也保活
        $set->run();                                             // 菜单「退出」调 quit()
    }
}
```

有主窗时在 `$set->background(...)` 之外照常 `$set->open('main', 960, 640, ...)`；关掉主窗后后台应用继续保活。`background()` 一个进程只能登记一次，且必须是**独立实例** —— 已 `attach()` 到窗口的应用再登记会当场报错中止。

### 2. 后台应用：菜单、定时器、钩子

```php
<?php
declare(strict_types=1);

namespace App\Tray;

use Drift\App\AppScope;
use Drift\App\Application;
use Drift\App\ActivationPayload;
use Drift\Input\TrayActivation;
use Drift\Widget\Text;
use Drift\Widget\TrayMenuItem;
use Drift\Widget\Widget;

final class TrayBackground extends Application
{
    public function __construct(?AppScope $scope = null)
    {
        parent::__construct([], $scope);

        $this->environment()->setTrayMenu([
            TrayMenuItem::make('显示提示')->onSelect(function (): void {
                // 菜单回调在帧边界执行，可安全改状态 / 发通知
            }),
            TrayMenuItem::separator(),
            TrayMenuItem::make('退出')->onSelect(fn () => $this->quit()),
        ]);

        // 构造器里就能排：启动时钟时按注册顺序接管，不等第一帧
        $this->after(30_000, function (): void {
            // 周期任务：在回调里排下一次
        });
    }

    public function buildRoot(): Widget
    {
        return Text::make('background');   // 后台不建树，但抽象方法必须有实现
    }

    protected function onTrayActivated(TrayActivation $action): void
    {
        // Click / DoubleClick / Context；右键可在这里重设菜单
    }

    protected function onActivation(ActivationPayload $payload): void
    {
        // 第二实例带来的 args / cwd / token（零窗口时也收得到）
    }
}
```

`buildRoot()` **不会被调用**：后台应用不挂表面、不排版、不绘制。它只是抽象方法的实现，别在里面建耗时资源。定时器、菜单与钩子在构造器里接好即可；`after()` 与 `submit()` 由后台 tick 推进，等待时长自动取最近到期时间（有轮询型任务时按帧节奏），不需要自己写 sleep 或循环。

### 3. 退出

托盘菜单、`commands()`、定时器回调里都能调 `$this->quit()`。`WindowSet::run()` 的 `finally` 照常写回窗口几何、关闭管线、释放钩子与端口；进程级退出只有这一处策略，壳在最后一窗销毁时只叫醒循环，不会自行退出。

没登记后台应用时窗口表空即 `run()` 返回（原行为）；登记了后台应用就必须有明确退出出口，否则主线程会一直等下去。

## 应用级事件归谁

无窗口归属的事件走独立队列 `Platform::input(0)`，不再回落主窗：

| 事件 | 收件人 |
|---|---|
| 托盘点击 / 右键 / 双击 | 后台应用优先；没登记则首个窗口应用 |
| 托盘菜单选中 | `setTrayMenu()` 写进作用域的回调表，点哪个 id 调哪个闭包 |
| 单实例激活载荷 | 后台应用优先；没登记则首个窗口应用 |
| 主题变化等无窗口归属事件 | 后台应用优先；没登记则首个窗口应用 |
| 关窗请求 `CloseRequestedEvent` | **必须带窗口句柄**，进窗口队列；进队列 0 会被诊断丢弃 |

## 命令与后台任务

`commands()` 返回**命令名 → handler**，`CommandHandler` 是具名接口（不收闭包）：

```php
use Drift\Commands\CommandArg;
use Drift\Commands\CommandHandler;

final class TrayBackground extends Application
{
    public function commands(): iterable
    {
        return ['tray.ping' => new PingHandler()];
    }

    // 菜单回调里可 $this->dispatch('tray.ping');
}

final class PingHandler implements CommandHandler
{
    public function handle(string $name, CommandArg $arg): bool
    {
        return true;   // 返回是否消费掉这次派发
    }
}
```

`dispatch('tray.ping')` 在后台无树时也生效（`attachBackground()` 已注册命令与门控）。后台任务的取消、失败与进度写法见[异步开发](async.md)，注册方式见[命令](commands.md)。

## 低阶用法（自定义组合根或测试）

不用 `WindowSet` 时自行初始化并交给 `EventLoop`：

```php
$bg = new TrayBackground($scope);
$bg->attachBackground($platform->now());
EventLoop::run($platform, [], $bg);
```

片段需 `use Drift\App\EventLoop;`。普通应用走 `WindowSet`：它还负责几何写回、静态钩子与异常收尾。直接调 `EventLoop::run()` 时这些都没有；`[]` 表示零窗口，第三个参数只能是后台应用。

## 常见的坑

- **同一个实例不能又开窗口又当后台**：`attachBackground()` 对已挂载实例报错中止，后台应用必须单独 `new`。
- **`setTrayMenu()` 返回 `false`**：组合根没装 `setTray($platform->tray())`，或平台没有原生右键菜单；只留一条诊断，不崩。
- **托盘图标装上却没有菜单出口**：进程不会自行退出，确认菜单里有 `quit()` 或其它显式出口。
- **零窗口时收不到 `WM_SETTINGCHANGE` 广播**（Win32）：主题变化仍可由窗口队列或 X11 / macOS 的全局通知上报。
- **托盘"恢复窗口"用 `hide()` / `show()`**：运行中新建窗口不在本能力范围，别把隐藏窗销毁后指望 `open()` 重建。

## 相关

- [平台端口](platform-ports.md)——三端实现、壳的叫醒与退出职责
- [应用解剖](../start/app-anatomy.md)——一个应用的五个文件各自负责什么
- [异步开发](async.md)——后台任务的取消、失败与进度
