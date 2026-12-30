# 文本、主题与字体

> 本篇解决：样式和颜色怎样写成 token、字体与度量怎样确定性工作，以及中文点阵字模和 IME 这两个容易静默出问题的接缝。

## 速览

- 样式用 `TextRole` + `ThemeData`，改色用 `tone()`，硬色用 `color()`；`style()` 是整份替换。
- 颜色与间距写 `ColorToken` / `MetricToken`，主题只从 `BuildContext` 取，Render 层不反查。
- 字体栈：度量自己算、整形交给端口、Skia 只按 `fontKey + glyphId` 画；中文靠包内字体或系统字体兜底。

## 文本样式

`TextStyle`（`src/Text/`）是值对象：构造参数有 `size`（默认 14.0）、`weight`、`slant`、`lineHeight`（默认 1.2）、`letterSpacing`、`align`、`maxLines`、`ellipsize`、`argb`（颜色，`-1` = 未指定），`family` 是 readonly 的 `FontFamily`。改样式用 `withSize()` / `withWeight()` / `withFamily()` / `withArgb()` 等 `with*` 方法返回新实例，不就地改；`cacheKey()` / `equals()` 供排版缓存与门控使用。

★ **颜色是样式的一项，但不进 `cacheKey()`**：它只参与绘制、不影响塑形，排版缓存键仍按排版输入算（`(text, style, maxWidth, scale)`）。`equals()` 收它 —— 换了色必须判不等，否则复用出旧盒、画旧色。

展示用 `Text::make(string)`，语义字号用 `TextRole` 收口：`TextRole` 有 `Unset` / `Title` / `Heading` / `Body` / `Caption` / `Error`，`Unset` 是显式 case 不是哨兵数字，0 因此是合法取值。`Text::make(...)->body()` / `->caption()` 这类方法把角色写进控件；`ThemeData::textStyle()` 再把角色解析成**完整样式（含颜色）**，`textColor()` 只是"只要颜色"时的糖，两者同一份映射。

给一段文字换色**不必包 `ThemeScope`**，`Text` 上有三个覆盖口：

```php
Text::make('已保存')->caption()->tone(ColorToken::Success);   // 随主题（推荐）
Text::make('品牌')->body()->color(Color::fromHex('#0969da')); // 硬色，换肤不变
Text::make('标题')->title()->style(TextStyle::of(22.0));       // 整份替换，未带色时继承角色色
```

优先级只在一处（`Traits\TextStyleResolution`，配合 `TextStyleSpec::applyTo()` 的逐轴矩阵）：`style()` 整份替换 → 样式没带色时继承角色色 → `tone()` → `color()` → `size()` / `maxLines()` / `ellipsize()` / `bold()`。所以"换字号不会把字变黑"，`tone()` 与 `color()` 同时给时 `color()` 赢，而 `maxLines()` / `ellipsize()` **只在调过时才覆盖** —— `style(TextStyle::of(22.0)->withMaxLines(3))` 的 3 行是真的生效。

"没设"与"设成默认值"是两件事：`maxLines(0)` 表示不限行、`bold(false)` 表示不粗，它们都是能声明出来的取值，不会被当成"没设"。`Text` / `ReactiveText` / `LiveText` / `RichText` 共用这一份声明（`TextStyleSetters` + `TextStyleSpec`），所以段落级样式在富文本上同样可用，`Span` 仍只给增量。

- **水平对齐**：`Text::make(...)->align(TextAlign::End)` 写进 `TextStyle::$align`（参与排版缓存键，多行逐行对齐），需有界宽（如 `->width(200)`）；`INF` 宽度时对齐偏移恒 0。表格的 `field()` 列与返回裸 `Text` 的 `cell()` 列同样走这条（列 `align()` 不再套 `Row`+`Spacer`）。

要**同一行里多处换色**用 `RichText` + `Span`，别给 `Text` 塞数组。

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
- `withHighContrast()` 用框架自带高对比配色，`withExtension(ThemeExtension)` 挂应用自定义 token，取用走 `BuildContext::extension(Foo::class)`（类名作键，编译期常量，拼错不会静默拿到 null）。**带默认实例的扩展用 `ThemeExtensionDefault`**：`use` 一行 + 实现 `fallback()`，就得到 `Foo::of($ctx)` / `Foo::ofTheme($theme)`（未注册走 `fallback()`），控件里不必写判空与转型。`key()` 必须返回自己的类名 —— 写错在注册时当场失败，不会变成"注册了却像没注册"。
- 复合控件把**自己的配色决策**做成一个 `ThemeExtension`，而不是散在控件里逐个 `color()`：`TableTheme` 是样板 —— 字段全可空（`null` = 按全局主题推导），于是 `new TableTheme(selectedFill: $c)` 只改选中底、其余仍跟主题走。取用走 `ThemeData::tableTheme()`，它内部兜了"未挂扩展"这一支，控件不必自己判空。
- `ButtonTheme` 是同一个样板的第二例：四个变体各一个 `?BoxStyle`，没注册的走内置 token 推导。`new ButtonTheme(default: new BoxStyle($green, $border, 1.0, 8.0))` 一次注册就改掉全应用次级按钮的外观，调用点不必再写 `->background()->border()->radius()`。★ 主题表是**整份替换**该变体（要能表达"去掉描边"），显式修饰则**逐轴**叠在主题表之上（`BoxSpec::resolve()`）；高度 / 内距仍走 `->height()` —— 那是布局，不是外观。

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

**声明逐轴叠在主题基线上**（`Card` 的「`Surface` 底 + 主题 `BorderWidth` 边 + 族内 2 圆角」就是基线；圆角 2.0 是 Card 族内默认值，不随通用 `Radius` 变）：

```php
Card::make($x)->radius(12.0)   // 只改圆角，底与边照旧
Card::make($x)->radius(0.0)    // 明确的直角（不是"没设"）
Card::make($x)->border($c, 0.0) // 明确无边框
```

「没设」与「设成 0」是两件事 —— 这正是它们能各自表达的原因。内部形状：声明住
`BoxSpec`（每根轴三态：没设 / 某值 / 明确无），解析值住 `BoxStyle`（每根轴都有值，
没有 null）。**合并只有 `BoxSpec::resolve()` 一处**：控件只声明
`themeBoxStyle()` 基线，别自己拼。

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
| 整形端口 | `TextShapingPort` | `NativeTextShaping`（AOT 桥）/ 逐码点回退 |
| 字体集合 | `FontCollection` | `DeterministicFontCollection` |
| 字体管理 | `FontManager` / `FontLocator` | `DeterministicFontManager` |
| 字体面 | `FontFace` | `TtfFace` / `BitmapFontFace` / `NotdefFontFace` |

度量归 Drift 自己，不外包给系统 API：系统文本 API 在无窗、跨平台下不可复现，而确定性实现保证同输入同像素。`TextLayout::layout()` 把"文本 + 样式 + 最大宽"排成 `Paragraph`；字形位图在回放时才产生（`Canvas::drawParagraph()` 存 `Paragraph` 引用），录制代价与字形数无关。

断行归 UAX #14（Unicode 16.0 默认规则集）：`LineBreaker::scan()` 把文本折成基字单元后逐条套 LB4–LB31，输出逻辑顺序的可断字节偏移与强制断点；`TextLayout::breakLines()` 只在断点处贪心回退（仍守字素边界），强制换行符（`\n` / `\r\n` / `\v` / `\f` / U+0085 / U+2028 / U+2029）不画且 CRLF 只算一次。类表是 UCD 生成物（`src/Text/Unicode/Data/LineBreakData.php`，`tools/gen-linebreak-table.py`），官方判据在 `tests/Data/UCD-16.0.0/`；资源层与编码见 A277；按语言 tailoring（日/韩/泰）未做。

- **匹配顺序**：`FontFamily` 声明字体族，`DeterministicFontCollection` 按 `FontFace` 顺序回退。排序键按 CSS Fonts 4 §5.2：字宽 → 倾斜 → 字重，同序按注册序；字重 400/500 互为次选、≤400 先往轻、>500 先往重；斜体与倾斜互为次选。
- **家族与样式轴**：逻辑家族（`sans` / `serif` / `mono`）缺链时退默认链；显式家族名（`FontFamily::named('Microsoft YaHei')`）按 `name` 表家族名匹配，找不到返回空。样式四轴由 `TextStyle` 的 `weight` / `slant` / `width` 与显式 `variations` 给出（控件层对应 `weight()` / `slant()` / `fontWidth()` / `variations()`）。
- **可变字体**：`VariableFontFace`（`fvar` 轴）按请求自动派生 `wght` / `wdth` / `slnt` / `ital` 坐标（`slnt` 取轴负向极值、Normal 回轴默认值），坐标属于面身份，进 `fontKey`。
- **整形**：同一字体面内的 kerning / ligature / mark 定位 / 特性开关由 `TextShapingPort::shape(ShapeRequest)` 负责（AOT 下是 `NativeTextShaping` → `drift_text_shape` 的 HarfBuzz 桥）；请求带方向、`features` 与 `script`，run 由塑形器按 `(face, bidi 级别, script)` 切分。
- **降级**：桥不可用或输出不可信时退回逐码点度量，`features` 非空会记一次 `text/features-ignored` Diagnostic。要新增字体能力时接到这条链上，不要在绘制点临时判断。

双向文本由 UAX #9 处理（`BidiResolver` / `BidiResult`，见 A278）：

- **段落方向**：基础方向来自 `TextStyle::$direction`，文本控件默认取 `Directionality` 语境（`$context->textDirection()`），可用 `Text::make(...)->direction(TextDirection::Rtl)` 显式覆盖；`TextLayout` 行内按级别做 L1/L2 视觉重排并镜像成对括号，`Paragraph` 的 `caretX()` / `indexAt()` / `selectionRects()` 都按视觉顺序返回。
- **子树方向**：`Directionality::scope(TextDirection::Rtl, $subtree)` 声明子树方向；`padding(EdgeInsetsDirectional::only(start: 12, end: 8))` / `alignContent(AlignmentDirectional::topStart())` / `Align` / `Stack` 接受方向化类型，布局期解析成物理值。
- **布局镜像**：`Row` / `Wrap` 在 RTL 下镜像主轴；`Column` 交叉轴与竖直 `Wrap` 按 RTL 镜像坐标（列/行推进方向一起翻，A284）；`IconName::ArrowLeft/ArrowRight` 自动镜像；编辑控件方向键按段落方向互换左右。

Skia 光栅后端的**字面来源**归文本系统：

- **查找顺序**：`FontLocator::fontFiles()` 先找包内 `fonts/`（Noto Sans SC 常规 / 粗体，确定性 / 离线，注册为逻辑家族 `sans`），再按平台找系统字体（Windows `segoeui` / `Deng`、macOS `Arial` / `Arial Unicode`、Linux `DejaVu Sans` / `Noto Sans CJK`）。
- **全量扫描**：`FontLocator::faceFiles()` 另扫包内与系统字体目录的全部字体面（含 TTC 每个 face，TTF/OTF/TTC 都收）；`AppScope::metrics()` 把 `fontFiles()` 注册到 `sans`，把 `faceFiles()` 按 `name` 表家族名注册（`TtfFace` 只读文件头与小表，cmap/hmtx 首次查字形时才读），一个都找不到才退内置位图面并记 Diagnostic。
- **过桥**：每个面给出 `fontKey()`（`ttf:<faceIndex>:<轴坐标>:<路径>`，如 `ttf:1:wght=600:C:\Windows\Fonts\msyh.ttc`）与 `glyphId()`；`SkiaCanvas` 按 `fontKey + glyphId` 过桥，后端只打开对应面（TTC 下标 / 可变轴坐标）按给定字形号绘制，不按码位选面或回退；`glyphId = 0` 不画。
- **确定性**：不带字体包也能显示中文（系统字体兜底），跨机字形仍可能不同；要确定性渲染就随包带 `fonts/`。`DRIFT_DISABLE_BUNDLED_FONTS=1` / `DRIFT_DISABLE_SYSTEM_FONTS=1` 可单独验每层。

脚本分段与特性：

- **脚本分段**：`DeterministicShaper` 用 `UnicodeData::script()`（UAX #24，表 `ScriptData` 为 UCD 16.0.0 生成物）把 run 按 `(face, bidi 级别, script)` 切开，Common / Inherited 继承相邻强脚本，显式传给 HarfBuzz（不再靠推断）。
- **特性与轴坐标**：OpenType 特性用 `TextStyle::withFeatures(['tnum' => true, 'liga' => false])` 或控件 `features()` 开关；可变轴坐标用 `withVariations(['wght' => 650.0])`。
- **彩色 emoji**（A282）：`TtfFace` 解析 COLR v0 / CPAL / glyf 轮廓，`ColorGlyphFace::colorGlyphLayers()` 给调色板色与 em 空间 TrueType 轮廓点（`[x, y, onCurve]`，曲线细分留给光栅器，见 A284）；Skia 按 `fontKey + glyphId` 原生画（ZWJ 家庭合成单一字形），软光栅经 `Path::quadTo` 逐层 `drawPath` 填色，CBDT / sbix 退单色位图并诊断一次；`FontManager::registerFallback()` 把彩色字体挂到每条家族链末尾。
- **规范化**（A283）：`Normalization` 提供 `nfc` / `nfd` / `nfkc` / `nfkd` / `equals` / `isNormalized`（见 A283）；这是独立 UCD 能力，**不接管渲染管线**——保留原始 UTF-8 字节偏移，HarfBuzz 靠 GPOS 定位 NFD 组合符；需要规范化文本（搜索键、比较、外部交换）时显式调用，返回的串与偏移天然同尺。Hangul 音节按算法分解/合成，官方 `NormalizationTest.txt` 全量通过。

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
- **默认链认候选文件名，命名家族认 `name` 表族名**：逻辑家族（`sans` / `serif` / `mono`）的默认链走包内字体或平台候选文件名，不依赖 fontconfig / 注册表索引；显式家族名（`FontFamily::named('Microsoft YaHei')`）与系统字体枚举读 `name` 表族名匹配，枚举按目录排序保证确定性。系统换了字体文件名时默认链失配，但枚举出的命名家族仍可用。
- **没有回退缓存**：每个字形一次 `unicharToGlyph()`。Skia 内部有字形缓存，实测不是瓶颈；真要加就照 Skia Paragraph 的 `FallbackCache`（LRU）形态，别自己发明。

## 中文点阵字模是生成物

`CjkGlyphData` 是**生成物，不要手改**。它由 `tools/font-gen-glyphs.py` 从 Noto Sans SC 在 64px 上渲染、按面积覆盖度降到 16×16 二值位图写出；覆盖范围由 `tools/font-scan-chars.php` 扫描全仓字符串字面量得到，收集所有非 ASCII 字符（汉字、中文标点、箭头等）。手写那部分字模在 `DeterministicFontData` 里优先，本表只补缺。

重生成命令：

```bash
php tools/font-scan-chars.php && python tools/font-gen-glyphs.py
```

新增中文字面量后必须重跑，否则新字**静默无墨**——运行时只读这份固定数据，没扫到的字落到 `NotdefFontFace`，它给确定性步进让布局不塌，但画不出墨，也不报错。图标不要走字体私有区码点：字模脚本扫的是源码里的中文字面量，扫不到图标码点，同样会零宽隐形。图标用矢量 `Path`（`IconSet::path(IconName, float): Path`）。

## 缺字与回退

`DeterministicFontCollection` 按链回退：`TtfFace` 有真实字形时用真字形；没有时用位图面；链尾是 `NotdefFontFace`，缺字不崩、画占位。`BitmapFontFace` 的契约是"没有这个字形就交回缺字"，而不是画一个自己编的方框。`TtfFace::rasterizeGlyph()` 按字形号反查 cmap 后委托给构造时给的字形源，没给或没有码位映射（纯 GSUB 字形）就返回 null——不静默画方框。

所以"页面上有字没显示出来"先查两件事：字面量有没有被扫进字模生成物；字体链里有没有能 rasterize 该码位的面。`Notdef` 不报错正是它的设计，别指望异常帮你发现。

## IME 接入点

**框架自绘预编辑串（带下划线），候选窗仍归系统输入法。** 三端桥把原生回调译成同一种 `Drift\Input\ImeEvent`（`preedit` / `commit`，偏移已是 UTF-8 字节），框架统一维护组字区间与渲染（A289 改判 A188 的「系统绘制」取舍：macOS `NSTextInputClient` 的 marked text 只能由应用画，三端再各写一套会漂）。

三条真实路径：

- **候选窗定位**：`TextEditingBridge::imeCaretRect()` 算逻辑像素的 `[x, y, h]`，经 `Application::imeCaretRect()` 交给 `EventLoop`，再由 `Platform::imeCaret($windowHandle, $rect)` 按各平台设备像素比落进壳里。第三方输入法靠取插入符矩形定位候选窗，自绘窗口不登记候选框就永远不出现，所以这条不是可选项。焦点判据是"焦点 state 是 `EditableText` 且 `isEditing()`"，只在 `TextEditingBridge::editingText()` 一处；取矩形由编辑面自己给**窗口坐标**（`EditableText::caretRect()`）：实现穿过包装层找真正的字段盒（`findBox()`），用 `RenderBox::absoluteOrigin()` 加绝对原点，`TextEditingBridge` 只投影成 `[x, y, h]` —— 不按焦点元素的 `effectiveBox()` 猜锚盒（带 label 时那是包装 Column 的盒，会偏一个 label 高）。`CoordinateChainTest` 把带 label 的单行 / 多行字段坐标写死。
- **组字与提交**：`TextEditingBridge::dispatchIme()` 只投给焦点里正在编辑的 `EditableText`（`applyIme(ImeEvent)`）；`TextDraft` 的组字区间在 `buffer` 里但 `committedText()` 去掉它，不进 `onChanged`、不进撤销栈；`TextChange::Compose` 表示"只有预编辑串变了"（重画不通知），`commitComposing()` 还原组字前状态后走一次普通输入（长度上限 / 格式化 / 一步撤销）。组字中按撤销或 Esc 只取消组字（表格不退出编辑）；非 IME 编辑动作先取消未提交组字；失焦时按原样提交（不丢输入）。每次 IME 提交独立撤销，不与前一次输入合并。`TextFieldBox` / `TextAreaBox` / `InlineEditorBox` 把组字区间传给 `RenderTextField` / `RenderTextArea` 画 1px 底线。编辑框排版走 `TextMetricsProvider::layout(..., preserveTrailingWhitespace: true)`：最后一行尾空格参与几何，插入符才会跟着刚打下的空格右移；静态文本仍裁尾空白（不影响宽度 / 对齐）。
- **三端桥**：Win32 读 `GCS_COMPSTR` + `GCS_CURSORPOS`（预编辑）与 `GCS_RESULTSTR`（提交），`WM_IME_ENDCOMPOSITION` 发空 preedit；输入法锚点用透明 2×2 系统 caret（`GetCaretPos` 仍需位置给候选窗，可见竖线只由框架画一根）；macOS `DriftView` 实现 `NSTextInputClient`（`setMarkedText` / `insertText` / `unmarkText` / `firstRectForCharacterRange`），组字中可打印键不抢发 key、交给 `interpretKeyEvents:`，`setMarkedText` 按选区末端映射光标与左侧选区；X11 优先 XIM `XIMPreeditCallbacks` 回调（不支持该风格的输入法回退 `XIMPreeditPosition`：系统自绘、框架不画下划线，提交仍走 `ime commit`）。

**真机验收**：Windows 输入法已由用户真机验证可用（2026-12-21）；macOS 中文输入法与 Linux ibus / fcitx5 人工门未跑。X11 位置回退下预编辑串由系统自绘（框架不画下划线）。

## 多语言：语境值与消息表

主题回答"画成什么样"，**语境值**回答"在什么语境里"（用哪种语言、从哪边读）。两者都沿树继承，但互不牵连。

根语境值在**构造期**装一次：

```php
parent::__construct();

// ★ 建一次并留着：`withEnv()` 按快照身份判等，每次现造一份会让"没变"判不出来。
$this->setEnvironment(EnvironmentValues::of(new Locale('zh-CN'))
    ->withKey(Messages::class, new ArrayMessages([
        'calendar.weekday.1' => '周一',
        'calendar.month.12' => '十二月',
    ])));
```

`environmentValues()` 是 `final` 的只读口（唯一写入口是 `setEnvironment()`）—— 覆写它返回一份现造的快照看起来无害，实际会让每次主题事件都全树重建。

子树局部换（这一屏英文）：

```php
EnvironmentScope::make(
    EnvironmentValues::of(new Locale('en'))
        ->withKey(Messages::class, new ArrayMessages(['calendar.weekday.1' => 'Mon'])),
    $page,
);
```

控件里读：`$ctx->locale()` / `$ctx->messages()` / `$ctx->env(Foo::class)`；**取一段文案用 `$ctx->text('key', '缺省文案')`**——它按**应用表 → 框架随包表 → 你给的缺省值**三级回退（而不是 `translate()` 会返回的 key）。接一个新控件就一行：

```php
Text::make($ctx->text('my.hello', '你好'))
```

四条边界：

- **不做向上查找**：值在下发时就已解析进快照，读是一次按键；没有 provider 链。
- **接口槽要显式键**：`of()` / `with()` 按运行时类索引，所以 `Messages` 这种接口槽用 `withKey(Messages::class, $impl)`。
- **缺失要有可见语义**：`Messages::translate()` 缺条目返回 key 本身（漏翻译看得见）；要回退自己的默认文案就用 `text()`（它内部先 `has()`）。
- **合并而非替换**：`ThemeScope` 是整份换主题，`EnvironmentScope` 是按键合并 —— 只声明 locale 的 scope 不会把外层装好的消息表弄丢。

`CalendarView` 是现成例子，它的键名是**公开契约**：

| 键 | 含义 | 缺省回退 |
|---|---|---|
| `calendar.weekday.1` … `.7` | 周一 … 周日（ISO 8601 序，不是 JS 的周日 = 0） | `一` … `日` |
| `calendar.month.1` … `.12` | 一月 … 十二月 | `n 月` |
| `calendar.title.day` | 日视图标题，取 `:year` 与 `:month`（**月名**，不是数字） | `:year 年 :month` |
| `calendar.title.year` | 月视图标题，取 `:year` | `:year 年` |
| `calendar.title.span` | 年视图标题，取 `:from` / `:to` | `:from - :to` |
| `calendar.step.prevMonth` / `.nextMonth` | 日视图翻页箭头的无障碍文案 | 上个月 / 下个月 |
| `calendar.step.prevYear` / `.nextYear` | 月视图同上 | 上一年 / 下一年 |
| `calendar.step.prevPage` / `.nextPage` | 年视图同上 | 上一页 / 下一页 |

逐条回退，不是整块丢：只给 `calendar.weekday.1` 时，其余六列仍是内置中文。

★ 翻页文案**不拼接**（不是 `上` + `个月`）：英文是 `Previous month`、法语是 `Mois précédent`，语序不同。每种组合一条完整 key，别让译者去猜拼接规则。

★ **值对象不负责本地化**：`YearMonth::label()` 给的是中文形态（`2026 年 10 月`），框架侧已零引用 —— 日视图标题走 `:year` + `:month` 两个占位符，`:month` 取的是 `calendar.month.N`（月名键），所以应用只要翻过月名，标题语序也跟着对（英文 `:month :year` ⇒ `October 2026`）。`LocalTime::label()` / `LocalDateTime::label()` 同一定位：日志 / 调试 / 示例拼串用（恒 `:`、恒补零，见下节"根格式"），界面文案一律走 `$ctx->text()` 与 `$ctx->dateFormat()`。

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
| `error.placeholder.source` | `ErrorPlaceholder` 次行，取 `:source` | `位置：:source` |
| `error.placeholder.label` | `ErrorPlaceholder` 次行，取 `:label` | `上下文：:label` |
| `error.unknown` | 错误边界拿不到异常消息时 | 未知错误 |
| `async.idle` / `.loading` / `.error` / `.retry` | `AsyncView` 三态的默认支 | 尚未加载 / 加载中… / 加载失败 / 重试 |
| `async.unavailable` | 源返回的不是 `AsyncValue` | 异步状态不可用 |

`->placeholder('...')` 这类**显式参数压过消息表**：消息表给的是"默认语言"，不是"唯一语言"。

**英文随包发货**：`BuiltinMessages` 带一张 `en` 表，所以应用装不装 i18n，`Locale('en')` 下的框架文案都是英文 —— 这些字符串应用根本没写过，没法自己翻。中文不另发一张表：上表"缺省回退"那一列就是 `zh`。应用自己的表逐条压过它，不需要"替换整份"的机制。

★ **随包表不会自己生效**：没调 `setEnvironment()` 的应用，`locale()` 是 `null`，三级回退直接落到源码缺省（中文）—— 英文系统上也是中文。想让系统语言说话，就得在组合根协商一次（见下节）。

加一门语言（框架侧，不是应用配置）= `BuiltinMessages::TABLES` 一行 + 一张 `const` 表，不动任何控件。

对账由 `php tools/i18n.php` 做（`verify` 的 `i18n` 步），两个维度：

- **键集合**双向：源码里的字面量键必须在表里，表里的键必须有人用。它按 `->text('…', '…')` 这个**形状**扫，所以键要写在实参位置，别先塞进变量（`[$key, $fallback] = match(...)` 这种就查不到，漏翻只在某个视图里露中文）。
- **占位符集合**：源码缺省里的 `:name` 必须与每条表条目**逐名一致**（只比集合不比顺序，语序由译文决定）。表里写成 `:months` 而代码传 `month` ⇒ 英文界面直接露出 `:months`，中文却一切正常 —— 这类漂移光看中文永远发现不了。
- **家族连续**：动态键家族（`calendar.month.` / `calendar.weekday.`）的编号必须从 1 连续到 N —— "翻了一半"（少一条 `calendar.month.6`）时那一格会静默回退中文，而"这一族有翻译"这条判据照样绿。非数字后缀的家族没有"第几格"的概念，不硬判。

缺省文案因此**必须是字面量**（占位符从它读）；动态家族键（`'calendar.month.' . $n`）的缺省是算出来的，只参与键集合那一维。

### 日期与时刻怎么排

同一串 `2026-10-29` 在英文界面是 `10/29/2026`、德文是 `29.10.2026`、中文是 `2026/10/29`。排版跟着 locale 走，入口只有一个：

```php
$ctx->dateFormat()->date($localDate);          // 10/29/2026
$ctx->dateFormat()->time($localTime);          // 09:05
$ctx->dateFormat()->time($localTime, true);    // 09:05:07
$ctx->dateFormat()->dateTime($localDateTime);  // 10/29/2026 09:05
```

没有 `BuildContext` 的地方（日志、测试、`State` 之外的代码）用 `DateFormat::of($locale)`；`of(null)` 给的是**根格式** `2026-10-29` / `09:05` —— 与引入本地化之前逐字相同，所以"没装 i18n"的应用不会看到日期变样。`LocalTime::label()` / `LocalDateTime::label()` 就是这条根格式，别拿它当界面显示。

数据是 CLDR 49 的 `dateFormats.short` / `timeFormats.short` 派生的**顺序 + 分隔符**（656 个标签，生成物入库，生成器 `tools/gen-date-format-table.py`，输入 sha256 记在文件头）。回退链与随包消息表同一条（`Locale::parents()` 只砍子标签），一条都没命中 ⇒ 根格式 —— 未收录的标签不会"猜"成别的语言。

四条边界（缺的读出来是**纯数字形态**，不是错译）：

- **恒补零、恒 24 小时**：`2026/01/05`、`09:05`。不补零会让日期在界面上随天跳动，而 12 小时制要 AM/PM 的译文；
- **不做月名**：`MMMM` 那种形态要逐语言 12 个月名，已有的 `calendar.month.N` 是给 `CalendarView` 的，日期串要不要月名是另一个决定；
- **不做非拉丁数字**（`arab` / `deva` 数字系统）与时区 —— 值类型是"本地日期/时刻"，没有时区语义；
- **不做相对时间**（"3 天前"）与复数。

改表请改生成器再重跑，别手改 `DateFormatData`：它是生成物，结构不变量只在生成器里断言。`DateFormat` 住 `Widget` 层（它读 `LocalDate` 等值类型），表住 `Text` 层（与 `Locale` 同层）。

### 数字怎么分组

`1234567.5` 在 `en` 是 `1,234,567.5`、`de` 是 `1.234.567,5`、`hi` 是 `12,34,567.5`（先三位、其后两位）、`fr` 是 `1 234 567,5`（分组符是窄空格）。

```php
$ctx->numberFormat()->format(1234567.5);      // 1,234,567.5
$ctx->numberFormat()->format(1234.5, 2);      // 1,234.50（固定两位，不去尾零）
NumberFormat::of(null)->format(1234567.5);    // 根格式，用在没有环境的地方
```

数据是 CLDR 49 的 `decimalFormats`（latin 数字系统的 `standard`）派生的**小数符 + 分组符 + 主/次组位数**（657 个标签，生成物入库，生成器 `tools/gen-number-format-table.py`）。两种分隔符都用**分隔符编码**（`小数符|分组符|位数`）而不是按下标切：`fr` 的分组符是窄空格（U+202F）、`tok` 是不换行空格，按字节切会切碎多字节字符。

四条边界：**负号恒 ASCII `-`**（CLDR 的 `−` 变体只差字形）；**非拉丁数字不做**；**百分比 / 货币 / 紧凑形态不做**（`1.2K` 那类要另一套数据与消费者）；**小数位不按语言收窄** —— 全部 locale 的 `standard` 都是最多 3 位、最少 0 位，要固定位数就自己传。

表格里用它：`TableColumn::numeric()` 按语言分组、按语言用小数符，并**默认右对齐**（显式 `align()` 优先，与调用顺序无关）。它只管**显示** —— `Ctrl+C` 与原地编辑拿的是原值（`1234.5`），那是数据；要改复制形态写 `copyText()`。

### 谁能读到语境值

只有**产生子描述**的地方：`StatelessWidget::build()` / `State::build()` / `MultiChildRenderObjectWidget::buildChildren()` / 浮层面板的内容工厂。渲染盒（`RenderBox`）**拿不到** `BuildContext` —— 它只管几何与绘制，而文案在描述期就已经定好了。

这条边界是刻意的：加一个能本地化的控件永远不用动渲染层。反过来说，若某个控件的新文案在 `createRenderObject()` 里拼，那一定是设计错了位置。

**换语言有运行时入口**：`$app->setEnvironment($snapshot)`。它与换主题、换窗口档走**同一条**下发路径（`AppShell::pushContext()` → `Element::applyContext()`）：无状态节点立即重建，有状态节点标脏等帧末 settle。`with*()` 在值没变时返回同一实例，所以换语言不会顺带重建只读主题的控件，反之亦然。

```php
$this->setEnvironment(EnvironmentValues::of(new Locale('en')));
```

生效时机是**下一次 settle**（无状态节点当场，有状态节点帧末），不是"立刻可见"。

★ `EnvironmentScope` 下这条短路**不生效**：`childContext()` 每次都要把外层快照与自己合并出一份新的（合并结果依赖外层，而把合并结果记忆化等于往 Widget 这个值对象里塞缓存）。所以 scope 那棵子树每次下发都会重建 —— 代价限于该子树，别拿 scope 当"省重建"的手段。

`Locale` 不只有标签：`language()` 是主语言，`parents()` 是回退链（`zh-Hant-TW` ⇒ `zh-hant-tw` / `zh-hant` / `zh`），随包表按这条链由具体到泛化找（`en-GB` 命中 `en`）。链在 `-u-` / `-x-` 扩展段之前截断。

### 系统语言从哪来

`Platform::uiLanguages()` 是**进程级**查询（与 `configDir()` 同类，不需要窗口句柄）：BCP 47 标签列表，用户最想要的在前。答不上来返回**空数组**——与"用户没偏好"同一处理（都落到应用默认），所以它不是可空壳服务。

Win32 走 `GetUserPreferredUILanguages(MUI_LANGUAGE_NAME)`：拿到的是 `en-US` 这种 BCP 47，不是旧式 LANGID（否则要再维护一张映射表，还会与 `GetUserDefaultLocaleName` 分叉）。X11 读 `LANGUAGE` → `LC_ALL` → `LC_MESSAGES` → `LANG` 第一个非空的，去掉 `.codeset` / `@modifier`，`_` 换 `-`；`C` / `POSIX` 丢掉——它们的意思是"不要本地化"，不是"一门语言"。

框架不替应用决定装哪几门，所以协商在**组合根**做一次，构造期灌进去（`examples/users` 是样板）：

```php
$locale = LocaleNegotiator::negotiate(['zh-Hans', 'zh-CN', 'en'], $platform->uiLanguages())
    ?? new Locale('zh-CN');   // 没匹配上就用默认（列表第一项）
$app = new UsersApplication($locale);
```

`negotiate($available, $preferred)` 是**纯函数**：`$available` 是应用有表的那几门（框架不知道这个知识），`$preferred` 是平台回答。按偏好顺序、每门语言由具体到泛化（`parents()`）找第一个命中的。

**声明要按系统报的形状写**：Windows 的 MUI 列表给 `zh-Hans-CN`（带 script），而 lookup 只从**尾部**截断 —— `zh-Hans-CN` 截到 `zh-Hans` / `zh`，永远截不到 `zh-CN`。只声明 `zh-CN` 的简体应用在中文 Windows 上会**静默落到默认值**，现象与协商成功一模一样（都是中文）。所以简体表要么声明 `zh-Hans`，要么两种写法都列上；这条是 `examples/users` 的真机探针抓出来的。

**不做近似匹配**：`zh-TW` 不命中 `zh-CN`。两者共享 `zh` 父级，但把繁体用户悄悄塞进简体比"用默认"更难排查。返回 `null` 不是失败，是"这次没匹配上"这个信息——日志、埋点、语言开关都靠它。

不做复数 / 嵌套 / ICU：那要 CLDR 的复数规则与语法树，桌面文案绝大多数用不上；真需要时按 `Messages` 另写实现，契约不动。占位符只做字符串替换（`:name`），不做数字本地化 —— 传进来之前用 `$ctx->numberFormat()` 格式化（日期/时刻与数字的分组已按 CLDR 子集做，见上面两节）。

## 相关

- [约束布局实战](./layout.md)
- [语义与无障碍](./semantics.md)
- [用 Widget 组合界面](./widgets.md)
- [渲染模型](../concepts/rendering.md)
