<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Widget;

use Drift\Text\ArrayMessages;
use Drift\Text\Messages;
use Drift\Widget\BuildContext;
use Drift\Widget\EnvironmentValues;
use PHPUnit\Framework\TestCase;

/**
 * `BuildContext::text()` —— 查表 + 回退的唯一落点。
 *
 * 判据：① 没装 i18n ⇒ 回退；② 装了但缺这条 ⇒ 回退（**不是** key 本身）；
 * ③ 装了且有 ⇒ 用表；④ `$args` 在两支都替换，且都只替换一遍。
 */
final class BuildContextTextTest extends TestCase
{
    public function testFallsBackWhenNoMessages(): void
    {
        self::assertSame('加载中…', smokeContext()->text('async.loading', '加载中…'));
    }

    public function testFallsBackPerKeyWhenTableMissesIt(): void
    {
        // 缺这条 ⇒ 用回退文案。直接 `translate()` 会返回 key 本身，那是给"漏翻译"用的。
        self::assertSame('加载中…', $this->withMessages(['other.key' => 'x'])->text('async.loading', '加载中…'));
    }

    public function testUsesTableWhenKeyExists(): void
    {
        self::assertSame('Loading…', $this->withMessages(['async.loading' => 'Loading…'])->text('async.loading', '加载中…'));
    }

    public function testArgsApplyToBothBranches(): void
    {
        // 回退支：`:year` 必须替换，否则界面上直接露出占位符
        self::assertSame('2026 年', smokeContext()->text('calendar.title.year', ':year 年', ['year' => 2026]));

        // 表里那条同样吃 args
        $ctx = $this->withMessages(['calendar.title.year' => 'Year :year']);
        self::assertSame('Year 2026', $ctx->text('calendar.title.year', ':year 年', ['year' => 2026]));
    }

    public function testFallbackSubstitutionIsSinglePass(): void
    {
        // 参数值里带占位符时不该被替换两遍（`:a` 换出的 `:b` 不再被 `:b` 吃一遍）
        self::assertSame(':b 和 X', smokeContext()->text('x', ':a 和 :b', ['a' => ':b', 'b' => 'X']));
    }

    /** @param array<string, string> $table */
    private function withMessages(array $table): BuildContext
    {
        return smokeContext()->withEnv(
            EnvironmentValues::empty()->withKey(Messages::class, new ArrayMessages($table)),
        );
    }
}
