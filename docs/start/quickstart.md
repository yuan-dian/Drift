# 快速开始

> 第一次接触先走[5 分钟上手](./first-5-minutes.md)。本页只回答两件事：要装什么，怎么从开发壳走到 AOT 产物。dev 绿不等于 AOT 绿。

## 环境分档

环境按「要做什么」分档；体检脚本是路径推导的单一真相源。

| 档 | 能做什么 | 必备 | 不需要 |
|---|---|---|---|
| 档 A | 跑闸门、读代码、无头预览 | PHP >= 8.4（`php.exe` 在 `PATH`）；单元测试还需 `composer install` 装出 PHPUnit | MSVC / tpc / PHPX |
| 档 B | 在档 A 之上编出独立可执行程序 | PHPX、tpc 源码树入口、MSVC、Windows SDK、Skia 预编译包（字体可选） | —— |

档 A 的工具脚本先 `composer install`（`tools/autoload.php` 引导 `vendor/autoload.php`），`fetch-deps` / `pack-deps` 例外；单测缺 PHPUnit 会明确记为未通过，不伪装成全绿。构建另需发行版 `php.ini` 且 `opcache.enable_cli=0`，否则「改了代码却没重编」会静默假绿。路径与默认不同时用环境变量覆盖，不要改构建脚本。

Linux x64（X11）走 `probes/linux_x11/build.sh`，依赖 `deps-v3` 的 linux-x64 包与 Xvfb + fluxbox + xclip + yad；macOS arm64（AppKit）走 `probes/macos_apple/build.sh`，依赖 macOS Skia `.a`。两端已有窗口 / 剪贴板 / 对话框 / 托盘 / 显示器 / 文件拖放；X11 仍缺 Wayland / AT-SPI / IME 的 surrounding / 替换范围 / per-monitor DPI，macOS 仍缺 IME 的 surrounding / 替换范围 / NSAccessibility / 材质且未做人工真机验收。逐端细节见[平台端口](../guides/platform-ports.md)。

## doctor：环境体检

```bash
php tools/doctor.php          # 逐项报告；有 FAIL 退出 1，仅 WARN 退出 0
php tools/doctor.php --strict # 发布前自查：WARN 也算失败
php tools/doctor.php --json   # 机器可读
```

体检用 `affects` 分级：缺 MSVC 不影响只跑闸门，但出 exe 时 `phprc` / `phpx` / `tpc` / `msvc` / `sdk` 必须全绿。

## 档 A：跑闸门

```bash
php bin/drift verify          # 日常验证：静态层 + 行为快项
php bin/drift verify --list   # 判据清单，唯一权威
php bin/drift lint            # 架构与分层规则
php bin/drift test            # PHPUnit 单元测试
```

这一档无 OS 窗口、可进 CI，结果确定，但不编译业务 PHP，看不见 AOT 编译期语义。自己的 composer 工程里用 `vendor/bin/drift lint`，作用域只判该工程的 `src/` 与 `bin/`；`verify` / `test` 判框架自己。详见[命令行](../reference/cli.md#静态检查)。

## 路 A：dev 壳（改 PHP 不重编译）

Windows 10/11 x64 默认用 CI 预编译壳：本地不需要 MSVC / tpc / PHPX / Skia 或 ZTS PHP，只要 PHP 8.4 CLI 跑启动器。

从 [Releases](https://github.com/yuan-dian/Drift/releases) 的产品版本下载 `drift-dev-shell-win-x64-php8.5.zip`（另有 `...php8.4.zip`），整包解压到仓库根 `_build/dev-shell/`，`dev.exe` 与 DLL 同级。`deps-v*` 只有 Skia / 字体依赖，不是壳。

```bash
php bin/drift dev hello
# 等价：php bin/drift dev -- hello
```

源码与包同 tag 时指纹匹配，不会编译。跨版本用现成壳时加 `--prebuilt` 显式跳过指纹检查，表示你接受错位。改业务 PHP 保存后窗口自动重启，`Ctrl+C` 退出。包内已带运行库，启动器按包位置生成 `php.ini`，不绑定构建机路径；排错见[预编译壳说明](../../tools/ci/dev-shell-README.md)。

dev 壳是全应用共用的一个壳，只编一次「壳 + C++ 桥」；只有改壳或 C++ 桥才需要档 B 在本地重编。

作为 composer 包引入时，项目根不是 `vendor/.../drift/`，必须给 `--project`，并在自己的入口里加载宿主 autoload：

```bash
php vendor/yuan-dian/drift/tools/drift-dev.php --project=. --entry=entry.php --prebuilt
```

`--project` 下的 `src/`、入口及其同级 PHP 的改动会触发热重启；`vendor/` 里的 Drift 包源码不参与热更。完整目录与入口写法见[5 分钟上手](./first-5-minutes.md)。

## 路 B：AOT 构建 + 真机探针

```bash
php -v
php tools/doctor.php
php tools/drift-build.php hello       # 等价：php bin/drift build -- hello
python tools/probe-window.py hello    # 等价：php bin/drift probe -- hello
```

`drift-build.php` 把 bash 变成 MSVC 环境、跑 tpc（输出直连终端）、判产物（`exit==0` 且新 exe 存在）。编译决策全归 tpc 增量；`--full` 透传 `--force` 只用于全量重编。AOT 不再要求 cwd 为仓库根：字体先查 exe 旁 `fonts/`，再查系统字体；但 showcase 的资源按 `<cwd>/assets` 找，跑那个示例仍需从仓库根启动。

`probe-window.py` 在真窗口上量尺寸、像素、DPI 与关窗退出码，并**自己关窗**；`--dev` 量 dev 壳形态。无头近亲 `drift-preview.php` 输出 SVG 或 PNG，只确认「排开了、画出来了」，不是真窗口。

Linux x64 设好 `PHPX_HOME` / `TPC` 后跑 `bash probes/linux_x11/build.sh`。它覆盖真窗口、事件、IO、解码、剪贴板、外观、壳服务助手接线与干净退出，但只覆盖 Skia + X11 桥的最小应用。

## 从自己的 Composer 项目出 exe

5 分钟的 `entry.php` 只给 dev 壳用；AOT 还要补一个全局 `main.php` 和一份独立的组合根。`src/` 下的 `HelloApplication.php` 不用动。

```text
my-drift-app/
├── composer.json              # require + autoload 覆盖 src/ 与 bin/
├── main.php                   # AOT 入口：全局 main()
├── project.yml
├── entry.php                  # dev 壳入口，AOT 不收
├── src/
│   ├── Bootstrap.php          # dev 壳组合根（My\App\Bootstrap）
│   └── HelloApplication.php
└── bin/Bootstrap.php          # AOT 组合根（My\App\RuntimeBootstrap）
```

`main.php` 的 `main()` 必须在全局命名空间：

```php
<?php
namespace {
    function main(): void
    {
        (new \My\App\RuntimeBootstrap())->run();
    }
}
```

`bin/Bootstrap.php` 是全应用唯一一份 AOT 组合根；平台实现由 `PlatformFactory::create()` 按产物编进来的桥选，本文件不认识平台名。类名另起 `RuntimeBootstrap`，避免和 dev 壳的 `Bootstrap` 撞名：

```php
<?php
namespace My\App;

use Drift\App\AppEntry;
use Drift\App\WindowSet;
use Drift\Platform\PlatformFactory;

final class RuntimeBootstrap extends AppEntry
{
    protected function start(): void
    {
        $set = new WindowSet(PlatformFactory::create(), 'hello');
        $set->open('main', 640, 400, static fn (): HelloApplication => new HelloApplication());
        $set->run();
    }
}
```

`composer.json` 的 autoload 加上 `bin/`，然后 `composer dump-autoload`：

```json
{
    "autoload": {
        "psr-4": { "My\\App\\": ["src/", "bin/"] }
    }
}
```

`project.yml` 放项目根，**整份抄**下面的 `sources`——tpc 的 list 型项整体替换，少一项就编译不过：

```yaml
name: hello
version: 0.1.0

resource:
  version-info:
    internal-name: hello
    original-filename: hello.exe
    file-version: 0.1.0
    product-version: 0.1.0
    file-description: Hello Drift

info:
  Author: me
  Description: My first Drift app

include: vendor/yuan-dian/drift/build/base.yml

sources:
  - main.php
  - src
  - bin
  - vendor/yuan-dian/drift/src
  - vendor/yuan-dian/drift/cpp-src/core
  - vendor/yuan-dian/drift/cpp-src/skia
  - path: vendor/yuan-dian/drift/cpp-src/win32
    if: PHP_OS_FAMILY == 'Windows'
  - path: vendor/yuan-dian/drift/cpp-src/x11
    if: PHP_OS_FAMILY == 'Linux'
  - path: vendor/yuan-dian/drift/cpp-src/macos
    if: PHP_OS_FAMILY == 'Darwin'
```

在项目根出包（无参数时 `build` 认当前目录的 `project.yml`）：

```bash
php vendor/bin/drift build
python vendor/yuan-dian/drift/tools/probe-window.py hello   # 可选：真窗口探针
```

同一份 `bin/Bootstrap.php` 在 Linux / macOS 上原样编译，平台实现由 `PlatformFactory` 按编进来的桥选。文件名与职责见[应用解剖](./app-anatomy.md)。

## dev 绿不等于 AOT 绿

dev 壳和解释器跑 PHP 源码，AOT 由编译器生成 C++17 再编译，两者语义有真实差异。下面这些改动本地也要跑 T2，其余常规改动由 CI 的 T2 门覆盖（见[决策表](../guides/testing.md#改什么--跑什么)）：

- `switch`、两支类型不同的 `?:`、属性读直接当实参等写法。
- `int / int` 整数除法导致的静默截断。
- 编译期常量、Trait 与注解可见性、`sources` 与 `composer.json` 命名空间扫描是否一致。
- AOT 侧析构、shutdown 路径、扩展加载与 `php.ini` 分发。

逐值量具 `aot-equivalence.php` 与 `dual-mode-equivalence.php` 分别守「解释器 ↔ 全 AOT」与「解释器 ↔ dev 壳」，共用同一份 `Fingerprint`；需要编译产物，不进日常闸门。

## 相关

- [应用解剖](./app-anatomy.md)
- [CLI 参考](../reference/cli.md)
- [AOT 约束](../reference/aot-constraints.md)
- [测试](../guides/testing.md)
