<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Widget;

use Drift\Text\Locale;
use Drift\Text\TextAlign;
use Drift\Widget\BuildContext;
use Drift\Widget\EnvironmentValues;
use Drift\Widget\Table\TableColumn;
use Drift\Widget\Text;
use PHPUnit\Framework\TestCase;

/**
 * `TableColumn::numeric()`：按 locale 分组 + 默认右对齐 + 只影响显示。
 *
 * ★ 三条边界各有一条判据：显示走 locale、`Ctrl+C` / 原地编辑拿原值、显式 `align()` 优先。
 */
final class TableColumnNumericTest extends TestCase
{
    public function testDisplayIsGroupedByLocale(): void
    {
        $column = TableColumn::make('amount', '金额')->field('amount')->numeric();

        self::assertSame('12,34,567.5', $this->cellText($column, ['amount' => 1234567.5], 'hi'));
        self::assertSame('1.234.567,5', $this->cellText($column, ['amount' => 1234567.5], 'de'));
        self::assertSame('1,234,567.5', $this->cellText($column, ['amount' => 1234567.5], 'en'));
        // 没有 `$ctx` ⇒ 根格式（`.` / `,` / 三位一组），与 `NumberFormat::of(null)` 同一套语义
        self::assertSame('1,234,567.5', $this->rawCellText($column, ['amount' => 1234567.5]));
    }

    public function testDecimalsAreFixedWhenGiven(): void
    {
        $column = TableColumn::make('amount', '金额')->field('amount')->numeric(2);

        self::assertSame('1,234.00', $this->cellText($column, ['amount' => 1234.0], 'en'));
        self::assertSame('1.234,50', $this->cellText($column, ['amount' => 1234.5], 'de'));
    }

    public function testNumericDefaultsToEndAlignButExplicitWins(): void
    {
        self::assertSame(TextAlign::End, TableColumn::make('a', 'A')->numeric()->alignMode());

        // 先显式、后 numeric：显式仍然赢（不看调用顺序）
        $first = TableColumn::make('a', 'A')->align(TextAlign::Start)->numeric();
        self::assertSame(TextAlign::Start, $first->alignMode());

        // 普通列不受影响
        self::assertSame(TextAlign::Start, TableColumn::make('a', 'A')->alignMode());
    }

    public function testCopyAndEditUseRawValue(): void
    {
        $column = TableColumn::make('amount', '金额')->field('amount')->numeric();

        // 显示是 `1,234.5`，但数据面（复制 / 进编辑）必须是原值
        self::assertSame('1,234.5', $this->cellText($column, ['amount' => 1234.5], 'en'));
        self::assertSame('1234.5', $column->copyTextOf(['amount' => 1234.5], 0));
        self::assertSame('1234.5', $column->editableText(['amount' => 1234.5], 0));
    }

    public function testTextBoxesStayUntouched(): void
    {
        $column = TableColumn::make('name', '名称')->field('name')->numeric();

        // 非数字值照旧（`numeric()` 只对 int / float 生效）
        self::assertSame('abc', $this->cellText($column, ['name' => 'abc'], 'en'));
    }

    private function cellText(TableColumn $column, array $row, string $locale): string
    {
        $widget = $column->buildCell($row, 0, $this->context($locale));
        self::assertInstanceOf(Text::class, $widget);

        return $widget->content();
    }

    private function rawCellText(TableColumn $column, array $row): string
    {
        $widget = $column->buildCell($row, 0);
        self::assertInstanceOf(Text::class, $widget);

        return $widget->content();
    }

    private function context(string $tag): BuildContext
    {
        return smokeContext()->withEnv(
            EnvironmentValues::empty()->withKey(Locale::class, new Locale($tag)),
        );
    }
}
