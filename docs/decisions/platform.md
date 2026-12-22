# 裁决分卷：平台与能力

> 本卷只登记已拍板的结论；过程与战报进日志，失效条件被触发时先重开裁决再改代码。返回[裁决索引](README.md)。

## 平台与能力

| # | 主题 | 现行结论 | 失效条件 |
|---|---|---|---|
| P1 | 第二平台 | `Platform` 是能力端口集合，新平台加壳与适配器，框架层不动；第二平台 Linux x64（X11）已过公开 CI 的 T2 端到端门，桌面窗口能力（光标 / 无边框拖拽 / 高 DPI / 主题事件）已补齐y 未接。★ 原失效条件「出现明确的第三平台交付目标」**已触发**（2026-12-08），第三平台见裁决索引 —— 端口形状没变，只多了一套壳与适配器，这条结论本身仍然成立。 | X11 退化到过不了 T2 真机门。 |
| P2 | 触控与笔 | 不做；无对应输入通道。 | 触控场景落地，与 fling / 长按一次性评估。 |
| P3 | `ITextProvider` | 推迟；只做树导航与结构/焦点事件。 | 读屏或政企无障碍采购成为硬阻断。 |
| P4 | `WM_POINTER` | 推迟；当前指针通道够用。 | 触控 / 笔输入场景出现。 |
| P5 | i18n 与 RTL | i18n 已落地（随包消息表 + 系统语言协商 + 占位符对账）；RTL 与 bidi 改为 P1 必修（见 A129 改判），方向性类型与布局期解析按文本/布局线推进。 | i18n 部分已关闭；RTL 改判后按 A129 的失效条件重估。 |
| P6 | UIA 富 Pattern 的推进顺序 | 按"数据面成本 × 可验证性"逐项推进：`IScrollProvider` 已实现（`ScrollMetrics` → UIA 两轴视图 + 写回；起 `ScrollMetrics` 本身也按轴读数）；`ITextProvider` 见裁决索引 继续推迟；`IGridProvider` 推迟——需 cell 语义节点与行列索引，与"叶子不给角色"的角色裁决冲突，硬做会产出可 `GetCurrentPattern` 但方法全空的空壳。 | 读屏在表格 / 文档场景成为硬阻断，或语义树引入可声明的 cell 角色。 |
| P7 | 第三平台 macOS arm64（AppKit） | **已接 M1，但未在真机验证**。接的能力：窗口生命周期 / 事件泵 / 贴帧 / DPI / 系统外观 / 剪贴板 / 外部打开 / 错误框 / IO 池 / 图片解码。渲染走与 Win32/X11 同形的 `RenderBackend`：`MacosSurfaceProvider` 经 `RenderBackend::resolve()` 探测 `drift_skia_canvas_create`，`MacosPresenter` + `drift_macos_present_skia` 已接 Skia CPU 光栅直贴；`RenderBackend::Soft` 仍可用于 golden / conformance。未接或系统不受理的能力显式退化（材质仍为 no-op；`NSAccessibility` 语义桥已接但真机未验；无 bundle id 时 `notify()` 返回 `false`），**不伪造"已接"**：`drift_macos_ime_set_caret` 曾在 M1 被声明成 no-op，收口时整条删掉而不是留着充数；2026-12-21 随 `NSTextInputClient` 接入重新声明并有实现（A289，真机未验）。★ 证据边界必须写清楚：没有真机，全部实现按 Win32/X11 的形状 + Apple 文档写成，唯一的证据是 `macos-build.yml` 的编译门（探针 + hello 全量 AOT 可达性）与探针门（真窗口 / 真消息泵 / 真剪贴板 / 真 ImageIO）。探针门在 CI 上跑得起来的前提是 runner 有 Aqua 会话；**跑不起来就红，不降级成跳过**。 | ① 有真机可跑时 —— 那时必须重跑探针门，并把 `[WM]`（客户区几何往返）/ `[CLIP]` / `[DEC]` 的真机结论写回本行，`Wait` 光标与滚动方向的符号也要在真机上核一次；② CI 证明 runner 没有 Aqua 会话 —— 那时要么用 `launchctl asuser` 起会话，要么改判据形状，不许把运行门删成"只编译"；③ Skia 直贴路径在真机上出现像素 / 坐标系错误 —— 那时回退 `RenderBackend::Soft` 只作为排查手段，不许删掉运行期探测；④ 真机证明"ABI 一律物理像素"这条口径在 AppKit 上不成立（例如 `backingScaleFactor` 在窗口跨屏瞬间与 `bounds` 不同步）—— 那时换算要挪到单点函数里并补一条跨屏判据。 |

---

返回[裁决索引](README.md)。
