<?php

declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\App;

use Drift\App\AppEntry;
use Drift\Errors;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `AppEntry`：角色分流后 UI 角色走哪条路。
 *
 * ★ worker 分支进的是阻塞行协议循环，单测里不能真起 —— 由真机探针守
 *   （`watermark.exe --drift-worker` 不建窗、关 stdin 退出 0）。这里只验
 *   "UI 角色只调 `start()`、不碰后台表"这条**顺序契约**（UI 进程不该为了
 *   判角色去构造一次注册表）。
 * ★ 每条都改 `$_SERVER['argv']`，`tearDown()` 恢复：测试进程自己的 argv 不能被
 *   污染，否则后续用例会把自己认成 worker。
 */
final class AppEntryTest extends TestCase
{
    /** @var array<mixed>|null */
    private mixed $savedArgv = null;

    private bool $savedDebug = true;

    protected function setUp(): void
    {
        $this->savedArgv = $_SERVER['argv'] ?? null;
        $_SERVER['argv'] = ['/app.exe'];
        $this->savedDebug = Errors::isDebug();
        Errors::setDebug(true);
    }

    protected function tearDown(): void
    {
        Errors::setDebug($this->savedDebug);
        if ($this->savedArgv === null) {
            unset($_SERVER['argv']);

            return;
        }
        $_SERVER['argv'] = $this->savedArgv;
    }

    #[Test]
    public function uiRoleCallsStartOnceAndNeverTouchesJobs(): void
    {
        $entry = new class extends AppEntry {
            public int $started = 0;

            public int $jobsAsked = 0;

            protected function jobs(): array
            {
                $this->jobsAsked++;

                return [];
            }

            protected function start(): void
            {
                $this->started++;
            }
        };

        $entry->run();

        self::assertSame(1, $entry->started);
        // UI 进程不为了判角色去构造一次注册表 —— 表留给 start() 装端口时取。
        self::assertSame(0, $entry->jobsAsked);
    }

    #[Test]
    public function jobsDefaultsToEmpty(): void
    {
        $entry = new class extends AppEntry {
            protected function start(): void
            {
            }

            /** @return array<string, mixed> */
            public function peek(): array
            {
                return $this->jobs();
            }
        };

        self::assertSame([], $entry->peek());
    }

    /**
     * 发布态与开发壳的分界：AOT 产物（没有 `DRIFT_DEV_SHELL=1`）默认按发布态跑，
     * 回调异常（`RECOVERABLE`）只留痕继续；开发壳保留 debug 语义（响亮中止）。
     */
    #[Test]
    public function runSelectsReleaseErrorModeUnlessDevShell(): void
    {
        $shellWas = \getenv('DRIFT_DEV_SHELL');
        $entry = new class extends AppEntry {
            protected function start(): void
            {
            }
        };

        try {
            \putenv('DRIFT_DEV_SHELL');   // 未置 = AOT 产物 ⇒ 发布态
            Errors::setDebug(true);
            $entry->run();
            self::assertFalse(Errors::isDebug(), 'AOT 产物按发布态跑（RECOVERABLE 留痕继续）');

            \putenv('DRIFT_DEV_SHELL=1'); // 开发壳 ⇒ 保留 debug
            Errors::setDebug(true);
            $entry->run();
            self::assertTrue(Errors::isDebug(), '开发壳保留 debug 语义（回调异常响亮中止）');
        } finally {
            if ($shellWas === false) {
                \putenv('DRIFT_DEV_SHELL');
            } else {
                \putenv('DRIFT_DEV_SHELL=' . $shellWas);
            }
        }
    }

    /** 覆写 `isDevShell()` 可显式指定模式，不依赖环境变量嗅探 */
    #[Test]
    public function overriddenIsDevShellSelectsModeWithoutEnv(): void
    {
        $entry = new class extends AppEntry {
            public bool $dev = false;

            protected function isDevShell(): bool
            {
                return $this->dev;
            }

            protected function start(): void
            {
            }
        };

        \putenv('DRIFT_DEV_SHELL');   // 环境变量故意不置
        Errors::setDebug(true);
        $entry->dev = false;
        $entry->run();
        self::assertFalse(Errors::isDebug(), '覆写返回 false ⇒ 发布态（不受环境变量影响）');

        Errors::setDebug(true);
        $entry->dev = true;
        $entry->run();
        self::assertTrue(Errors::isDebug(), '覆写返回 true ⇒ 开发态（保留 debug）');
    }
}
