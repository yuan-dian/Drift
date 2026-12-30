# 路由与导航

> 页面身份是**值对象路由**（`Route`），导航状态由 `Router` 栈持有，页面容器是 `PageHost`。
> 顶级页的导航元数据由页面自身的 `static function route(): NavItem` 声明，构建期由生成器产出静态清单（AOT 零反射）。

## 先看一个最小例子

```php
use Drift\Routing\NamedRoute;
use Drift\Routing\PageHost;
use Drift\Routing\RouteTable;
use Drift\Routing\Router;

$router = new Router(new NamedRoute('users'));
$table = RouteTable::make()
    ->named('users', fn (): Widget => UsersPage::make($this->users))
    ->named('settings', fn (): Widget => SettingsPage::make($this->app));

// 页名 / 路由对象从父级直接给：
PageHost::make()->current('users')->table($table)->expanded();

// 或者订阅 Router（推荐多页应用）：
PageHost::make()->from($router)->table($table)->expanded();
```

`PageHost` 是容器：未访问的路由不构造、不挂载（懒挂载），首次进入才调工厂；换页走 `Offstage`，`State` 留在树上。`expanded()` 让页根 `ScrollView` 量到可视高（`StackFit::Expand` 在主轴无界时会退化，所以靠外层 `Column + Expanded`）。

`PageHost` 三种当前路由来源，优先级 `route()` / `current()`（纯 UI 态）> `from()`（`Readable`，读它 = 订阅）：`Router`、`Cell<Route|string>`、`Computed` 都可以喂 `from()`。

## 带参数路由

页面身份 = 路由类型 + 参数，落在值对象上（`Route` 接口三件套 + `kind()`）：

```php
use Drift\Routing\Route;

final readonly class UserDetailRoute implements Route
{
    public function __construct(public int $userId) {}

    public static function kind(): string { return 'user'; }

    public function key(): string { return 'user:' . $this->userId; }

    public function toArray(): array { return ['kind' => self::kind(), 'userId' => $this->userId]; }

    public static function fromArray(array $data): static
    {
        return new self((int) ($data['userId'] ?? 0));
    }
}

$table = RouteTable::make()
    ->route(UserDetailRoute::class, fn (UserDetailRoute $r): Widget => UserDetailPage::make($this->users, $r->userId));
```

- `key()` 必须含参数：`PageHostState` 按它缓存页面实例，同一路由类不同参数 = 不同页实例（`user:1` 与 `user:2` 互不串台）。
- `kind()` 必须与 `toArray()['kind']` 一致：`Router::fromArray()` 按它查解码器，不做动态类名反射（AOT / tree shaking 静态可达）。
- 工厂形参可直接声明具体路由类，参数强类型；不要用 `array` 参数包。

## Router 栈与订阅

```php
$router->push(new UserDetailRoute(7));   // 入栈并截断前进历史（浏览器语义）
$router->pop();                          // 返回上一页
$router->forward();                      // 前进
$router->replace(new NamedRoute('settings')); // 换栈顶（顶级导航切换），截断前进历史
$router->reset(new NamedRoute('home'));  // 清栈并以给定路由为新栈底（登录后回首页）

$router->current();  // ?Route，不订阅（事件处理里看一眼）
$router->get();      // ?Route；Readable 读法：在 State::build() 里读 = 订阅
$router->stack();    // list<Route>
```

`Router` 实现 `Readable`：在 `build()` 里 `$router->get()` 一次即订阅；当前路由的格子按 `key()` 判等，替换成同一路由不会触发重建。`push` 不禁止重复入栈（需要防重点击重复压栈时在应用层按 `current()?->key()` 短路，参考 `examples/users`）。

## 守卫

```php
$router->guard(static function (Route $to, ?Route $from, NavigationAction $action): ?Route {
    if ($to instanceof NamedRoute && $to->id === 'settings' && $this->locked) {
        return null;                       // 拦下（操作返回 false，状态不变）
    }
    if ($to instanceof UserDetailRoute && $to->userId < 1) {
        return new NamedRoute('users');    // 重定向
    }
    return $to;                            // 放行
});
```

- 守卫收到**目标路由、来源路由（栈空为 `null`）、动作 `NavigationAction`（`Push` / `Pop` / `Forward` / `Replace` / `Reset`）**——「拦截离开当前页」看 `$action` 与 `$from`。
- 返回 `null` 表示拦截；返回路由表示放行（可换成另一条路由）；多条守卫按注册顺序串联，前一条的重定向传给后一条。
- 所有栈操作（含 `pop` / `forward`）的守卫重定向都会写回栈槽位；被拦下时栈与当前页不变。

## 存档与恢复

```php
$saved = $router->toArray();   // ['stack' => [['kind' => 'named', 'id' => 'users'], ...], 'index' => 1]

$codecs = [
    UserDetailRoute::kind() => static fn (array $data): ?Route => UserDetailRoute::fromArray($data),
];
$router = Router::fromArray($saved, new NamedRoute('users'), null, $codecs);
```

- 默认解码器只认 `NamedRoute`；带参数路由按 `kind => 解码闭包` 注册，显式列举、无动态类名反射。
- 存档非法（结构不对、`index` 越界）回落 `$home` 或夹到合法范围；遇到未注册 `kind` / 解码返回非 `Route` 时写一条 degraded 诊断并回落 `$home`（`Errors::recentDiagnostics()` 可见），避免静默丢导航栈。
- 配合 `RestorableValue` 写入窗口存档（参考 `examples/users` 的 `AppStore`）。

## 顶级页与静态导航清单

顶级页（有导航入口的页）在页面类上写：

```php
use Drift\Routing\NavItem;
use Drift\Widget\IconName;

final class ButtonsPage extends ShowcasePage
{
    public static function route(): NavItem
    {
        return new NavItem(
            'buttons', '按钮 Button', IconName::Square, self::class,
            null, // 有依赖，工厂由组合根提供
        );
    }
}
```

- `NavItem` 字段：`id`（导航身份 / `AutomationId` / `NamedRoute` id）、`title`、`icon`（`IconName` 枚举，编译期校验）、`pageClass`、`build`（默认工厂闭包，可省略）。需要注入依赖的页把 `build` 写成 `null`（或省略），由组合根工厂表提供；漏提供时 `RouteTable::navItems()` 注册即报 FATAL，不留调不通的 `new self()` 死闭包。
- `php tools/gen-route-manifest.php <app>` 扫描 `public static function route(): NavItem`，生成 `RouteManifest::entries()`（`[XPage::route(), ...]`）静态清单；AOT 不能运行期扫目录，这份清单不可省。改标题 / 图标 / 工厂不需要重跑；只有增删页面才重跑。`--check` 只核对是否过期，漂移由 `verify` 的 `sceneset` step 盯住。
- 装配路由表用 `RouteTable::navItems($entries, $pageFactories)`（框架统一做 `Page::host()` 包装）：需要注入依赖的页由组合根按页面类覆写工厂；零依赖页用自身的默认工厂（也可留 `null` 并统一在工厂表注册）。`ShowcaseWiringContractTest` 把漏配工厂变成静态红。

## PageHost 的留存语义

| 路由 | 源是 `Router` 时 | 其他源（`Cell<string>` / `route()` 属性） |
|---|---|---|
| `NamedRoute`（顶级页 / tab） | 访问过即保活（切走再切回 `State` 还在） | 访问过即保活 |
| 自定义 `Route`（参数路由） | 只保留仍在 `Router::stack()` 里的页；被 `push` 截断 / `replace` / `reset` 移出栈的页在下次重建时释放（含转场退场页在淡出结束后释放） | 已访问即保活（不受栈约束） |

`transition(220.0)` 开启交叉淡化：新旧两页叠放短时共存，退场页 `inert()`（不接指针、不进焦点与语义），收口后隐藏并（参数路由）释放。默认关闭，换页瞬时。`transitionEffect(PageTransition::scale(0.9))` 在淡化之外叠加缩放（起点缩放比 `(0,1)`，默认 0.96；首帧与收口恒为 1，绘制期变换不重排）；`transitionEffect(PageTransition::slide(0.25))` 叠加平移（`fraction` 是位移占窗口宽比例 `(0,1]`，方向取 `Router::lastAction()`：`Push`/`Forward` 从右进、`Pop` 从左进，`Replace`/`Reset` 或无 `Router` 源退化为 fade）。`Router::lastAction()` 给最近一次成功导航动作（`Push` / `Pop` / `Forward` / `Replace` / `Reset`），供按方向做转场。

## 常见坑

- 不要再用 `#[Route]` 注解 / `RouteCatalog` / `PageRegistry` / `NavigationStack`——它们已删除；导航身份由页面自身 `route(): NavItem`（顶级页）与 `Route` 值对象（参数页）声明。
- `Route::key()` 必须唯一且含参数；缓存与转场都按它判身份。
- 守卫签名是三参数 `(Route $to, ?Route $from, NavigationAction $action)`；只在 `return null` 才是拦截，返回其它路由即重定向。
- 页面构造器注入走组合根工厂表（`RouteTable::navItems` 的 override）：带依赖的页 `route()` 里工厂传 `null`，不要在 `route()` 里写需要参数的 `new self()`。
- 窗口存档恢复记得注册新路由类的 `kind` 解码器；漏注册会回落首页并写 degraded 诊断。

## 相关

- [Widget 与状态](widgets.md)（页面组合、工厂表）
- [状态与数据](state-and-data.md)（`Bind` / `Cell` / 订阅粒度）
- [心智模型](../concepts/model.md)（依赖方向与层次）
- [命令速查](../reference/cli.md)（`gen-route-manifest.php`）
