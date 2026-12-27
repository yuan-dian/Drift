# 应用解剖

> 这篇拆开一个应用的五个文件，说明各自职责与会静默失败的坑，并对比 dev 壳与 AOT exe 两条构建产物的差异。

## 五个文件

| 文件 | 职责 | 你要改什么 |
|---|---|---|
| `main.php` | 入口：全局 `main()` 转给组合根 | 通常不改 |
| `project.yml` | 告诉 tpc 这个程序由哪些源码组成 | 名字、描述等本应用信息 |
| `bin/Bootstrap.php` | 组合根：继承 `AppEntry`，经 `PlatformFactory::create()` 取平台，装配窗口、任务池与主循环 | 窗口标题、尺寸等少量项 |
| `src/<Name>Application.php` | 应用本体：`buildRoot()` / `title()` 等 | 主要写这里 |
| 仓库根 `composer.json` | PSR-4 登记 `App\<Name>\` | 加一行 |

```mermaid
flowchart LR
    M[main.php 全局 main] --> B[bin/Bootstrap.php 组合根]
    B --> PF[PlatformFactory::create 选平台]
    B --> WS[WindowSet::open 开窗]
    B --> AS[AppScope::make 进程作用域]
    WS --> A[Application attach/frame]
    A --> RUN[WindowSet::run 主循环]
    Y[project.yml 源码清单] --> BLD[构建]
    B --> BLD
    BLD --> DEV[dev 壳 保存即重启]
    BLD --> AOT[AOT exe 独立产物]
    C[composer.json PSR-4] --> A
```

`examples/` 下每个目录是一个应用示例；`dev/` 下放开发态壳与量具（`bench`、`pacing`），它们不是应用示例。示例分别承担最小窗口、教学、控件图鉴、完整业务广度与业务深度等角色。

## main.php：全局 main

入口必须提供一个全局命名空间下的 `main()`，无参数、无返回值，转调组合根：

```php
namespace {
    function main(): void
    {
        (new \App\Hello\Bootstrap())->run();
    }
}
```

三条硬要求：

1. 函数名、签名固定——tpc 会加 `/SUBSYSTEM:WINDOWS /ENTRY:mainCRTStartup`，C++ 侧找的就是这个符号。
2. 必须在**全局**命名空间，否则符号对不上。
3. 调全局符号写全限定名，也就是前导 `\`；少了它会被解析成当前命名空间下的类。
   实例化写 `(new \App\Hello\Bootstrap())->run();`——`run()` 是 `final`，进程角色
   由它判（见下节）。

入口保持「哑」：不写任何装配。装配全在 `Bootstrap.php`，因为入口文件不受 PSR-4 与分层规则检查。

## project.yml：路径基准

```bash
# 从仓库根按名字
php tools/drift-build.php hello

# 从应用根（真实应用的用法；装好的应用是 vendor/bin/drift build）
cd examples/hello && php ../../bin/drift build
```

被 tpc 解析的路径（`sources` / `build-dir` / `resource.icon` / `manifest`）以 `project.yml` 所在目录为基准，所以写的是 `vendor/yuan-dian/drift/...`——框架与桥接层都在 Composer 装进来的那份包里，不需要 `../../` 前缀。

`cxx-flags` / `ld-flags` 不经过 tpc 的路径解析，相对的是编译进程的 cwd，所以那里只写裸库名；Skia 的 `-I` / `-L` 由 `drift-build` 按 `DRIFT_SKIA_HOME` 追加（见 `examples/README.md` 的 Skia 段）。产物落在工程所在目录，工程在仓库内时落仓库根。

共享编译参数抽在框架包的 `build/base.yml`，各应用只留自己独有的名字、版本与源码集。`sources` 必须能覆盖应用源码、框架 `src/` 与桥接层 `cpp-src/`；它与 `composer.json` 的 psr-4 命名空间要一致，否则解释器侧能跑、AOT 侧编译不过。list 型配置项是整体替换而非追加，放在被包含文件里会被子文件顶掉。收目录时留神按平台分家的同名文件——两个组合根都声明 `App\<Name>\Bootstrap`，整目录扫会在翻译期报 `Duplicate class`，见[构建排错](../guides/build-troubleshooting.md#翻译期就停duplicate-class)。

## Bootstrap.php：组合根

这是**全应用唯一提到具体平台实现**的文件；共享的应用源码零平台引用。装配顺序都是真机踩出来的：

1. `final class Bootstrap extends AppEntry`——进程角色分流在基类 `run()` 里：**同一个 exe** 靠 `--drift-worker` 认身份，worker 只跑行协议循环、不建窗。应用不写这段、也不用知道它，只声明 `jobs()`（后台任务表，可省）与 `start()`（下面的装配）。
2. `new <Platform>()` 建平台实现——这是全应用唯一提到具体平台的地方。
3. `new WindowSet($platform, 'app')` 声明一次应用名——框架经 `AppPaths` 拼出 `<平台基础目录>/<应用名>/window.state`，多个 Drift 应用不会互撞；构造时经 `Platform::hooks()` 装 fatal box 与 resize pump，`run()` 的 finally 统一卸。钩子捕获的闭包持有整条对象图，漏卸会让 AOT 关窗崩，所以这段不再由组合根手写。
4. `AppScope::make()` 建进程级共享作用域——多窗口共用字体、任务池、主题。要后台任务就调 `useBackgroundJobs($this->jobs())`：它收掉取 exe → 建进程池 → 预热 → 装端口四步；取不到 exe（解释器 / 无 argv[0]）就不装后台端口，`submit()` 会给 rejected Future。必须在 `attach()` 之前——`PumpHost` 在那时取走并缓存端口。`jobs()` 一处声明、两处消费（worker 干活 + UI 装池），不要在两处各 `JobRegistry::make()` 一遍。
5. 按系统外观取主题。
6. `WindowSet::open()` 每窗一个应用实例；槽位名要不同，否则几何互相覆盖且不报错。标题默认取应用的 `title()`，同应用开两窗要不同标题时才在末尾传覆盖值。
7. `WindowSet::run()` 进主循环；resize pump 由平台钩子按窗口句柄接好，副窗拖动不会重排主窗。

`Application` 没有 `run()`，只有 `attach()` 与 `frame()`：等待由平台给，主循环由框架编排。

后台装配是**可选**的：无后台任务的单窗应用（hello / tutorial）不写 `jobs()`，只需第 1、2、3、6、7 步。第二窗口、无边框、窗口材质、关闭守卫、状态恢复这些是应用语义，仍由组合根自己声明——它们是差异，不是样板，不塞进配置对象。

## Application 子类

应用只写它关心的回调，可见性必须是 `public`——基类把它们定义为 public，子类收窄会直接 PHP Fatal。

```php
final class HelloApplication extends Application
{
    public function buildRoot(): Widget
    {
        return Center::make(Text::make('Hello Drift')->title());
    }

    public function title(): string
    {
        return 'Hello Drift';
    }
}
```

★★★ 覆写了 `__construct()` 就**必须**调 `parent::__construct()`。基类在构造器里建若干不依赖子类字段的部件（路由、文本编辑、滚动输入、浮层、输入、覆盖布局、泵），漏调会让这些字段全部未初始化，真机进入 `attach()` 第一句就崩；AOT 会把未初始化属性读成 `null`，错误信息往往只有一句空指针样式的提示，没有文件名与行号。有 lint 规则专门守这一条。

## 零窗口后台应用（托盘常驻）

不想靠隐藏主窗保活（例如纯托盘 / 后台常驻）时，给 `WindowSet::background()` 登记一个**独立的** `Application` 实例；菜单、命令、定时器与退出的完整写法见[后台应用使用指南](../guides/background-app.md)：

```php
$set = new WindowSet($platform, 'trayapp');
$set->background(new TrayBackground($scope));   // 独立实例：不 attach、不建树
$set->run();                                    // 托盘菜单「退出」调 $app->quit()
```

- 它与窗口应用共享 `AppScope`（主题 / 托盘端口 / 任务池 / IO）；**同一个实例不能再 `attach()` 到窗口**（窗口应用仍由 `open()` 每窗建一个）。
- 零窗口或最后一窗关闭后，循环由它保活；没登记后台应用时窗口表空即退出（原行为）。应用级事件（托盘 / 菜单 / 激活载荷 / 主题）优先交给它。
- 运行中动态 `WindowSet::open()` 不在本轮能力内；托盘唤起已有关闭/隐藏窗口用 `WindowHost::hide()` / `show()`。

## 多页应用：一次声明身份，切页保活

页面多不等于复杂；复杂常来自"切一次页就 `new` 一个新页"，把表单草稿、滚动位置、异步结果全丢掉。框架现成的组合是：

```php
RouteTable::make()->named('buttons', static fn(): Widget => new ButtonsPage());
PageHost::make()->current($pageId)->table($table)->expanded();
```

`RouteTable` 是数据（路由身份 → 工厂），`PageHost` 是容器：未访问的页不构造也不挂载，首次进入才调工厂、建子树，首帧只付当前页的成本；访问过的页按路由身份缓存实例，换页走 `Offstage` 隐藏而非卸载（保活）。页名是稳定身份，和侧栏第几项无关，插页 / 重排不影响既有页。纯 UI 页切换用 `current()` 直接给页名；页名住在 Store 里就给一个可读通道（`->from($store->pageSource())`，`Cell` / `Computed` / `Router` 都行，读它 = 订它）。`expanded()` 让页根 `ScrollView` 量到可视高。带参数路由、导航栈、守卫与静态 `NavItem` 清单见[路由与导航](../guides/routing.md)。

`TabView` 等常驻容器仍在首帧 mount 全部子页，`initState()` 因此不等于"用户进过这一页"。首次取数、注册日志槽这类"进页面才开始"的副作用放 `State::onActivate()`，它只在该页首次可见时跑一次（与容器是否懒挂载无关）。

## composer.json：每个应用自己一份

仓库根的 `composer.json` 只声明**框架**的 PSR-4（`Drift\` / `Drift\Dev\` / `Drift\DevTools\` / `Drift\Dev\Tests\`），它是**物理边界表**，工具链与自动加载都读它。应用命名空间写在各应用自己的 `composer.json` 里，靠 `type: project` + path repository 引入框架。

新增一个应用 = 一个目录，里面三样东西：自己的 `composer.json`（声明 `App\<Name>\` 与对 `yuan-dian/drift` 的依赖）、`project.yml`（`sources` 用 `vendor/yuan-dian/drift/...`）、应用源码。`tools/Psr4Table.php` 把根清单与 `examples/*/composer.json` 聚合成一张表，供装载器、lint 与路由清单共用。

漏登记的后果不是「少点便利」：解释器侧的无头预览与 smoke 找不到类，而 AOT 侧靠 `project.yml` 的 `sources` 自动收录，于是两边不同源，只有内环会炸，真机 exe 反而正常。

## 构建产物的双轨差异

| 维度 | dev 壳 | AOT exe |
|---|---|---|
| 命令 | `drift-dev.php <app>` | `drift-build.php <app>` |
| 内容 | 一次编出壳 + C++ 桥，业务 PHP 动态加载 | 框架、业务、桥接层一起静态编译 |
| 复用 | 所有应用共用同一个壳 | 出哪个应用才编哪个应用 |
| 改动后 | 改业务 PHP 保存即重启窗口 | 输入变化走 tpc 增量（只重编受影响的 `.cc`，约 1 分钟） |
| 首次门槛 | 仍需完整工具链编壳 | 需完整工具链 |
| 能发现的问题 | 布局、交互、像素；看不见编译期语义 | 唯一能抓 AOT 编译期问题 |

dev 壳把「编译」从每次改代码里挪走，并没有删掉 AOT 验证。碰过编译期敏感写法、跨进程取数、新增类或新枚举，dev 全绿也要跑 AOT 构建与真机探针；常规改动由 CI 的 T2 门覆盖，按[决策表](../guides/testing.md#改什么--跑什么)选层，详见[快速开始](./quickstart.md)。

## 相关

- [四段教程](../../examples/README.md)（`examples/tutorial/`：hello / 计数器 / 浮层 / 异步）
- [快速开始](./quickstart.md)
- [心智模型](../concepts/model.md)
- [CLI 参考](../reference/cli.md)
- [AOT 约束](../reference/aot-constraints.md)
