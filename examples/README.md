# `examples/` 示例总览

这里放 5 个可以直接构建、运行的示例工程。每个目录一个 `project.yml`，从最小出口到完整业务闭环，按学习路径排列。

| 示例 | 定位 | 适合谁 |
|---|---|---|
| [`hello/`](hello/) | 最小出口：一个窗口画出「Hello Drift」；同时是构建链真机回归 | 第一次接触 Drift |
| [`tutorial/`](tutorial/) | 从零写应用：hello / 计数器 / 浮层 / 异步四段 | 跟着教程学 |
| [`showcase/`](showcase/) | 控件图鉴：35 个页面，每页一个控件能力点 | 查控件怎么写 |
| [`users/`](users/) | 完整应用广度：多页 / 表单 / 命令 / 值缝 / 动作缝 / 加速键 | 看业务骨架怎么接 |
| [`watermark/`](watermark/) | 真实业务闭环深度：选图 → 上传 → 建任务 → 轮询 → 出图 | 看异步流水线怎么落地 |

## 不在 `examples/` 里的工程

量具与开发壳按职责放在 [`dev/`](../dev/)：

- `dev/` 根目录：开发态 AOT 壳（热重载）；
- `dev/bench/`：微基准量具；
- `dev/pacing/`：帧节奏量具。

它们不是给应用开发者读的示例，不放进 `examples/`。

## 构建

从仓库根调用：

```bash
php tools/drift-build.php hello
php tools/drift-build.php showcase
```

`hello` 也是 Windows / Linux 应用真机门的最小构建对象；改 `examples/hello/**` 会触发对应 CI 门。
