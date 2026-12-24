# 渲染

> 这篇说明 RenderBox 如何单遍约束布局、Canvas op 流与三个实现如何分工、能力位与 Optional 如何显式失败，以及确定性的来源。

## 速览

- 布局单遍、纯函数：约束下行、尺寸上行，没有 `measure` / `place` 两步。
- Canvas 是可录制 / 可回放的 op 流；新增 op 漏补回放分支会响亮失败，不静默丢像素。
- 缓存归设备级、窗口关闭释放；命中帧与首帧逐像素一致。

## RenderBox 单遍约束布局

布局是单遍的：`RenderBox::layout()` 是 `final`，子类只实现 `performLayout(BoxConstraints): Size`。约束从父往下传，尺寸从子往上回，父再给子盒定位，整个过程是纯函数。没有 `measure` / `place` 两步分离。

`layout()` 做几件固定的事：调 `performLayout()` 拿测量尺寸；做上界检查，只有**超出上界**才算违反，下界提升是父盒把尺寸定死的本职工作；把结果钳回约束内。`final` 保证这条检查只有一处，子类绕不过。

几处关键契约：

- **父管挂接，子不自定位**：`setOffset()` 只有父写；子盒的偏移住在内容盒坐标里。
- **内禀测量**：`intrinsicWidth()` / `intrinsicHeight()` 带另一轴重算，供父盒询问。
- **弹性与溢出意图**：`flex()` 与 `overflow()` 由容器读取，会超的容器必须声明自己的策略。
- **画到盒外即失败**：超出上界走响亮失败；窗口驱动的尺寸把违规降级为裁剪加一条诊断，因为客户区归用户，拖到很小或从小尺寸重启不该弹中止框；纯布局与快照仍然中止。
- **无界用 `INF`**，不拿 0 当哨兵。

命中测试 `hitTest()` 越界返回 `null`，子节点**逆序**问（后画的在上），子都不中则返回自己，于是容器吞掉事件而不穿透。绝对原点只有 `absoluteOrigin()` 一个出处，沿父链累加偏移；命中、IME 候选框、菜单锚点与语义几何都走它，自己沿 Element 链累加会重复计算。

## Canvas op 流

`Canvas` 是**接口**而不是最终类。节点在 `paint($canvas)` 里直接画，画布在画每个子盒前已经 `translate` 到盒原点，所以 `paint()` 内部以 (0,0) 为盒左上角。

op 流是扁平的：保存与恢复、变换、裁剪栈、图元绘制、层与帧末自证都在同一条流上。几个值得记住的方法：

```php
$canvas->save();
$canvas->translate($dx, $dy);
$canvas->pushClip($rect);
$canvas->drawRect($rect, $paint);
$canvas->drawParagraph($paragraph, $paint, $x, $y);
$canvas->popClip();
$canvas->restore();
$canvas->assertFrameBalanced();
```

两条纪律：

- `translate()` 只改 PHP 侧偏移，**不调用后端变换**；每个 draw 自己把偏移加进坐标。新 op 若照「几何交给画布 translate」的写法，会落在画布原点、被盒裁掉，真机完全无墨而解释器全过。
- 状态栈必须显式配对，`assertFrameBalanced()` 在帧末检查是否回到基线。接口只要求「帧末归位 + 调用方显式配对」，不规定后端内部用几条栈。

生产路径**每帧先录后放**：`Frame::run()` 把主树与浮层录进一张新的 `DisplayList`（与损伤区构成不可变 `Scene`），再按损伤裁剪回放到表面画布（真机 `SkiaCanvas`，无头 golden 参考档同样走 `SkiaCanvas`（经原生壳），无桥替身才用 `RasterCanvas`）；`RecordingCanvas` 同时用于重绘边界缓存、测试夹具与 golden。

## 三个实现

| 实现 | 面向 | 特点 |
|---|---|---|
| `RasterCanvas` | 纯 PHP 软光栅：测试替身与无桥 golden 过渡档（`--backend=soft`） | 天生可移植；对多数扩展能力是降级近似，状态用多条独立栈 |
| `SkiaCanvas` | 默认真机后端 | 走真 Skia；变换与裁剪共用一条保存栈，PHP 侧镜像栈深 |
| `RecordingCanvas` | 录制 | 把 op 录进 `DisplayList`，供回放、快照与 golden |

## 能力表与 Optional 显式失败

`CanvasCapabilities::PROFILES` 是唯一事实源：

- 每个后端 profile（`soft-raster` / `skia-cpu` / `skia-gpu`）逐 op 登记档位；`capabilities()` 返回对应的 `CapabilityTable`，调用方查一次即可，不在每次绘制时查。
- `RECT` / `TEXT` / `SAVE` / `CLIP_RECT` 等原语无条件支持，不进表。
- `skia-gpu` 只声明能力档位，尚未启用（deps 未开 Ganesh；GPU 主路径按 A287 延后）。

档位相对参考语义（Skia CPU）判定，三档：

- **exact**：与参考语义同义，如椭圆与直线。
- **approximate**：能画但有登记降级——虚线退实线、背景模糊为空实现、图像最近邻 blit。把近似当支持读，会以为两后端等价——所以 golden 的参考基线必须走 Skia（`--backend=skia`），只跑 Raster 验不出画质差异。
- **unsupported**：`soft-raster` 的 `shadow`；直接发 `drawShadow` 会响亮失败。

缺位怎么处置由调用方决定：有的降级形状，有的跳过这一笔，只有不查表直接发 Optional op 才走 `unsupportedOp` 响亮失败。这三条不是同一条规则。

阴影是最完整的一处例外：`ShadowPainter::paint()` 把「真模糊」与「三层递减外扩」两条路都收在自己里面，调用方不查位、也不写降级形状。理由是这个 op 的语义只有一种（矩形 + 圆角 + 偏移 + 扩散），降级不该由每个控件重写一遍；而 `ShadowPainter` 的入参里没有「盒内已扣多少留白」，所以两种留白模型都能直接用它。

逐 op 的降级说明登记在 `CanvasCapabilities::NOTES`，契约测试对账 profile 覆盖、档位合法与后端声明；新增 op 不登记、某 profile 漏列、后端 profile 名不符，都会咬红。

## DisplayList 可重放与 golden

`DisplayList` 用连续的 `OP_*` 常量记录绘制命令：

- **封闭性**：`record()` 拒绝未知 op；`replay()` 对未处理的分支响亮失败，新增 op 漏补分支不会静默丢像素；`assertBalanced()` 检查保存、裁剪、层三种栈深。
- **保留层**：`Layer` 经 `Canvas::drawLayer()` 以 `OP_DRAW_LAYER` 引用进命令流；属性可变，改透明度 / 变换 / 裁剪不重录，回放时读当前值。
- **两端同语义**：`RasterCanvas` 的离屏层与 Skia 一样，层内先合成再按 alpha 混合。

录制层的能力表必须等于回放端：`RecordingCanvas` 默认取 `soft-raster` 的能力表，要求「全录」的调用方显式传 `skia-cpu` 能力表；显式全录记下的阴影 op 若回放端是 Raster，就会在回放时响亮失败。这避免「录的时候有、放的时候静默没有」。

因为命令流可重放，同一份 op 可以打到不同后端做逐字节比对。golden 分原语与整页两套基线，每套按后端分开存（`expected.<backend>.rgba.gz` + 环境指纹 `meta.<backend>.json`）：参考档 `skia` 走生产 Skia CPU + 包内 Noto 真字体 + HarfBuzz 整形，`soft` 是无桥开发替身（内置位图字模）。原语基细粒度定位 op 差异，整页基覆盖组合后的画面。真窗口受 DPI 与时序影响，不能当基线。

## 层内容光栅缓存

`PictureLayer` 重放不再逐条展开：`Canvas::drawPicture()` 把命令流交给画布，命中缓存时按位图合成。

- **归属**：缓存归 CPU 档表面（`CanvasSurface` 持有 `RasterCache`，窗口关闭随表面 `release()` 释放），不归进程；默认 32MiB 与按类条目上限（层瓦片 64 条，见「设备资源表与条目缓存」）。
- **缓存键**：「内容身份 + 设备网格外接框 + dpr」；内容身份取 `DisplayList::id()`（录完即不可变，重录换新身份 ⇒ 自动失效）。
- **一次性内容**：首次只登记、第二次才光栅成位图，避免滚动时每帧产生一次性瓦片。

只有自足且能定界的命令流才缓存：

- **不缓存**：含活层引用（`OP_DRAW_LAYER`，属性可能被改）或背景采样（`OP_BLUR_BACKDROP`）就退回直画。
- **逐像素一致**：缓存路径把平移吸附到设备像素网格（`round(offset·dpr)/dpr`），位图按零偏移设备网格光栅，首帧直画与后续命中帧逐像素一致。
- **合成**：`RasterCanvas` 按预乘 source-over 合成（不透明行整段切片）；`SkiaCanvas` 用 `SkImages::RasterFromPixmapCopy` 快照保留 alpha 后 1:1 合成。
- **量具**：局部更新帧成本用 `tools/local-frame-cost.php` 量（整帧 / 局部损伤 / 层缓存动画 / 滚动帧）。

## 设备资源表与条目缓存

`RasterCache` 是 `CanvasSurface` 持有的设备级资源表：

- **四类共享**：层瓦片、字形掩码、图像、路径共享默认 32MiB 字节预算与全局 LRU，按类条目上限（64 / 4096 / 64 / 512）与分类统计命中 / 未命中 / 逐出。
- **条目契约**：每个条目实现 `bytes()` / `release()`；单条超预算不入表，由调用方释放后端句柄。
- **释放**：窗口关闭时 `AppShell::willDestroy()` 调 `RenderSurface::release()`，画布与缓存一并释放。
- **例外**：Skia 字形掩码由 Skia 引擎内部 strike cache 持有，不在设备表重复缓存；软光栅字形掩码、图像 / 路径资源归设备表，GPU 纹理图集随 P4。

- **字形掩码**：`GlyphMask` 键为 `fontKey + glyphId + codepoint + 像素字号`，存覆盖率并预摊非零墨点表；颜色不参与键（换色复用、绘制时按当前色混合），命中路径只遍历墨点并内联 source-over。层瓦片的离屏光栅使用同一张设备表，不再重复光栅字形。
- **图像**：软光栅 `ImageTile` 按 `图像身份 + 源区 + 目标设备尺寸` 缓存最近邻采样后的紧凑 RGBA，裁剪/落点/颜色不参与键，平移命中；不透明且无路径裁剪走整行切片。Skia `ImageResource` 持有上传后的 `SkImage` 句柄，逐出/释放时调 `drift_skia_release_image()`。
- **路径**：`Path::signature()` 是命令表指纹，任何修改即重算；软光栅 `PathGeometry` 缓存设备空间扫描线跨度表（填充与描边对称差统一成每行区间，裁剪在绘制时夹取），颜色/渐变/裁剪不参与键；Skia `PathResource` 缓存 `SkPath`（打包几何与设备位置、dpr 入键）。无设备资源表或超预算时退回原直画路径，保证 golden 与 smoke 口径不变。

## 文本度量与字体栈

文本栈三拆：度量、整形、编辑各管各的。度量归框架自己，用确定性实现，不外包给系统文本 API——系统 API 在无窗与跨平台下不可复现，而 golden 要求同输入同像素。

- `TextMetricsProvider` / `DeterministicMetricsProvider` 负责度量，`TextShaper` / `DeterministicShaper` 负责字形归属与定位；同面内的 GSUB/GPOS（kerning、ligature、mark 定位、特性开关）经 `TextShapingPort::shape(ShapeRequest)`（AOT 下是 `NativeTextShaping` → `drift_text_shape` 的 HarfBuzz 桥）整形，无桥或输出不可信时退回逐码点度量。run 按 `(face, bidi 级别, script)` 切分（A281），script 由 UAX #24 数据（`ScriptData`）给、显式传给 HarfBuzz。
- `FontCollection` / `DeterministicFontCollection` 管字体回退链，`FontManager` / `FontLocator` 定位与加载。回退单位是**字素**：整字素共用一个面，基字与 mark 不会落到不同 run——跨面的 mark 定位与连字无从发生；没有面覆盖整字素时退回基字面。
- `FontFace` 有三种实现：`TtfFace` 解析真 TTF/OTF/TTC 做步进度量并给出 `fontKey` / `glyphId`（支持集合下标与 `fvar` 轴坐标，`VariableFontFace`），`BitmapFontFace` 走位图路径，`NotdefFontFace` 是链尾兜底——缺字画占位而不崩。系统字体枚举（含 TTC）按 `name` 表家族名注册，样式匹配按 CSS Fonts 4 §5.2 顺序（字宽 → 倾斜 → 字重 → 注册序，见 A284），彩色字体经 `registerFallback()` 挂全局回退链；彩色字形由 `ColorGlyphFace` 给软光栅 COLR v0 图层（TrueType 轮廓点保留曲线，`RasterCanvas` 经 `Path::quadTo` 逐层填色），Skia 按 `fontKey + glyphId` 原生画（见 A282）。UAX #15 规范化（`Normalization`，见 A283）是独立 UCD 能力，不进渲染管线：文本保留原始字节偏移，字形 cluster 单调不因规范化被改写；断行归 UAX #14（`LineBreaker`，见 A276），双向文本归 UAX #9（`BidiResolver` + `BidiResult`，见 A278）：段落级解析、行内按级别视觉重排（L1/L2）、RTL 镜像码位，`Paragraph` 的命中与插入符按视觉顺序映射。
- `TextLayout` 把文本、样式、最大宽排成 `Paragraph`（方向由 `TextStyle::$direction` 给，默认跟随 `Directionality` 语境）；字形位图在**回放时**才产生，录制代价与字形数无关。断行点由 UAX #14（`LineBreaker`）给（逻辑顺序字节偏移；强制换行符不画、CRLF 只算一次），`TextLayout` 只在断点处贪心回退；断行与省略号回退以**字素**为单位：一个字素摊成多个字形（组合重音、ZWJ emoji）时只在簇间断，簇内 cluster 区间重叠就不登记断点、回退时整簇一起退——否则重音会被甩到下一行行首。caret 与命中同住 `Paragraph`：字形覆盖的 cluster 是多字节区间（ligature、组合字素）时按字节在 advance 上线性插值，`caretX()` 与 `indexAt()` 严格互逆——否则光标进不去 "fi" 中间、点中间也命不中该字节；零宽 mark 与单字节簇退化为吸附簇首。编辑侧同口径：`TextDraft` 的插入符与 `TextBoundary` 的词/段扫描都按字素簇走，簇首定类、整簇进出——组合字素（基字 + 变音符）不会被双击选区或 Ctrl+← 从中间劈开。IME 只管候选窗定位：编辑面找到真正的文本盒并加绝对原点给出窗口坐标（`EditableText::caretRect()`），`TextEditingBridge::imeCaretRect()` 只投影成 `[x, y, h]`；组字窗交给系统画。

## 确定性来源

可重放不是凭空成立的，它来自几处主动注入：

- **字体度量**：确定性字体集合与预置字形数据，不依赖机器上装了什么；Skia 光栅化的字面来源由文本系统定位（可选包内 `fonts/` → 平台系统字体，都找不到退回内置位图面并记 Diagnostic），按 `fontKey + glyphId` 交给后端，只有跨机像素一致才需要随包附带 `fonts/`。
- **DPI 与视口**：由平台注入约束，视口为 0 有专门处理，不让布局读到含糊尺寸。排版不接收 dpr（逻辑单位），设备换算只在绘制侧：字形笔位经 `Scale::deviceX/deviceY` 落物理像素；golden 全在 dpr=1，另有跨 DPR 判据量 dpr=2 墨迹跨度应为 2 倍，守这条换算不被误删。
- **主题**：注入的 token，控件不读系统外观的当次结果。
- **时间**：帧时间戳由 `FrameClock` 注入，布局与渲染不读环境时钟；动画推进也走注入的时间戳。

加上布局是纯函数、`DisplayList` 可重放、能力位显式登记，于是同一输入可以在无窗环境里稳定产出可比对的像素。

## 相关

- [心智模型](./model.md)
- [帧管线](./frame-pipeline.md)
- [布局](../guides/layout.md)
- [文本与主题](../guides/text-and-theme.md)
