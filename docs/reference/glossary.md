# 术语表

> 一句话定义 + 权威出处。看不懂某个词时来这里查；要学怎么用，跟链接进指南。

## 描述与身份

| 术语 | 一句话 | 权威出处 |
|---|---|---|
| Widget | 不可变的界面描述；构造期收骨架、链式调用调参，`mount()` 时 `seal()` 封存 | [Widget 与状态](../guides/widgets.md) |
| Element | Widget 与 RenderBox 之间的身份与状态节点；Key 决定跨帧是否认作同一个 | [心智模型](../concepts/model.md) |
| RenderBox | 承担约束布局与绘制的节点；`layout()` 是 final，子类只写 `performLayout()` | [约束布局实战](../guides/layout.md) |
| BuildContext | 构建期读取环境（主题、locale、消息表）的唯一入口 | [心智模型](../concepts/model.md) |
| Key | 控件的跨帧身份；位置相同但 Key 不同 ≠ 同一个控件 | [Widget 与状态](../guides/widgets.md) |
| 组合根 | 应用唯一负责装配平台、窗口、循环与依赖的地方（`bin/Bootstrap.php`） | [应用解剖](../start/app-anatomy.md) |

## 状态与数据流

| 术语 | 一句话 | 权威出处 |
|---|---|---|
| State | 跨 build 存活的值与标脏入口；`setState()` 只标脏，帧末统一重建 | [状态与数据](../guides/state-and-data.md) |
| Cell | 最小可读可写值单元；`Bind` / `Computed` 靠它把重建收窄到一段子树 | [状态与数据](../guides/state-and-data.md) |
| Store | 应用侧约定：跨页面共享的状态与动作容器，走构造参数注入，不做全局注册表（框架没有 `Store` 类） | [状态与数据](../guides/state-and-data.md) |
| 命令 | 带稳定名字的动作入口；按钮、菜单、加速键与读屏动作走同一条判定 | [命令](../guides/commands.md) |

## 帧、绘制与文本

| 术语 | 一句话 | 权威出处 |
|---|---|---|
| 帧 | 一次 settle → layout → paint → present；帧时间戳只由平台钟注入 | [帧管线](../concepts/frame-pipeline.md) |
| 损伤区 | 真正变化的外接矩形集合；局部重绘与局部帧重放的输入 | [渲染模型](../concepts/rendering.md) |
| 层缓存 | 按盒重放 op 流并缓存位图；动画 / 滚动帧只合成位图不重光栅 | [渲染模型](../concepts/rendering.md) |
| DIP / dpr | 对外单位是逻辑像素；`dpr = dpi / 96`，位置量走 `Scale`、长度量只乘 dpr | [约束布局实战](../guides/layout.md) |
| 字素簇 | 用户感知的「一个字」；断行、命中、光标与组字只在簇边界切 | [文本与主题](../guides/text-and-theme.md) |
| 整形 | 把字符序列连同字体、脚本、方向变成 `glyphId` + 位置；后端只按 `glyphId` 画 | [文本与主题](../guides/text-and-theme.md) |

## 平台与无障碍

| 术语 | 一句话 | 权威出处 |
|---|---|---|
| 能力端口 | `Platform` 上的窄接口；平台不支持就返回 `null` / 空，不伪造 | [平台端口](../guides/platform-ports.md) |
| 平台桥 | C++ 侧薄适配器，只做 ABI 与 OS API 翻译；动作回传统一 `a11y-*` wire | [平台与窗口](../guides/platform-ports.md) |
| 语义 IR | 扁平节点数组 + 稳定 id + 三态字段；三端桥共用同一份 | [语义与无障碍](../guides/semantics.md) |
| 稳定 id | 节点的跨帧寻址身份；读屏动作按 id 命中，不按下标或坐标猜 | [语义与无障碍](../guides/semantics.md) |
| 三态 | `0` = 无此概念、`1` = 否 / 折叠、`2` = 是 / 展开；不能压成一个 bool | [语义与无障碍](../guides/semantics.md) |
| 合成 tap | 读屏「点一下」转成的 `move → down → up`，与鼠标点走同一条输入路由 | [交互](../guides/interaction.md) |

## 工程与验证

| 术语 | 一句话 | 权威出处 |
|---|---|---|
| dev 壳 | 动态加载业务 PHP 的开发宿主；改代码保存即重启，看不见 AOT 期问题 | [快速开始](../start/quickstart.md) |
| AOT | 把框架、业务、桥接层一起静态编成独立产物；目标机无 PHP 运行时 | [AOT 约束](./aot-constraints.md) |
| `@api` / `@internal` | 公开承诺与实现细节的标注；清单由生成器出，不手抄 | [公开 API 面](./api-surface.md) |
| 证据 | 可复算的帧因果记录（时间轴、请求泳道、指纹），不是人眼看截图 | [证据模型](../concepts/evidence-model.md) |
| 裁决号 | 设计结论的溯源标识；只解释「为什么」，不用来记功 | [裁决索引](../decisions/README.md) |
