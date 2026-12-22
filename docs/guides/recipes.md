# 任务配方

> 从能跑的应用里摘出来的六段写法。每段的「坑」不是风格建议，踩了会静默错或当场崩；代码省略 import，按报错补即可。

## ① 表单：每个字段各包一层 Bind

**目标**：输入一个字段时不重建整张表、不丢别的输入框焦点。

```php
Bind::on($store->query(...), $this->searchField(...));

private function searchField(string $query): Widget
{
    return TextField::make()
        ->label('搜索')
        ->value($query)
        ->onChanged($this->store->setQuery(...));
}

Bind::on($store->city(...), $this->cityField(...));
```

**坑**：把整张表单包成一个 `Bind` 会让一个字段的输入重建全表；`TextField` 的 `onChanged` 里不 `setState` 会让受控值、语义树和 `TextChanged` 事件都不更新。

**验证**：`composer verify` 的 behavior 档；改了状态订阅面再跑 `php tools/lint.php --api`。样板在 `examples/users`。

## ② 长列表：给足有界高度再用 Lazy*

**目标**：一万行只造视口覆盖的十几行，不把整表塞进 `ScrollView`。

```php
SizedBox::make(
    LazyRow::make(self::CARD_EXTENT)
        ->items($cards, static fn(int $i): Widget => self::card($i))
)->height(self::STRIP_HEIGHT),

Expanded::make(
    LazyColumn::make(self::ROW_EXTENT)
        ->items($rows, static fn(int $i): Widget => self::row($i))
),
```

**坑**：`LazyColumn` 自己就是滚动视口，必须放进有界高度；横向条要 `SizedBox` 定高，不能写 `LazyRow->height()`（`LazyRow` 不产渲染盒，尺寸修饰挂不上去，`nonbox-decoration` lint 会拦）。少量项用 `Each` 更省，别一上来就虚拟化。

**验证**：`composer dev -- showcase` 看长列表页；改了懒加载逻辑用 `composer verify` 的 behavior 档。

## ③ 按钮开一个面板，零事件线

**目标**：点按钮开/关下拉面板，面板里的按钮点完关掉自己。

```php
Button::make('选择城市')
    ->variant(ButtonVariant::Primary)
    ->overlayPanel($this->panel());

private function panel(): \Closure
{
    return function (\Closure $dismiss): Widget {
        return PopupPanel::make(Column::make()->spacing(4.0)->children([
            Button::make('北京')->onPressed(function () use ($dismiss): void {
                $this->setState(function (): void { /* 选中 */ });
                $dismiss();
            }),
        ]));
    };
}
```

**坑**：声明了 `overlayPanel()` 的按钮激活时开/关面板，不再走 `onPressed()`；面板工厂的形参就是「收掉这一层」的闭包，往里加锚点宽度这类信息要改 `OverlayEntry` 字段，不是加形参。

**验证**：`examples/tutorial` 的浮层段就是这段原码；真窗口行为用 `composer dev -- tutorial`。

## ④ 后台任务带进度

**目标**：进度条真的动，且失败能重试。

```php
$http = $app->http();              // UI 线程用 AsyncHttp；Http 是阻塞的，只在 Job::run() 里用

$http->request('POST', $url, [
    'fields' => ['key' => $objectKey],
    'files'  => ['file' => $localPath],
    'onProgress' => fn (float $f) => $this->status->set(\round($f * 100) . '%'),
])->then(fn (HttpResponse $r) => /* ... */);
```

**坑**：`onProgress` 只挂**根** Future（例如 `submit()` 的返回值）。挂在 `then()` 之后的派生链上进度永远不动，会留下 `progress/derived-chain` 的 `[DX]` 诊断；只有 `ProcessTaskHost` 喂进度，同步与线程后端 `hasProgress()` 恒 `false`，界面应画不定长转圈而不是错误。`onProgress` 只在 multipart 有意义，普通 body 传了当场抛。

**验证**：`DRIFT_SHOWCASE_HTTP=1` 的上传示例 + `python tools/probe-async.py`（需要前台桌面）；日常用 `composer verify`。

## ⑤ 给读屏一个不随文案变的身份

**目标**：控件改名后探针和读屏仍能认出它，输入动作走同一条回写。

```php
Button::make('保存')->semanticsMeta(automationId: 'form.save');

TextField::make()
    ->label('搜索')
    ->value($this->query)
    ->onChanged(function (string $v): void {
        $this->setState(function () use ($v): void { $this->query = $v; });
    })
    ->semanticsMeta(hint: '输入关键词后按 Enter 提交', automationId: 'form.search');
```

**坑**：角色由控件自己声明，应用不要为了「无障碍」再包一层假按钮；`onChanged` 是键盘输入与读屏 `SetValue` 的唯一回写口，不 `setState` 三处一起静默过期。`uia-*` 事件名已统一改成 `a11y-*`，外部脚本硬编码旧名会失效。

**验证**：`composer verify` 的 `A11yProtocolTest`；真机读屏（VoiceOver / Orca）尚未入 CI，见[语义与无障碍](./semantics.md)的边界。

## ⑥ 主题覆盖：派生，不自建

**目标**：改品牌色但不丢系统明暗 / 高对比。

```php
$scoped = $theme->isHighContrast()
    ? $theme
    : $theme->withColor(ColorToken::Accent, $brand->accent);

return ThemeScope::make(
    $scoped->withExtension($brand),
    Dock::make()->top($this->buildTopBar())->center($this->buildBody()),
);
```

**坑**：自建 `ThemeData` 会盖掉系统明暗与高对比；高对比下不要覆盖 Accent。`ThemeScope` 是**整份换表**，只覆盖一个 token 也要从当前 `$theme` 派生；`withColor()` 返回新实例，原表不变。改一个文字颜色不必包 `ThemeScope`，`Text` 自己有覆盖口。

**验证**：`composer verify -- --step=pages`；主题与文本口径见[文本与主题](./text-and-theme.md)。

## 相关

- [状态与数据](./state-and-data.md)
- [交互](./interaction.md)
- [异步开发](./async.md)
- [语义与无障碍](./semantics.md)
- [测试与验证](./testing.md)
