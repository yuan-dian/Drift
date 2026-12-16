# 5 分钟上手体验

> 这一页只做一件事：让你在五分钟内用自己的项目跑出一个桌面窗口，并且改一行就立刻生效。不克隆框架、不装工具链、不编 AOT。看完再决定要不要深入。

## 开始之前

只需要两样东西：Windows 10/11 x64、PHP 8.4+ 与 Composer（能跑 `php -v` 和 `composer -V`）。编译工具链这一轮完全用不上。

## 第 1 分钟：建自己的项目，装框架

```bash
mkdir my-drift-app && cd my-drift-app
composer init --name=me/my-drift-app --type=project --no-interaction
composer require yuan-dian/drift
```

这样你拥有的是**自己的项目**，Drift 是它的一个依赖，而不是你 checkout 的一份框架源码。以后升级只改 `composer.json`。包在 [Packagist](https://packagist.org/packages/yuan-dian/drift) 上，不需要 clone 框架，也不需要额外配仓库地址。

## 第 2 分钟：放开发壳、写入口

从 [Releases](https://github.com/yuan-dian/Drift/releases) 的产品版本 `v*` 下载与包同 tag 的 `drift-dev-shell-win-x64-php8.5.zip`（或 `...php8.4.zip`），整包解压到 `vendor/yuan-dian/drift/_build/dev-shell/`，保证 `dev.exe` 与 DLL 同级。

`deps-v*` 是 Skia / 字体依赖包，不是开发壳，别下错。

在 `my-drift-app/` 下建 `entry.php`——壳里已有 `main()`，这里只装配业务组合根：

```php
<?php
require __DIR__ . '/vendor/autoload.php';
(new \My\App\Bootstrap())->run();
```

再建组合根：在 `src/` 下放 `Bootstrap.php`（`My\App\Bootstrap`）——平台实现由框架 `PlatformFactory` 选，本文件不认识平台名：

```php
<?php
namespace My\App;

use Drift\App\AppEntry;
use Drift\App\WindowSet;
use Drift\Platform\PlatformFactory;

final class Bootstrap extends AppEntry
{
    protected function start(): void
    {
        $set = new WindowSet(PlatformFactory::create(), 'hello');
        $set->open('main', 640, 400, static fn (): HelloApplication => new HelloApplication());
        $set->run();
    }
}
```

最后建应用本体：在 `src/` 下放 `HelloApplication.php`（`My\App\HelloApplication`），只写 UI，只有一行字：

```php
<?php
namespace My\App;

use Drift\App\Application;
use Drift\Widget\Center;
use Drift\Widget\Text;
use Drift\Widget\Widget;

final class HelloApplication extends Application
{
    public function buildRoot(): Widget
    {
        return Center::make(Text::make('Hello Drift')->title());
    }

    public function title(): string
    {
        return 'Hello Drift';
    }
}
```

把 `My\App\` 注册到 autoload。`composer init` 与 `composer require` 已经生成了 `name` / `require` 等字段，**只补 `autoload`，不要覆盖整个文件**（JSON 里反斜杠要写两份）：

```json
{
    "autoload": {
        "psr-4": { "My\\App\\": "src/" }
    }
}
```

然后重建自动加载：

```bash
composer dump-autoload
```

## 第 3 分钟：跑起来，改一行

```bash
php vendor/yuan-dian/drift/tools/drift-dev.php --project=. --entry=entry.php --prebuilt
```

弹出窗口写着「Hello Drift」。现在把 `'Hello Drift'` 改成 `'你好，Drift'` 并保存，窗口自动重启，文字变了。`--prebuilt` 表示你接受「壳与包版本可能不同」，开发态这样用是常态。

## 第 4 分钟：加一个能点的东西

把刚才建在 `src/` 下的应用本体文件 `HelloApplication.php` **整个替换**成下面这份——它是一个完整文件，不用在别处补 use、也不用改其他文件：

```php
<?php
namespace My\App;

use Drift\App\Application;
use Drift\Geometry\FlexAlign;
use Drift\State\Cell;
use Drift\Widget\Bind;
use Drift\Widget\Button;
use Drift\Widget\Center;
use Drift\Widget\Column;
use Drift\Widget\Text;
use Drift\Widget\Widget;

final class HelloApplication extends Application
{
    private Cell $count;

    public function __construct()
    {
        parent::__construct();
        $this->count = Cell::of(0);
    }

    public function buildRoot(): Widget
    {
        return Center::make(
            Column::make()->spacing(12)->cross(FlexAlign::Center)->children([
                Text::make('Hello Drift')->title(),
                Button::primary('点我 +1')->onPressed($this->increment(...)),
                Bind::of($this->count, $this->countLabel(...)),
            ])
        );
    }

    public function title(): string
    {
        return 'Hello Drift';
    }

    public function increment(): void
    {
        $this->count->set($this->count->get() + 1);
    }

    public function countLabel(int $count): Widget
    {
        return Text::make('点了 ' . $count . ' 次')->body();
    }
}
```

**操作**：保存这个文件 → 窗口自动重启 → 点「点我 +1」，数字从 0 开始跟着变。不用重跑任何命令，不用碰 `entry.php` 或 `Bootstrap.php`。

这里用上了 Drift 的两条核心约定：**写要显式**（`Cell::set()`）；**读落在 `Bind` 里**（`countLabel(int $count)` 的类型就是断言，值变只重建这一段）。

## 第 5 分钟：知道自己下一步去哪

| 你现在的疑问 | 去哪 |
|---|---|
| 为什么应用只要写 `buildRoot()`，平台在哪装 | [应用解剖](app-anatomy.md) |
| 装全套工具链、编出独立 exe | [快速开始](quickstart.md) |
| 这个框架能做什么、边界在哪 | [框架概览](overview.md) |
| 想马上写界面 | [Widget 与状态](../guides/widgets.md) · [状态与数据](../guides/state-and-data.md) |
| 想按任务直接抄写法 | [文档总览](../README.md) |

## 卡住了

- 壳起不来、报缺依赖 → [构建卡住怎么办](../guides/build-troubleshooting.md)
- 不确定某条命令怎么写 → [命令速查](../reference/cli.md)
- 代码在壳里能跑、编译成 exe 就炸 → 这是 AOT 语义差异，见 [AOT 约束](../reference/aot-constraints.md)
- 环境到底缺什么 → `php tools/doctor.php` 会逐项打印修法，不要凭记忆配

## 相关

- [框架概览](overview.md)
- [快速开始](quickstart.md)
- [应用解剖](app-anatomy.md)
