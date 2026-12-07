# 文本、主题与字体

> 本篇解决：样式和颜色怎样写成 token、字体与度量怎样确定性工作，以及中文点阵字模和 IME 这两个容易静默出问题的接缝。

## 文本样式

`TextStyle`（`src/Text/`）是值对象：构造参数有 `size`（默认 14.0）、`weight`、`slant`、`lineHeight`（默认 1.2）、`letterSpacing`、`align`、`maxLines`、`ellipsize`，`family` 是 readonly 的 `FontFamily`。改样式用 `withSize()` / `withWeight()` / `withFamily()` 等 `with*` 方法返回新实例，不就地改；`cacheKey()` / `equals()` 供排版缓存与门控使用。

展示用 `Text::make(string)`，语义字号用 `TextRole` 收口：`TextRole` 有 `Unset` / `Title` / `Heading` / `Body` / `Caption` / `Error`，`Unset` 是显式 case 不是哨兵数字，0 因此是合法取值。`Text::make(...)->body()` / `->caption()` 这类方法把角色写进控件；`ThemeData::textSize()` / `textColor()` 再把角色解析成实际值。

`Text` 是纯展示，不进语义树（叶子内容不给角色）；可访问名由包住它的按钮给。可编辑用 `TextField` / `TextArea`，它们有 `TextFieldState` 与 IME。

## 颜色、字号 token 与主题

颜色、字号、间距都写 token，不写死。`ColorToken`：**20 个**封闭枚举 —— 基础角色 `Pane` / `Surface` / `Chrome` / `Text` / `Muted` / `Border` / `Accent`，状态前景 `Danger` / `Success` / `Warning` / `Info`，配对容器底 `DangerSurface` / `SuccessSurface` / `WarningSurface` / `InfoSurface`，状态底 `Hover` / `Pressed`，强调实心底上的提亮叠加 `OverlayHover` / `OverlayPressed`，以及模态遮罩 `Scrim`，各有 `lightValue()` / `darkValue()`。

`Hover` / `Pressed` 与 `Overlay*` 的区别要用对：前者是**换一层底色**，压到 `Accent` / `Danger` 这类饱和实心上会掺进灰调、发浑；那时该用 `Overlay*`——半透明叠加，只提亮不改色相。判据是"底本身是不是强调实心"。

状态消息不要自己拼 `kind → 颜色`：用 `StatusTone` 把语义档位映射成前景/底一对（`Loading` 与 `Warning` 同为橙色系但语义分开）。`MetricToken`：**10 个** —— `Padding` / `Gap` / `Radius` / `BorderWidth` / `FontSize` / `FontSizeSmall` / `FontSizeTitle` / `FontSizeHeading` / `RowHeight` / `HeaderHeight`，与明暗无关。

`BuildContext` 是唯一被允许碰主题的入口：控件在 `createRenderObject(BuildContext)` 里经 `context->color(ColorToken::Accent)` / `context->metric(MetricToken::Gap)` / `context->textSize(TextRole::Body)` 取值，`RenderObject` 只收到解析后的值对象（`ToggleBase::createRenderObject()` 是样板）。不要在 Render 层反查主题。

应用侧能做的事：

- `ThemeData::light()` / `dark()` / `forSystem(SystemTheme)` 选基础主题；
- `withColor(ColorToken, Color)` / `withMetric(MetricToken, float)` 点覆盖，返回新实例、原主题不变，同一 token 后写覆盖先写；
- `ThemeScope::make(ThemeData, Widget)` 给一整棵子树换表，嵌套时最内层赢；
- `withHighContrast()` 用框架自带高对比配色，`withExtension(ThemeExtension)` 挂应用自定义 token，取用走 `BuildContext::extension(Foo::class)`（类名作键，编译期常量，拼错不会静默拿到 null）；应用侧包一个 `Foo::of($ctx)` 把转型收在一处，`ShowcaseBrand` 是样板。
- 复合控件把**自己的配色决策**做成一个 `ThemeExtension`，而不是散在控件里逐个 `color()`：`TableTheme` 是样板 —— 字段全可空（`null` = 按全局主题推导），于是 `new TableTheme(selectedFill: $c)` 只改选中底、其余仍跟主题走。取用走 `ThemeData::tableTheme()`，它内部兜了"未挂扩展"这一支，控件不必自己判空。

封闭枚举对**应用**是封闭的：应用不能新增成员，要自定义语义值走扩展缝（框架自己长 token 是另一回事，那要连 `highContrastValue()` 一起给）。换主题的入口是 `Element::applyContext()`：无状态节点立即重建，有状态节点只标脏、帧末刷新——推迟不是丢。

系统外观跟随走事件：`SystemAppearance` 是明暗、高对比度与系统色的一次快照，`Screen::appearance()` 现读不缓存；`ThemeChangedEvent` 带着快照进 `Application::dispatchInput()`，先用 `ThemeData::forAppearance()` 换主题再 `applyNewContext()` 全树下发。高对比度是独立轴，暗色加高对比度是合法组合；高对比分支用用户选的系统色覆盖 `Pane` / `Surface` / `Text` / `Muted` / `Border` / `Chrome` / `Accent`，硬编码配色只在系统色拿不到时兜底。初值由组合根 `AppScope::setTheme()` 灌进去，`Application` 自己不持平台。

## 盒的视觉修饰：底 / 边 / 圆角 / 阴影

四维走同一族方法，都在 `Widget` 上，写同一个 `Modifier`：

| 方法 | 写什么 | 备注 |
|---|---|---|
| `background(Color)` / `gradient(Gradient)` | 底 | 渐变赢；两者都设是合法状态，`gradient(null)` 无损回退 |
| `border(Color, width)` / `borderGradient()` / `borderDash()` | 边 | 渐变同样赢；虚线不改颜色与宽度 |
| `radius(float)` | 圆角 | 只影响装饰，不改布局 |
| `shadow(BoxShadow ...$layers)` | 阴影 | 多层；零参 = 清空 |

**阴影用 `BoxShadow` 声明，不用裸浓度**。常用档位：

```php
->shadow(BoxShadow::elevation(Elevation::Raised))    // 0.06：悬停中的按钮
->shadow(BoxShadow::elevation(Elevation::Floating))  // 0.12：下拉面板
```

`Elevation` 的四个常量是**黑色浓度**（0..1），`BoxShadow::elevation()` 按 `blur = 3+9t`、`dy = 1+3t` 推几何 —— 调用点只有一个数要调，不会「改大了模糊忘了改下移」。要自己给颜色 / 偏移 / 扩散就直接构造：

```php
->shadow(
    new BoxShadow(Color::fromRgba(0, 0, 0, 40), 0.0, 1.0, 3.0),        // 近处实
    new BoxShadow(Color::fromRgba(0, 0, 0, 18), 0.0, 6.0, 16.0, 2.0),  // 远处虚 + 扩散
)
```

列表顺序即绘制顺序（后画的盖前面）。`blur` 让边缘变软，`spread` 让形状变大 —— 别用 `blur` 代替 `spread`（会得到一个「变大又发虚」的糊影）。

**阴影画在盒外**，父布局不为它留白：块间留 ≥ 4px，否则邻块底色盖掉影子。要「盒内预留留白」的形态（弹层那种）用 `PopupPanel::shadowBlur()`，它按 `2×` 该值预留，所以夹紧用的是面板矩形而不是含留白的盒。

`Card` 默认**不带**阴影：本仓视觉基线是 LayUI 风，卡片靠 1px 边框立住，影子只给「真的浮在内容之上」的东西。

## 字体栈与度量

文本栈三拆，各管各的：

| 层 | 接口 | 确定性实现 |
|---|---|---|
| 度量 | `TextMetricsProvider` | `DeterministicMetricsProvider` |
| 整形 | `TextShaper` | `DeterministicShaper` |
| 字体集合 | `FontCollection` | `DeterministicFontCollection` |
| 字体管理 | `FontManager` / `FontLocator` | `DeterministicFontManager` |
| 字体面 | `FontFace` | `TtfFace` / `BitmapFontFace` / `NotdefFontFace` |

度量归 Drift 自己，不外包给系统 API：系统文本 API 在无窗、跨平台下不可复现，而确定性实现保证同输入同像素。`TextLayout::layout()` 把"文本 + 样式 + 最大宽 + 缩放"排成 `Paragraph`；字形位图在回放时才产生（`Canvas::drawParagraph()` 存 `Paragraph` 引用），录制代价与字形数无关。

`FontFamily` 声明字体族，`DeterministicFontCollection` 按 `FontFace` 顺序回退。需要新增字体能力时接到这条链上，不要在绘制点临时判断。

Skia 光栅后端的**字面来源**是另一条链：exe 旁可选 `fonts/`（Noto Sans SC，确定性 / 离线）→ 系统字体目录（Windows `C:\Windows\Fonts`、Linux `/usr/share/fonts` 等，默认路径）→ 都拿不到时 `drift_skia_font_ready()` 报 false，由 PHP 侧记 Diagnostic。系统拉丁面缺字时按码点回退到 CJK 面（微软雅黑 / Noto CJK 等），所以不带字体包也能显示中文；但跨机字形仍可能不同，要确定性渲染就随包带 `fonts/`。探针可用 `DRIFT_DISABLE_BUNDLED_FONTS=1` 与 `DRIFT_DISABLE_SYSTEM_FONTS=1` 单独验每层。

### 成熟框架怎么做回退（对照）

| 框架 | 回退单位 | 关键机制 | 缺字怎么表达 |
|---|---|---|---|
| DirectWrite | **一段**文本 | `IDWriteFontFallback::MapCharacters` 返回最长可覆盖前缀长度 + 该段字体 + `scale` | `mappedFont = NULL`：占位继续，不是错误 |
| Pango | **逐字符** | itemization 切 run（fontconfig 做回退）+ shaping | 落到 `.notdef` 字形 |
| Skia Paragraph | 逐字符 | 多个 `SkFontMgr` 按 Dynamic→Asset→Test→Default 顺序，`matchFamilyStyleCharacter` | 空字形，**未命中同样进缓存** |
| Qt | 家族名链 | `setFamilies()` 显式列表，靠 `QFontDatabase` 索引 | 空字形 |
| Flutter | 逐字符 | 多 manager 顺序注册，`disableFontFallback()` 关掉系统层 | 空字形 |

Drift 的取舍（都是**有意的**，改之前先看代价）：

- **只按码点问一次**，不做 run 切分。`MapCharacters` 的逐段形态是为了少查表，我们没有可省的 shaping 阶段，逐字查更简单。
- **不做 `scale` 归一**：DirectWrite 会给不同面一个缩放让 x-height 对齐。我们混排时拉丁面与 CJK 面字号观感可能有细微差异，目前接受。
- **认文件名不认家族名**（Qt/Skia 认族名）。好处是不依赖 fontconfig / 注册表索引，坏处是系统换了字体文件名就失配 —— 那时退化到"扫目录按族名匹配"的慢路径。
- **没有回退缓存**：每个字形一次 `unicharToGlyph()`。Skia 内部有字形缓存，实测不是瓶颈；真要加就照 Skia Paragraph 的 `FallbackCache`（LRU）形态，别自己发明。


## 中文点阵字模是生成物

`CjkGlyphData` 是**生成物，不要手改**。它由 `tools/font-gen-glyphs.py` 从 Noto Sans SC 在 64px 上渲染、按面积覆盖度降到 16×16 二值位图写出；覆盖范围由 `tools/font-scan-chars.php` 扫描全仓字符串字面量得到，收集所有非 ASCII 字符（汉字、中文标点、箭头等）。手写那部分字模在 `DeterministicFontData` 里优先，本表只补缺。

重生成命令：

```bash
php tools/font-scan-chars.php && python tools/font-gen-glyphs.py
```

新增中文字面量后必须重跑，否则新字**静默无墨**——运行时只读这份固定数据，没扫到的字落到 `NotdefFontFace`，它给确定性步进让布局不塌，但画不出墨，也不报错。图标不要走字体私有区码点：字模脚本扫的是源码里的中文字面量，扫不到图标码点，同样会零宽隐形。图标用矢量 `Path`（`IconSet::path(IconName, float): Path`）。

## 缺字与回退

`DeterministicFontCollection` 按链回退：`TtfFace` 有真实字形时用真字形；没有时用位图面；链尾是 `NotdefFontFace`，缺字不崩、画占位。`BitmapFontFace` 的契约是"没有这个字形就交回缺字"，而不是画一个自己编的方框。`TtfFace::rasterize()` 委托给构造时给的字形源，没给就返回 null——不静默画方框。

所以"页面上有字没显示出来"先查两件事：字面量有没有被扫进字模生成物；字体链里有没有能 rasterize 该码位的面。`Notdef` 不报错正是它的设计，别指望异常帮你发现。

## IME 接入点

IME 协议是 `TextInputClient`（`src/Text/`），编辑器实现、平台侧桥接：

- `setEditingState(string $text, int $selectionStart, int $selectionEnd, int $composingStart, int $composingEnd)`：上报文本、选区与组合区间，组合区间为空表示不在组字中；
- `caretRect(): Rect`：插入符矩形，**窗口坐标**，平台 IME 靠它定位候选窗；
- `commit(string $text)` / `cancelComposition()`：确认输入与取消组合；
- `restore(string $text, int $selectionStart, int $selectionEnd)`：撤销回写。

第三方输入法靠取插入符矩形定位候选窗，自绘窗口不登记候选框就永远不出现，所以 `caretRect()` 不是可选项。锚点用光标行几何，焦点判据用 `focusedElementId`，不要用过期副本。取矩形时用 `RenderBox::absoluteOrigin()` 拿绝对原点、用 `Element::findBox()` 穿过包装层拿 `RenderTextField` 本身；只看 `effectiveBox()` 会在字段带 label 时把候选框贴到左上角。

## 多语言：语境值与消息表

主题回答"画成什么样"，**语境值**回答"在什么语境里"（用哪种语言、从哪边读）。两者都沿树继承，但互不牵连。

根注入只写一个方法：

```php
public function environmentValues(): EnvironmentValues
{
    return EnvironmentValues::of(new Locale('zh-CN'))
        ->withKey(Messages::class, new ArrayMessages([
            'calendar.weekday.1' => '周一',
            'calendar.month.12' => '十二月',
        ]));
}
```

子树局部换（这一屏英文）：

```php
EnvironmentScope::make(
    EnvironmentValues::of(new Locale('en'))
        ->withKey(Messages::class, new ArrayMessages(['calendar.weekday.1' => 'Mon'])),
    $page,
);
```

控件里读：`$ctx->locale()` / `$ctx->messages()` / `$ctx->env(Foo::class)`；**取一段文案用 `$ctx->text('key', '缺省文案')`**——它替你判"装没装 / 有没有这条"，缺了回退你给的缺省值（而不是 `translate()` 会返回的 key）。接一个新控件就一行：

```php
Text::make($ctx->text('my.hello', '你好'))
```

四条边界：

- **不做向上查找**：值在挂载时已解析进快照，读是一次按键；没有 provider 链。
- **接口槽要显式键**：`of()` / `with()` 按运行时类索引，所以 `Messages` 这种接口槽用 `withKey(Messages::class, $impl)`。
- **缺失要有可见语义**：`Messages::translate()` 缺条目返回 key 本身（漏翻译看得见）；要回退自己的默认文案就用 `text()`（它内部先 `has()`）。
- **合并而非替换**：`ThemeScope` 是整份换主题，`EnvironmentScope` 是按键合并 —— 只声明 locale 的 scope 不会把外层装好的消息表弄丢。

`CalendarView` 是现成例子，它的键名是**公开契约**：

| 键 | 含义 | 缺省回退 |
|---|---|---|
| `calendar.weekday.1` … `.7` | 周一 … 周日（ISO 8601 序，不是 JS 的周日 = 0） | `一` … `日` |
| `calendar.month.1` … `.12` | 一月 … 十二月 | `n 月` |
| `calendar.title.day` | 日视图标题 | `2026 年 12 月` |
| `calendar.title.year` | 月视图标题，取 `:year` | `:year 年` |
| `calendar.title.span` | 年视图标题，取 `:from` / `:to` | `:from - :to` |
| `calendar.step.prevMonth` / `.nextMonth` | 日视图翻页箭头的无障碍文案 | 上个月 / 下个月 |
| `calendar.step.prevYear` / `.nextYear` | 月视图同上 | 上一年 / 下一年 |
| `calendar.step.prevPage` / `.nextPage` | 年视图同上 | 上一页 / 下一页 |

逐条回退，不是整块丢：只给 `calendar.weekday.1` 时，其余六列仍是内置中文。

★ 翻页文案**不拼接**（不是 `上` + `个月`）：英文是 `Previous month`、法语是 `Mois précédent`，语序不同。每种组合一条完整 key，别让译者去猜拼接规则。

### 框架自带的文案

框架自己的控件也有文案（窗口按钮的无障碍名、空列表提示、异步三态）。键名同样是公开契约：

| 键 | 用在哪 | 缺省回退 |
|---|---|---|
| `appBar.minimize` / `.maximize` / `.close` | `AppBar` 三个窗口按钮（只有图标，靠无障碍名） | 最小化 / 最大化 / 关闭 |
| `comboBox.placeholder` | `ComboBox` 未选值时的占位 | 请选择 |
| `comboBox.noMatch` | 候选为空 | 无匹配项 |
| `select.placeholder` | `Select` 同上 | 请选择 |
| `select.empty` | 候选为空 | 没有可选项 |
| `datePicker.placeholder` | `DatePicker` 未选值 | 选择日期 |
| `dateTimePicker.placeholder` | `DateTimePicker` 同上 | 选择日期时间 |
| `time.hour` / `.minute` / `.second` | `TimeView` 三列表头 + 格子的无障碍名 | 时 / 分 / 秒 |
| `modal.close` | `Modal` 右上关闭按钮 | 关闭 |
| `error.placeholder` | `ErrorPlaceholder`，取 `:message` | `此内容出错：:message` |
| `error.unknown` | 错误边界拿不到异常消息时 | 未知错误 |
| `async.idle` / `.loading` / `.error` / `.retry` | `AsyncView` 三态的默认支 | 尚未加载 / 加载中… / 加载失败 / 重试 |
| `async.unavailable` | 源返回的不是 `AsyncValue` | 异步状态不可用 |

`->placeholder('...')` 这类**显式参数压过消息表**：消息表给的是"默认语言"，不是"唯一语言"。

### 谁能读到语境值

只有**产生子描述**的地方：`StatelessWidget::build()` / `State::build()` / `MultiChildRenderObjectWidget::kidList()` / 浮层面板的内容工厂。渲染盒（`RenderBox`）**拿不到** `BuildContext` —— 它只管几何与绘制，而文案在描述期就已经定好了。

这条边界是刻意的：加一个能本地化的控件永远不用动渲染层。反过来说，若某个控件的新文案在 `createRenderObject()` 里拼，那一定是设计错了位置。


**换语言没有运行时入口。** `AppShell` 只在建根上下文时读一次 `environmentValues()`，之后改它的返回值不会让已挂载的树重画 —— 换语言 = 重建根（或重建窗口）。真要热切换，得让它变成 `Cell` 并让 `EnvironmentScope` 支持切换，那是 A146 的失效条件之一，不在这一版里。

不做复数 / 嵌套 / ICU：那要 CLDR 数据与语法树，桌面文案绝大多数用不上；真需要时按 `Messages` 另写实现，契约不动。占位符只做字符串替换（`:name`），不做数字本地化（千分位、小数点）—— 需要时在传入前自己格式化。

## 相关

- [约束布局实战](./layout.md)
- [语义与无障碍](./semantics.md)
- [用 Widget 组合界面](./widgets.md)
- [渲染模型](../concepts/rendering.md)
