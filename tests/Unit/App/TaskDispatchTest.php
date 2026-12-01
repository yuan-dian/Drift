<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\App;

use Drift\App\AppScope;
use Drift\App\Job;
use Drift\App\SyncTaskHost;
use Drift\App\TaskDispatch;
use Drift\Dev\Tests\Support\RecordingTaskHost;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** 提交策略判据：三种策略互斥，`null` 不再决定行为。 */
final class TaskDispatchTest extends TestCase
{
    #[Test]
    public function testSyncStrategyRunsJobBodyOnCurrentStack(): void
    {
        $job = new class implements Job {
            public bool $ran = false;

            public function run(): mixed
            {
                $this->ran = true;

                return 42;
            }
        };
        $seen = null;
        TaskDispatch::sync()->submit($job)->then(static function (mixed $value) use (&$seen): void {
            $seen = $value;
        });

        self::assertTrue($job->ran);
        self::assertSame(42, $seen);
    }

    #[Test]
    public function testSyncStrategyTurnsThrowIntoRejection(): void
    {
        $job = new class implements Job {
            public function run(): mixed
            {
                throw new \RuntimeException('同步炸了');
            }
        };
        $error = null;
        TaskDispatch::sync()->submit($job)->catch(static function (\Throwable $e) use (&$error): void {
            $error = $e;
        });

        self::assertInstanceOf(\RuntimeException::class, $error);
        self::assertSame('同步炸了', $error->getMessage());
    }

    #[Test]
    public function testRejectStrategyNeverRunsJobBody(): void
    {
        $job = new class implements Job {
            public bool $ran = false;

            public function run(): mixed
            {
                $this->ran = true;

                return 'never';
            }
        };
        $error = null;
        TaskDispatch::reject()->submit($job)->catch(static function (\Throwable $e) use (&$error): void {
            $error = $e;
        });

        self::assertFalse($job->ran);
        self::assertInstanceOf(\RuntimeException::class, $error);
        self::assertStringContainsString('没有后台任务端口', $error->getMessage());
    }

    #[Test]
    public function testBackgroundStrategyHandsToPortOnce(): void
    {
        $host = new RecordingTaskHost();
        $job = new class implements Job {
            public function run(): mixed
            {
                return 'local';
            }
        };
        $seen = null;
        $error = null;
        TaskDispatch::background($host)->submit($job)
            ->then(static function (mixed $value) use (&$seen): void { $seen = $value; })
            ->catch(static function (\Throwable $e) use (&$error): void { $error = $e; });

        self::assertSame([$job], $host->submitted);
        self::assertNull($seen, '端口结果没配时不应冒用本地 run() 结果');
        self::assertInstanceOf(\RuntimeException::class, $error);
    }

    #[Test]
    public function testScopeMapsThreeStatesToExplicitStrategies(): void
    {
        $scope = AppScope::make();
        $default = $scope->dispatch();
        self::assertTrue($default->isBackground());
        self::assertInstanceOf(SyncTaskHost::class, $default->host());

        // ★ 读 getter 不得改变策略：同一个 host 在前后都是默认端口。
        self::assertSame($default->host(), $scope->taskHost());
        self::assertTrue($scope->dispatch()->isBackground());

        $scope->setTaskHost(null);
        self::assertTrue($scope->dispatch()->isReject());

        $host = new RecordingTaskHost();
        $scope->setTaskHost($host);
        self::assertTrue($scope->dispatch()->isBackground());
        self::assertSame($host, $scope->dispatch()->host());
    }

    /** 查询面之外，三态在**提交行为**上真的不同 —— 前者是给调用点决策用的，后者是契约。 */
    #[Test]
    public function testThreeStatesSubmitDifferently(): void
    {
        $job = new class implements Job {
            public function run(): mixed
            {
                return 'ok';
            }
        };

        // 默认：SyncTaskHost 入队，submit 当栈不交付（下一帧 drain 才回贴）
        $scope = AppScope::make();
        $seen = null;
        $scope->dispatch()->submit($job)->then(static function (mixed $value) use (&$seen): void {
            $seen = $value;
        });
        self::assertNull($seen, '默认端口按契约入队，submit 当栈不交付');

        // 显式 null：拒绝，任务本体不跑
        $scope->setTaskHost(null);
        $refused = new class implements Job {
            public bool $ran = false;

            public function run(): mixed
            {
                $this->ran = true;

                return 'never';
            }
        };
        $error = null;
        $scope->dispatch()->submit($refused)->catch(static function (\Throwable $e) use (&$error): void {
            $error = $e;
        });
        self::assertFalse($refused->ran);
        self::assertInstanceOf(\RuntimeException::class, $error);
        self::assertStringContainsString('没有后台任务端口', $error->getMessage());

        // 给端口：走端口，不在本地跑
        $host = new RecordingTaskHost();
        $scope->setTaskHost($host);
        $scope->dispatch()->submit($job);
        self::assertSame([$job], $host->submitted);
    }
}
