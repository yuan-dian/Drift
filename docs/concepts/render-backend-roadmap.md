# 渲染后端路线：文本真值、设备契约与 GPU 化

> 本页是渲染后端的能力路线与验收门槛，不是绘制 API 手册：文本语义归 Drift 自有，命令流后端中立，GPU 只是 Skia 的执行档位。机制背景见[渲染模型](rendering.md)，拍板结论见[裁决索引](../decisions/README.md)。

## 结论

Skia 上游同时具备 CPU 光栅与 GPU 渲染；Drift 当前启用的是 Skia 的 CPU 形态，不是能力上限。真正阻塞多后端的不是“缺 GPU”，而是三处耦合：文本语义与绘制绑在一起、后端身份与能力混在枚举与固定两列表里、画布资源释放按具体类型分支。

方向按第一性原则拆成四层不变量：文本语义、命令流、像素、呈现各自有唯一负责方。文本系统用 HarfBuzz 加轻量 Unicode 组件，不用 ICU；布局 DPR 无关；后端契约是 DisplayList 加设备、表面与资源句柄；GPU 是 Skia 的执行档位且需要平台 GpuContext；第二后端用一致性套件验证，不预设 TGFX；PHP 软光栅退为测试替身。

## 四层不变量

| 层 | 必须保证 | 归属 |
|---|---|---|
| 语义 | 同一文本、样式、字体集在任意后端下字形、advance、cluster、断行、命中、caret 逐值相同 | 文本系统（Drift 自有） |
| 命令 | 绘制命令流后端中立、可重放、逐字节可比 | DisplayList |
| 像素 | CPU 逐字节基准；GPU 像素容差加环境指纹 | 各后端 profile |
| 呈现 | surface 生命周期、DPI 变化、设备丢失、vsync、present 失败 | 平台端口 |

## 目标架构

```text
应用与控件（PHP）
  └─ Text / EditableText / RichText / 业务页面
        │
文本系统（Drift 自有，后端无关）
  字体库 · 回退分段 · HarfBuzz 整形 · bidi/断行/字素 · 布局/命中
        │  中立字形：fontKey + glyphId + cluster
DisplayList（命令流 · 资源句柄 · 损伤区 · 图层缓存）
        │
RenderDevice / Surface（按设备能力协商）
  Skia CPU · Skia GPU（可选）· TGFX（仅按需）· 录制/一致性套件
        │
平台端口：窗口 · GpuContext · DPI · vsync · IME
```

## 关键判断

### 文本系统

- 完整一层，不是只加一个整形端口：字体库（稳定 `fontKey`、样式匹配、内置与系统字体）、回退分段、bidi/script 分段、HarfBuzz 整形、字素与断行、Paragraph 与命中/caret。
- 管线顺序：style runs → bidi（模型先留位）→ script itemization → **字体回退分段** → HarfBuzz → 断行 → 行盒/Paragraph。回退分段是“度量与绘制解析到不同字体”的根因。
- 依赖选 HarfBuzz 做 GSUB/GPOS/kerning/mark；bidi、断行、字素用轻量 Unicode 组件（FriBidi / SheenBidi、libunibreak、UAX#29 小表）。**不引入 ICU**：数据文件与体积破坏单 exe 自包含。
- 布局 DPR 无关：逻辑单位加分数 advance，栅格化时才做设备量化与亚像素定位；shaped run 与 paragraph 缓存跨 DPI 复用，跨屏换 DPI 不重排。
- 字体资产：内置可变字体或多字重族，`fontKey` 指到具体 face；系统字体只做覆盖回退；字体注册变更使整形与段落缓存失效。
- 值对象：`FontKey`、`GlyphId`、`TextRange`（统一字节偏移）、`ShapedGlyph(glyphId, fontKey, clusterStart, clusterEnd, advance, offsets, affinity)`、`ShapedRun`、`Paragraph`。
- 编辑几何：caret/selection 与绘制共用同一 Paragraph，按字素与 cluster 边界走，不另用度量重算。

### 后端契约

- DisplayList 是框架与后端的唯一契约：命令流、资源句柄、损伤区、图层缓存；支持录制、回放与嵌套引用。
- `RenderDevice` 负责创建 Surface、资源表与能力查询；`Surface` 负责 `beginFrame(damage)`、`present()`、`readback()`；字体、图像、路径、glyph 缓存由设备持有，句柄不可变。
- 能力按 `(device, op) → exact | approximate(bounds) | unsupported` 登记，不写死 Raster / Skia 两列布尔。
- 平台端口补 `GpuContext`：D3D11/12、Vulkan/GL、Metal 的上下文与 swap chain、resize、vsync、设备丢失重建与 CPU 回退。

### GPU 与第二后端

- GPU 是 Skia 的执行档位，不是新家族；无 GPU 或设备丢失退回同家族 `skia-cpu`，不是 Soft。
- 依赖包当前 `skia_enable_ganesh=false`，启用 GPU 需要重建 deps 并补平台 GPU context。
- 第二后端用录制/测试后端加一致性套件验证抽象；TGFX 仅在真实需求（性能、平台、授权）出现时接入，不作为验证手段。
- PHP 软光栅降为测试替身（或测试宿主内置桥后退役）；软件真值是 Skia CPU。

## 后端 profile

| profile | 执行方式 | 确定性口径 | 角色 |
|---|---|---|---|
| `soft-raster` | 纯 PHP 光栅 | 自基线 | 测试替身，不承诺与 Skia 像素对齐 |
| `skia-cpu` | Skia CPU surface | 像素逐字节 golden | 软件真值，当前真机形态 |
| `skia-gpu` | Skia GPU（Ganesh / Graphite） | 命令流逐字节；像素容差加环境指纹 | 有性能证据后启用 |
| `tgfx-gpu` | TGFX GPU | 同上 | 可选，仅按需 |

## 分期与门槛

| 期 | 落点 | 验收 |
|---|---|---|
| 一：文本系统 | 字体库加回退分段、字素与断行、HarfBuzz、cluster 区间；DPR 无关布局；字体资产补齐 | 布局 golden 跨 DPR 一致；ligature、combining mark、CJK fallback 判据通过；现有布局差异可逐项解释 |
| 二：设备与命令契约 | DisplayList 作为后端边界；资源句柄；RenderDevice / Surface；per-device 能力档位；录制后端与一致性套件 | 三平台贴屏不变；无按具体画布类型分支；能力表覆盖第三 profile；一致性套件通过 |
| 三：Skia GPU | 平台 GpuContext；Skia GPU profile；损伤与图层缓存；设备丢失回退；容差 golden 与环境指纹 | 同命令流在 CPU / GPU 逐字节一致；固定环境 GPU 像素可复现；无 GPU 退回 skia-cpu |
| 四：第二后端 | 仅在真实需求出现时接入（TGFX 等） | 不改 layout / text / widget 即可接入；一致性套件全过 |

## 明确不做

- 不把 SkParagraph 设为最终文本真值源：它会把文本重新绑回单一引擎。
- 不引入 ICU 作为默认依赖，除非全 Unicode 覆盖成为硬要求且接受体积。
- 不在没有帧时间、大窗、HiDPI 或动画证据时先做 GPU。
- 不把 TGFX 当验证抽象的手段；不为“可能换后端”预造第二套 widget 或布局协议。
- 不追求跨 GPU 驱动的逐字节像素一致。
- 不删除 Skia CPU 软件基准。

## 相关

- [渲染模型](rendering.md)
- [文本与主题](../guides/text-and-theme.md)
- [平台与窗口](../guides/platform-ports.md)
- [裁决索引](../decisions/README.md)
