<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Widget;

use Drift\Text\ArrayMessages;
use Drift\Text\Locale;
use Drift\Text\Messages;
use Drift\Widget\BuildContext;
use Drift\Widget\Picker\CalendarView;
use Drift\Widget\Element;
use Drift\Widget\EnvironmentValues;
use Drift\Widget\Text;
use Drift\Text\YearMonth;
use PHPUnit\Framework\TestCase;

/**
 * 日历文案走语境值：装了消息表就用它，没装/缺条目回退中文默认。
 *
 * 判据：① 默认（空快照）文案与从前逐字一致 —— 这是"接 i18n 不动基线"的保证；
 * ② 给了 `calendar.weekday.<n>` 就换；③ 只给一部分时**逐条**回退，不是整块丢。
 */
final class CalendarI18nTest extends TestCase
{
    public function testDefaultsStayChineseWithoutMessages(): void
    {
        $labels = $this->weekdayLabels(smokeContext());

        self::assertSame(['一', '二', '三', '四', '五', '六', '日'], $labels);
    }

    public function testMessagesReplaceLabels(): void
    {
        $messages = new ArrayMessages([
            'calendar.weekday.1' => 'Mon',
            'calendar.weekday.2' => 'Tue',
            'calendar.weekday.3' => 'Wed',
            'calendar.weekday.4' => 'Thu',
            'calendar.weekday.5' => 'Fri',
            'calendar.weekday.6' => 'Sat',
            'calendar.weekday.7' => 'Sun',
        ]);

        $labels = $this->weekdayLabels(
            smokeContext()->withEnv(EnvironmentValues::empty()->withKey(Messages::class, $messages)),
        );

        self::assertSame(['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'], $labels);
    }

    public function testPartialTableFallsBackPerEntry(): void
    {
        $messages = new ArrayMessages(['calendar.weekday.1' => 'Mon']);

        $labels = $this->weekdayLabels(
            smokeContext()->withEnv(EnvironmentValues::empty()->withKey(Messages::class, $messages)),
        );

        self::assertSame(['Mon', '二', '三', '四', '五', '六', '日'], $labels);
    }

    public function testTitleComposesYearAndMonthFromDefaults(): void
    {
        // 标题不再取 `YearMonth::label()`：`:month` 是月名键，`:year` 是数字
        self::assertSame('2026 年 12 月', $this->titleText(smokeContext()));
    }

    public function testTitleUsesTableWhenKeyExists(): void
    {
        $ctx = smokeContext()->withEnv(
            EnvironmentValues::empty()->withKey(
                Messages::class,
                new ArrayMessages([
                    'calendar.month.12' => 'December',
                    'calendar.title.day' => ':month :year',
                ]),
            ),
        );

        self::assertSame('December 2026', $this->titleText($ctx));
    }

    /**
     * 英文标题靠**随包表**就够：`:month` 取 `calendar.month.N`（随包表有十二月），
     * 语序由 `calendar.title.day` 的译文决定。这条是 A150 修的那个真 bug。
     */
    public function testTitleUsesBundledEnglishTable(): void
    {
        $ctx = smokeContext()->withEnv(EnvironmentValues::of(new Locale('en')));

        self::assertSame('December 2026', $this->titleText($ctx));
    }

    /** @return list<string> */
    private function weekdayLabels(BuildContext $ctx): array
    {
        $root = CalendarView::make(YearMonth::make(2026, 12))->createElement();
        $root->mount(null, $ctx);

        // Column 的第 0 行是标题、第 1 行是星期表头（`dayBody()` 先放它）
        $row = $root->childAt(0)?->childAt(1);
        self::assertNotNull($row, '日历根应有内容');

        $labels = [];
        $this->collect($row, $labels);

        return $labels;
    }

    /** 标题行是 `Column[0] → Row[左箭头, Expanded(标题), 右箭头]`，标题在 `Expanded` 里第一个 `Text`。 */
    private function titleText(BuildContext $ctx): string
    {
        $root = CalendarView::make(YearMonth::make(2026, 12))->createElement();
        $root->mount(null, $ctx);

        $slot = $root->childAt(0)?->childAt(0)?->childAt(1);
        self::assertNotNull($slot, '标题行应有中段');

        $found = $this->firstText($slot);
        self::assertNotNull($found, '标题里应有 Text');

        return $found;
    }

    private function firstText(Element $element): ?string
    {
        $widget = $element->widget();
        if ($widget instanceof Text) {
            return $widget->content();
        }

        $found = null;
        $element->visitChildren(function (Element $child) use (&$found): void {
            if ($found === null) {
                $found = $this->firstText($child);
            }
        });

        return $found;
    }

    /** @param list<string> $out */
    private function collect(Element $element, array &$out): void
    {
        $widget = $element->widget();
        if ($widget instanceof Text) {
            $out[] = $widget->content();
        }

        $element->visitChildren(function (Element $child) use (&$out): void {
            $this->collect($child, $out);
        });
    }
}
