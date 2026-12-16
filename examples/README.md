# `examples/` 示例总览

5 个可直接构建、运行的示例工程。每个示例**就是一个真实应用的样子**：自己的
`composer.json`（依赖框架）+ `project.yml`（构建配置）+ 应用源码，框架由 Composer
装进各自的 `vendor/`。从最小出口到完整业务闭环，按学习路径排列。

| 示例 | 定位 | 适合谁 |
|---|---|---|
| [`hello/`](hello/) | 最小出口：一个窗口画出「Hello Drift」；同时是构建链真机回归 | 第一次接触 Drift |
| [`tutorial/`](tutorial/) | 从零写应用：hello / 计数器 / 浮层 / 异步四段 | 跟着教程学 |
| [`showcase/`](showcase/) | 控件图鉴：35 个页面，每页一个控件能力点 | 查控件怎么写 |
| [`users/`](users/) | 完整应用广度：多页 / 表单 / 命令 / 值缝 / 动作缝 / 加速键 | 看业务骨架怎么接 |
| [`watermark/`](watermark/) | 真实业务闭环深度：选图 → 上传 → 建任务 → 轮询 → 出图 | 看异步流水线怎么落地 |

## 一个示例目录里有什么

```text
examples/hello/
├── composer.json      # 自己的包名 + 依赖 yuan-dian/drift + 声明 App\Hello\
├── project.yml        # tpc 构建配置：sources 与 base 都走 vendor/yuan-dian/drift/...
├── main.php           # 入口
├── src/               # 应用代码（跨平台）
└── bin/Bootstrap.php  # 组合根（全应用一份；平台实现由 PlatformFactory 选，A263）
```

每个示例另有 `project.linux.yml` / `project.macos.yml`（`base.yml` 是 MSVC 专属）；
`DRIFT_APP=<app> bash probes/linux_x11/app-gate.sh` 可按应用跑 Linux 编译 + 真机门。

编译参数（`mode` / `optimize` / `job` / `cxx-std` / flags / libs / `ignore`）全在框架包的
`build/base.yml`，各示例只写自己独有的：名字、版本、描述、源码集。

## 构建

先给示例装依赖（`vendor/` 与 `composer.lock` 都不入库）：

```bash
composer install -d examples/hello
```

然后两种等价写法：

```bash
# 从仓库根按名字
php tools/drift-build.php hello

# 从应用根（真实应用的用法；装好的应用是 vendor/bin/drift build）
cd examples/hello && php ../../bin/drift build
```

产物落在工程所在目录，工程在仓库内时落仓库根（`hello.exe`）。真机探针：
`python tools/probe-window.py hello`。

`hello` 也是 Windows / Linux 应用真机门的最小构建对象；改 `examples/hello/**` 会触发对应 CI 门。

## Skia

示例的窗口默认走 Skia 光栅化，而 Skia 是**外部预编译包**（约 141 MB，`cpp/skia/`，不入库），
不属于 Composer 依赖。构建前先取回：

```bash
php tools/fetch-deps.php     # 解压到 <仓库根>/cpp/skia
```

`drift-build` 按 `DRIFT_SKIA_HOME` 找它，未设时用 `<仓库根>/cpp/skia`；找不到或缺
`include/core/SkCanvas.h`、`out/Release-x64/skia.lib` 就直接失败，不会编出一个没链 Skia 的 exe。
这两条路径由 `drift-build` 以 `-I` / `-L` 传给 tpc —— 它们不写进 `project.yml`，因为
`cxx-flags` / `ld-flags` 不过 tpc 的路径解析，写在那里只能相对 cwd，应用搬出仓库就失效。
