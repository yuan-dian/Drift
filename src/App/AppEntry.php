<?php

declare(strict_types=1);

namespace Drift\App;

use Drift\Errors;

/**
 * 应用入口基类：**进程角色由框架判**，应用只声明"有哪些后台任务"和"UI 起来做什么"。
 *
 * 三层分工：`main()`（tpc 入口）→ `AppEntry::run()`（角色分流）→ `Application`（每窗 UI）。
 * 应用看不见 `--drift-worker`，也不需要知道"同一个 exe 跑两种角色"这件事。
 *
 * ★ 用实例方法而不是静态：PHP 的 `abstract static` 是致命错误（"Static function ...
 *   cannot be abstract"），基类就没法强制子类实现 `start()`。实例抽象方法合法，
 *   AOT 的虚调用天然支持，入口固定 `(new Bootstrap())->run();`。
 *
 * @api 组合根继承它：必写 `start()`；用后台才写 `jobs()`
 */
abstract class AppEntry
{
    /**
     * 后台任务表：worker 角色据此干活，UI 角色拿它装 `AppScope::useBackgroundJobs()`。
     * 空数组 = 本应用不用后台。
     *
     * ★ 一处声明、两处消费 —— 不要在两处各 `JobRegistry::make()` 一遍。
     *
     * @return array<string, callable(array<string, mixed>): Job>
     */
    protected function jobs(): array
    {
        return [];
    }

    /** UI 进程的装配：建窗 / 开槽位 / `WindowSet::run()` */
    abstract protected function start(): void;

    /**
     * 本进程是否开发态：`true` 保留 `Errors` 的 debug 语义（`RECOVERABLE` 响亮中止）；
     * `false` 按发布态跑（`RECOVERABLE` 只写日志继续）。
     *
     * 默认：`DRIFT_DEV_SHELL=1`（开发壳 `dev/dev-entry.php` 置入；AOT 产物没有该变量
     * ⇒ 发布态）。需要显式指定模式（自定义入口 / 嵌入 / 测试）时覆写本方法，
     * 不依赖环境变量嗅探。
     *
     * @return bool true = 开发态
     * @api
     */
    protected function isDevShell(): bool
    {
        return \getenv('DRIFT_DEV_SHELL') === '1';
    }

    final public function run(): void
    {
        // ★ 发布态与开发壳的分界：AOT 产物默认按发布态跑 —— `RECOVERABLE` 只写日志、
        //   不杀进程（`Errors` 的分级承诺，见 `Errors` 类注释）。判定在 `isDevShell()`
        //   （默认读 `DRIFT_DEV_SHELL=1`，子类可覆写）。
        //   测试直接 `new Application()`，不经这里，`Errors::$debug` 默认仍是 true。
        if (!$this->isDevShell()) {
            Errors::setDebug(false);
        }

        // 顺序只在这里写：角色判定必须在**任何平台构造之前**，所以 `start()` 里不许
        // 再判一次。UI 进程不碰 `jobs()` —— 表留给 `start()` 装配端口时取。
        if (WorkerProcess::isWorker()) {
            WorkerProcess::serve($this->jobs());

            return;   // stdin 关闭 = UI 进程走了 ⇒ 正常收工
        }

        $this->start();
    }
}
