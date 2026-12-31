<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\App;

use Drift\App\Application;
use Drift\App\EventLoop;
use Drift\Dev\Tests\Support\HeadlessPlatform;
use Drift\Dev\Tests\Support\HeadlessPlatformHooks;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Platform\ExitHookState;
use Drift\Platform\ExitReason;
use Drift\Platform\WakeReason;
use Drift\Widget\Text;
use Drift\Widget\Widget;

/** 平台发起的退出请求（A311）：同步钩子、事件式消费与多应用表决。 */
final class ExitRequestTest extends SmokeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        ExitHookState::reset();
    }

    protected function tearDown(): void
    {
        ExitHookState::reset();
        parent::tearDown();
    }

    public function testSyncHookAsksHandlerAndAllowsByDefaultOnException(): void
    {
        check('退出钩子 · 未装回调 ⇒ 放行（不拦系统关机）', ExitHookState::query(1) === true);

        $asked = null;
        ExitHookState::setHandler(static function (ExitReason $reason) use (&$asked): bool {
            $asked = $reason;

            return false;
        });
        check(
            '退出钩子 · 原因码 1 映射 SessionEnd 且尊重拒绝',
            ExitHookState::query(1) === false && $asked === ExitReason::SessionEnd,
            var_export($asked, true),
        );

        ExitHookState::setHandler(static function (): bool {
            throw new \RuntimeException('boom');
        });
        check('退出钩子 · 应用回调抛错 ⇒ 放行（关不掉比比崩更难查）', ExitHookState::query(1) === true);

        ExitHookState::setHandler(null);
        check('退出钩子 · 卸回调 ⇒ 恢复放行', ExitHookState::query(1) === true);
        $this->flushChecks();
    }

    public function testEventQueueIsOneShotAndCleared(): void
    {
        ExitHookState::note(ExitReason::Signal);
        check(
            '事件式退出 · 取走一次后清空',
            ExitHookState::consume() === ExitReason::Signal && ExitHookState::consume() === null,
        );
        $this->flushChecks();
    }

    public function testApproveExitAsksEveryAppOnceAndBackground(): void
    {
        $alice = new ExitVoteApplication(true);
        $bob = new ExitVoteApplication(true);

        check(
            '退出表决 · 全部同意 ⇒ 通过，且同一实例多窗只问一次',
            EventLoop::approveExit([1 => $alice, 2 => $alice, 3 => $bob], null, ExitReason::SessionEnd) === true
            && $alice->seen === [ExitReason::SessionEnd]
            && $bob->seen === [ExitReason::SessionEnd],
            json_encode([$alice->seen, $bob->seen], JSON_UNESCAPED_UNICODE),
        );

        $deny = new ExitVoteApplication(false);
        $bg = new ExitVoteApplication(true);
        check(
            '退出表决 · 任一窗口拒绝 ⇒ 取消，且后台不越过拒绝继续问',
            EventLoop::approveExit([1 => $alice, 2 => $deny], $bg, ExitReason::Signal) === false
            && $deny->seen === [ExitReason::Signal],
        );

        $allow = new ExitVoteApplication(true);
        $bgDeny = new ExitVoteApplication(false);
        check(
            '退出表决 · 后台应用拒绝同样取消',
            EventLoop::approveExit([1 => $allow], $bgDeny, ExitReason::ApplicationQuit) === false
            && $bgDeny->seen === [ExitReason::ApplicationQuit],
        );
        $this->flushChecks();
    }

    public function testEventLoopConsumesQueuedExitAndHonoursDenial(): void
    {
        // 同意：事件路径消费退出请求后立刻跳出，不等脚本里的下一个 Quit。
        $platform = new HeadlessPlatform();
        $allow = new ExitVoteApplication(true);
        $allow->attachBackground($platform->now());
        $platform->hooks()->queueExit(ExitReason::Signal);
        $platform->waitScript(WakeReason::Woken, WakeReason::Quit);
        EventLoop::run($platform, [], $allow);
        check(
            '事件式退出 · 同意 ⇒ 当轮消费并跳出（waitEvents 只调一次）',
            $allow->seen === [ExitReason::Signal]
                && \count(\array_keys($platform->calls, 'waitEvents', true)) === 1,
            json_encode([$allow->seen, $platform->calls], JSON_UNESCAPED_UNICODE),
        );

        // 拒绝：本次退出被取消，循环继续到下一次 wait（脚本里的 Quit）才结束。
        $platform = new HeadlessPlatform();
        $deny = new ExitVoteApplication(false);
        $deny->attachBackground($platform->now());
        $platform->hooks()->queueExit(ExitReason::ApplicationQuit);
        $platform->waitScript(WakeReason::Woken, WakeReason::Quit);
        EventLoop::run($platform, [], $deny);
        check(
            '事件式退出 · 拒绝 ⇒ 取消本次退出，循环继续到下一次 wait',
            $deny->seen === [ExitReason::ApplicationQuit]
                && \count(\array_keys($platform->calls, 'waitEvents', true)) === 2,
            json_encode([$deny->seen, $platform->calls], JSON_UNESCAPED_UNICODE),
        );
        $this->flushChecks();
    }

    public function testHeadlessHooksExposeSyncAndEventPaths(): void
    {
        $hooks = new HeadlessPlatformHooks();
        $asked = [];
        $hooks->setExitHandler(static function (ExitReason $reason) use (&$asked): bool {
            $asked[] = $reason;

            return false;
        });
        check(
            '无头钩子 · 同步退出询问走同一回调',
            $hooks->requestExit(ExitReason::SessionEnd) === false && $asked === [ExitReason::SessionEnd],
        );
        $hooks->queueExit(ExitReason::Signal);
        check(
            '无头钩子 · 事件式退出队列一次性消费',
            $hooks->consumeExitReason() === ExitReason::Signal && $hooks->consumeExitReason() === null,
        );
        $hooks->release();
        check('无头钩子 · release 清回调与队列', !$hooks->hasExitHandler() && $hooks->consumeExitReason() === null);
        $this->flushChecks();
    }
}

/** 表决用最小应用：记录被问到的原因，按构造参数回答同意/拒绝。 */
final class ExitVoteApplication extends Application
{
    /** @var list<ExitReason> */
    public array $seen = [];

    public function __construct(private readonly bool $allow)
    {
        parent::__construct();
    }

    public function buildRoot(): Widget
    {
        return Text::make('退出表决');
    }

    protected function onExitRequested(ExitReason $reason): bool
    {
        $this->seen[] = $reason;

        return $this->allow;
    }
}
