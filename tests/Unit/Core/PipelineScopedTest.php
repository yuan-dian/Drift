<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Core;

use Drift\Core\Pipeline;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Errors;

/**
 * `Pipeline::scoped()`：入口作用域的成对切换与恢复。
 *
 * 旧 `enter()` 只切不恢复：A 窗帧内回调驱动 B 窗（输入 / 帧）之后，A 后续的
 * 记账 / 排帧 / 错误归属全被劫持到 B，且不报错。`scoped()` 用 `try/finally`
 * 保存并恢复外层上下文 —— 正常返回、嵌套返回、抛异常三条路径都必须恢复。
 */
final class PipelineScopedTest extends SmokeTestCase
{
    /** 退出测试时把进程级上下文复位到进入前的样子（`null` 也复位成默认实例，与其他夹具同款） */
    private static function restore(?Pipeline $prev): void
    {
        Pipeline::enter($prev ?? Pipeline::current());
    }

    public function testScopedSetsInsideAndRestoresOuterOnReturn(): void
    {
        $outer = new Pipeline();
        $inner = new Pipeline();
        $prev = Pipeline::active();
        $inside = null;
        $after = null;

        Pipeline::enter($outer);
        try {
            Pipeline::scoped($inner, function () use (&$inside, $inner): void {
                $inside = Pipeline::active();
            });
            $after = Pipeline::active();
        } finally {
            self::restore($prev);
        }

        check('scoped · 作用域内 active() 是传入管线', $inside === $inner);
        check('scoped · 正常退出恢复外层', $after === $outer);

        $this->flushChecks();
    }

    public function testScopedRestoresOuterOnException(): void
    {
        $outer = new Pipeline();
        $inner = new Pipeline();
        $prev = Pipeline::active();
        $depthBefore = Pipeline::scopeDepth();
        $caught = false;
        $after = null;

        Pipeline::enter($outer);
        try {
            try {
                Pipeline::scoped($inner, function (): void {
                    throw new \RuntimeException('boom');
                });
            } catch (\RuntimeException) {
                $caught = true;
            }
            $after = Pipeline::active();
        } finally {
            self::restore($prev);
        }

        check('scoped · 异常照常抛出（不吞）', $caught);
        check('scoped · 异常路径恢复外层', $after === $outer);
        check('scoped · 异常路径深度回退', Pipeline::scopeDepth() === $depthBefore);

        $this->flushChecks();
    }

    public function testNestedScopesRestoreInLifoOrder(): void
    {
        $a = new Pipeline();
        $b = new Pipeline();
        $c = new Pipeline();
        $prev = Pipeline::active();
        $seen = [];

        Pipeline::enter($a);
        try {
            Pipeline::scoped($b, function () use ($b, $c, &$seen): void {
                $seen[] = Pipeline::active() === $b;
                Pipeline::scoped($c, function () use ($c, &$seen): void {
                    $seen[] = Pipeline::active() === $c;
                });
                $seen[] = Pipeline::active() === $b;
            });
            $seen[] = Pipeline::active() === $a;
        } finally {
            self::restore($prev);
        }

        check(
            'scoped · 三层嵌套逐层恢复（B→C→B→A）',
            $seen === [true, true, true, true],
            \json_encode($seen),
        );

        $this->flushChecks();
    }

    public function testLeakedEnterInsideScopeIsReportedAndOuterStillRestored(): void
    {
        Errors::reset();

        $outer = new Pipeline();
        $inner = new Pipeline();
        $rogue = new Pipeline();
        $prev = Pipeline::active();
        $after = null;

        Pipeline::enter($outer);
        try {
            Pipeline::scoped($inner, function () use ($rogue): void {
                // 混用裸 enter()：退出时当前管线已经不是本作用域的
                Pipeline::enter($rogue);
            });
            $after = Pipeline::active();
        } finally {
            self::restore($prev);
        }

        $ring = Errors::recentDiagnostics();
        check('scoped · 闭包里裸 enter 后外层仍被恢复', $after === $outer);
        check(
            'scoped · 混用 enter 留 [DX] pipeline/scope-leak',
            \count($ring) === 1 && \str_contains($ring[0], 'pipeline/scope-leak'),
            \json_encode($ring, \JSON_UNESCAPED_UNICODE),
        );

        $this->flushChecks();
    }

    public function testDetachedInstanceDoesNotImpersonateActiveScope(): void
    {
        // 游离管线（树外观察者 / 未绑定对象 / 纯单测兜底）不能把 `active()` 变成非 null：
        // 否则任何一次 `Pipeline::current()` 都会让帧外提交的 IO / 任务被错记到
        // 一条没人驱动的游离管线上（完成事件永远等不到帧）。
        $detached = Pipeline::detached();
        check('detached() 建出游离实例但 active() 仍为 null', Pipeline::active() === null);
        check('detached() 多次返回同一游离实例', Pipeline::detached() === $detached);
        check('作用域外 current() 就是游离实例', Pipeline::current() === $detached);

        $scoped = new Pipeline();
        $inside = null;
        Pipeline::scoped($scoped, function () use ($scoped, &$inside): void {
            $inside = Pipeline::current();
        });

        check('作用域内 current() 就是本作用域管线', $inside === $scoped);
        check('退出作用域后 active() 回到 null', Pipeline::active() === null);
        check('退出作用域后 current() 回到游离实例', Pipeline::current() === $detached);

        $this->flushChecks();
    }
}
