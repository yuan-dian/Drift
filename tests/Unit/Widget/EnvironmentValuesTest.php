<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Widget;

use Drift\Text\ArrayMessages;
use Drift\Text\Locale;
use Drift\Text\Messages;
use Drift\Widget\EnvironmentValues;
use PHPUnit\Framework\TestCase;

/**
 * 语境值快照：不可变、按类名索引、内层覆盖外层。
 *
 * 判据：键是运行时类（拼错拿不到，不会错配）；`with()` / `merge()` 不改原快照；
 * 缺失返回 `null` 而不是抛。
 */
final class EnvironmentValuesTest extends TestCase
{
    public function testOfIndexesByRuntimeClass(): void
    {
        $values = EnvironmentValues::of(new Locale('zh-CN'), new ArrayMessages(['a' => 'b']));

        self::assertSame('zh-CN', $values->get(Locale::class)?->tag ?? null);
        self::assertInstanceOf(ArrayMessages::class, $values->get(ArrayMessages::class));
        self::assertTrue($values->has(Locale::class));
    }

    public function testWithReturnsNewSnapshotAndOverrides(): void
    {
        $base = EnvironmentValues::of(new Locale('zh-CN'));
        $next = $base->with(new Locale('en'));

        // 原快照不动 —— 这是"兄弟节点看不见兄弟改动"的前提
        self::assertSame('zh-CN', $base->get(Locale::class)?->tag ?? null);
        self::assertSame('en', $next->get(Locale::class)?->tag ?? null);
    }

    public function testMergeLetsInnerWin(): void
    {
        $outer = EnvironmentValues::of(new Locale('zh-CN'));
        $inner = EnvironmentValues::of(new Locale('en'));

        self::assertSame('en', $outer->merge($inner)->get(Locale::class)?->tag ?? null);
        // 反向合并仍取右侧
        self::assertSame('zh-CN', $inner->merge($outer)->get(Locale::class)?->tag ?? null);
    }

    public function testInterfaceSlotNeedsExplicitKey(): void
    {
        $messages = new ArrayMessages(['a' => 'b']);
        $snapshot = EnvironmentValues::of($messages);

        // `of()` 按运行时类索引 ⇒ 存进去的键是 ArrayMessages，按接口名取不到。
        // 这正是接口槽必须走 `withKey()` 的原因，也是这条判据存在的理由。
        self::assertNull($snapshot->get(Messages::class));
        self::assertSame($messages, $snapshot->withKey(Messages::class, $messages)->get(Messages::class));
    }

    public function testMissingKeyReturnsNullInsteadOfThrowing(): void
    {
        $empty = EnvironmentValues::empty();

        self::assertNull($empty->get(Locale::class));
        self::assertFalse($empty->has(Locale::class));
        self::assertSame([], $empty->all());
    }
}
