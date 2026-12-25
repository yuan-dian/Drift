# 性能与优化

> 先判断慢的是哪一段：重建（Widget/Element）、布局与绘制（RenderBox/Canvas），还是帧外的 I/O。三段各有自己的量具，别拿帧时一个数猜原因。

## 一、重建：让读点决定边界

Widget 描述是不可变的；`setState()` 只标脏，帧末统一重建这一棵子树。成本高的时候，先问「谁在读这个值」。

| 手里是什么 | 写法 | 重建范围 |
|---|---|---|
| 会变的业务字段 | `Cell` + `Text::of()` / `Bind::of()` | 读点那一段 |
| 一段依赖环境值的子树 | `Bind::ofCtx()` | 那一段，映射里能读主题与语言 |
| 列表项 | `Each::of/on()`（key 必填） | 列表段 |
| 高频读数（时钟、进度） | `LiveText::of($cell)` | 零 build，只换渲染盒 |
| 每帧推进的动画 | `tickFrame()` / `tickFrameStamped()` | 改盒上的合成槽或相位，不重建子树 |

两条硬纪律：

- `build()` 里写格子会报 `E-FLUSH-CYCLE`；事件处理器里 `get()` 只是「看一眼当前值」，用 `peek()` 表达意图。
- 表单每个字段各包一层 `Bind`；把整张表包成一个读点会让一个字段的输入重建全表并丢焦点。

`PageHost` 只给访问过的页建槽，首帧只挂当前页；未访问页不调工厂、不构造。选项多时不要自己提前把整棵页树建出来。

## 二、列表：Only build what is visible

`Each` 全量构建，适合少量项；`LazyColumn` / `LazyRow` 是自己就是滚动视口的虚拟化容器，只造覆盖视口的行。

```php
Expanded::make(
    LazyColumn::make(self::ROW_EXTENT)
        ->items($rows, static fn(int $i): Widget => self::row($i))
),
```

`LazyColumn` 要放进有界高度；`LazyRow` 的交叉轴用 `SizedBox` 定高，不能写 `LazyRow->height()`（它不产渲染盒）。同一份数据换成 `Each`，示例台记录的是「单帧约 0.8 秒」与「只造十几行」的差别——把这两档放在同一个页面比读数字更直观。

连续宽度判断会每像素重建整树；按窗口档位用 `WindowSize`。响应式档位是离散的，连续宽度是重建陷阱。

## 三、布局与绘制：损伤区、层缓存、合成槽

一帧先录成不可变 `Scene`（`DisplayList` + 本帧损伤区），再按损伤区裁剪重放。所以「变了什么」比「重画多快」更关键：

- `RenderBox` 在偏移 / 尺寸 / 修饰 / 合成槽变化时登记视觉外接框；布局帧、浮层、背景效果、整帧合成会回退整帧。
- 绘制结果是按盒重放 op 流的层缓存；只有自足且能定界的命令流才缓存（含活层引用或背景采样就退回直画）。
- 平移吸附到设备像素网格，位图按零偏移网格光栅，命中帧与首帧逐像素一致；缓存淘汰走 LRU 预算。
- 透明度动画写 `RenderBox::setCompose()`，变换写控件的 `->transform()` 修饰（内部由 `RenderBox::applyTransform()` 消费），都不重建 Widget；否则每帧重建面板，滚动位置回顶、下拉面板重新拉数据。浮层淡入淡出用 `Application::overlayFade()`，长度是全局默认值。

对外单位是 DIP；布局里的位置量只经 `Scale`，长度量只乘 `dpr`，落点由绘制侧 `round()`。画布里出现裸 `* $dpr` 会让位置与长度口径互串，在 dpr=2 下把虚线砍半。

## 四、怎么量

| 问题 | 量具 | 判据 |
|---|---|---|
| 整帧 / 局部损伤 / 层缓存动画 / 滚动帧各花多少 | `php tools/local-frame-cost.php` | 局部帧成本降幅可测；同一 Scene 在两种回放下像素一致 |
| 哪一帧、哪个节点导致重建 | `composer debug -- panel --page=table --click=400,300` | 帧因果与几何来自同一帧；`--keys=j,j,enter,w,q` 可进 CI |
| 改完该跑哪层 | [测试与验证](./testing.md)的决策表 | T0/T1 不能代替 T2 的真机结论 |
| 真机帧时与像素 | AOT 构建 + 对应探针 | 编译期敏感写法只能靠 T2；`2` 表示没测到，不是通过 |

不要在文档或注释里抄判据清单与帧时间数字：判据只在 `php bin/drift verify --list`，数字随机器和版本漂。量具的确定性用 `--check` 判，不用对比历史记录。

## 预算门：只锁机器无关量

量具齐全之外还要有门禁，否则回归只有人记得看才会被发现。但帧时墙钟跨机器、跨进程、跨 AOT 与解释器波动很大，把它写成硬阈值只会制造 flaky。所以预算门（`budget` step）只锁**同一份源码在任何 CPU 上逐值相同**的量：

- **idle 不变量**：不脏帧连续 12 帧，重建 / 布局 / 绘制 / settle 的执行次数增量必须为 0、跳过次数增量必须为 12 —— 咬「空闲帧空转 / 空画 / 空推语义」。
- **结构规模**：固定合成树各档的节点数、盒数、全量重排次数 —— 咬「树变重 / 布局早退或重复」。
- **源码体积代理**：`src/` PHP 与 `cpp-src/` C++ 的文件数与行尾归一后字节数 —— AOT 无死码消除，源码体积是包体的零构建成本单调代理；`aot-package-files.php` 在 CI 打包段另用 `--max-mb` / `--baseline` 守真实包体字节上限。

三组都是**精确比对**，有意演进（含优化让数字下降）须显式重录基线并 review 差异，避免基线悄悄落后把门熬成失明；墙钟帧时只留在 `tools/Bench/*` 与真机探针里观测，不进本门。改了 `src/` 或 `cpp-src/` 且确认回归无害后，跑 `php tools/ci/budget-gate.php --update` 重录基线，再 `--check` 确认全绿。

## 五、常见反模式

- 每帧 `setState()` 推进动画 ⇒ 重建整棵子树；改走 `tickFrame()`。
- 用连续宽度分支布局 ⇒ 每像素重建；用 `WindowSize` 档位。
- 无界父里放 `LazyColumn` ⇒ 视口算不出来；给 `Expanded` / 定高父。
- 不产盒的控件上直接 `->height()` / `->padding()` ⇒ 修饰不生效（lint `nonbox-decoration`）。
- 把 UI 线程外的结果直接写 Widget / State ⇒ 边界错；回贴只在帧内做。
- 为了「看得见」把每帧都推语义树 ⇒ 快照有版本闸门，四者都没变就是 `none`，这是常态档。

## 相关

- [任务配方](./recipes.md)
- [约束布局实战](./layout.md)
- [状态与数据](./state-and-data.md)
- [渲染模型](../concepts/rendering.md)
- [帧管线](../concepts/frame-pipeline.md)
- [测试与验证](./testing.md)
