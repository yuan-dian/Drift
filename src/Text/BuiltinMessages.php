<?php
declare(strict_types=1);

namespace Drift\Text;

/**
 * 框架自带文案的**随包翻译**：一张 `en` 表，其余语言走源码里的中文默认文案。
 *
 * ## 为什么表住框架里
 *
 * `ComboBox` 的「请选择」是框架画的，应用没写过这个字符串，也就无从翻译 ——
 * 只给键名（A147）却不给表，等于把翻译工作按控件转嫁给每个应用。表随包发货，
 * 应用装不装 i18n 都能在英文环境下看到英文。
 *
 * ## 三条边界
 *
 * 1. **只有 `en`**：源码里的中文默认文案就是 `zh` 表，再发一份 `zh` 是两份真相。
 * 2. **不覆盖应用的表**：它是 `BuildContext::text()` 的第三级回退（应用表 → 本表
 *    → 源码默认文案），所以应用永远可以逐条压过它，不需要"替换整份"的机制。
 * 3. **不可变共享**：表是 `const`，实例按键缓存 —— `ArrayMessages` 只读，共享安全。
 *
 * @api
 */
final class BuiltinMessages
{
    /**
     * 语言标签 ⇒ 表。加一门语言 = 这里一行 + 一张 `const` 表，不动任何控件。
     *
     * ★ 键必须与 `src/` 里 `->text()` 的字面量键集合一致（`tools/i18n.php` 对账）。
     */
    private const array TABLES = ['en' => self::EN];

    /** @var array<string, Messages> 表标签 ⇒ 表实例 */
    private static array $instances = [];

    /** @var array<string, null|string> 输入标签 ⇒ 命中的表标签（`null` = 这门语言没有表） */
    private static array $resolved = [];

    private const array EN = [
        // AppBar 三个窗口按钮：只有图标，文案是**无障碍名**
        'appBar.close' => 'Close',
        'appBar.maximize' => 'Maximize',
        'appBar.minimize' => 'Minimize',

        // AsyncView 的四个默认支
        'async.error' => 'Could not load',
        'async.idle' => 'Not loaded yet',
        'async.loading' => 'Loading…',
        'async.retry' => 'Retry',
        'async.unavailable' => 'Async state unavailable',

        // 日历：三档标题（日视图标题是算出来的日期，不在此表）、六个翻页、十二月、七个星期
        'calendar.month.1' => 'January',
        'calendar.month.2' => 'February',
        'calendar.month.3' => 'March',
        'calendar.month.4' => 'April',
        'calendar.month.5' => 'May',
        'calendar.month.6' => 'June',
        'calendar.month.7' => 'July',
        'calendar.month.8' => 'August',
        'calendar.month.9' => 'September',
        'calendar.month.10' => 'October',
        'calendar.month.11' => 'November',
        'calendar.month.12' => 'December',
        'calendar.step.nextMonth' => 'Next month',
        'calendar.step.nextPage' => 'Next page',
        'calendar.step.nextYear' => 'Next year',
        'calendar.step.prevMonth' => 'Previous month',
        'calendar.step.prevPage' => 'Previous page',
        'calendar.step.prevYear' => 'Previous year',
        'calendar.title.day' => ':month :year',
        'calendar.title.span' => ':from – :to',
        'calendar.title.year' => ':year',
        'calendar.weekday.1' => 'Mon',
        'calendar.weekday.2' => 'Tue',
        'calendar.weekday.3' => 'Wed',
        'calendar.weekday.4' => 'Thu',
        'calendar.weekday.5' => 'Fri',
        'calendar.weekday.6' => 'Sat',
        'calendar.weekday.7' => 'Sun',

        'comboBox.noMatch' => 'No matches',
        'comboBox.placeholder' => 'Select…',
        'datePicker.placeholder' => 'Pick a date',
        'dateTimePicker.placeholder' => 'Pick a date and time',

        // 前缀走占位符：语序在别的语言里会翻过来（`Failed: X` / `X 出错`）
        'error.placeholder' => 'Something went wrong: :message',
        'error.placeholder.source' => 'Location: :source',
        'error.placeholder.label' => 'Context: :label',
        'error.unknown' => 'Unknown error',

        'modal.close' => 'Close',

        'select.empty' => 'No options',
        'select.placeholder' => 'Select…',

        // 表格行号：无障碍名，读屏靠它报"第几行"。占位符而非拼接 —— 语序会翻。
        'table.row' => 'Row :number',

        'time.hour' => 'Hour',
        'time.minute' => 'Minute',
        'time.second' => 'Second',
    ];

    /**
     * 这门语言（或它的父级）有随包表 ⇒ 返回表；没有 ⇒ `null`。
     *
     * 按 {@see Locale::parents()} 由具体到泛化找：`en-GB` 命中 `en`，
     * `zh-CN` 没有表（中文默认文案就在源码里）。
     *
     * ★ 解析结果按**输入标签**缓存，含"没有表"这一支：`text()` 是热路径，中文应用
     *   每次框架文案调用都会走到这里，不缓存就是每帧重跑一遍 `parents()`。表是
     *   `const`，缓存不会过期。
     */
    public static function for(?Locale $locale): ?Messages
    {
        if ($locale === null) {
            return null;
        }

        if (!\array_key_exists($locale->tag, self::$resolved)) {
            self::$resolved[$locale->tag] = self::resolve($locale);
        }

        $tag = self::$resolved[$locale->tag];

        if ($tag === null) {
            return null;
        }

        return self::$instances[$tag] ??= new ArrayMessages(self::TABLES[$tag]);
    }

    /** 回退链上第一个有表的标签；一条都没有 ⇒ `null`。 */
    private static function resolve(Locale $locale): ?string
    {
        foreach ($locale->parents() as $tag) {
            if (isset(self::TABLES[$tag])) {
                return $tag;
            }
        }

        return null;
    }

    /**
     * 有随包表的语言标签。
     *
     * @internal 对账工具（`tools/i18n.php`）用；应用侧只该问 `for()`
     * @return list<string>
     */
    public static function tags(): array
    {
        return \array_keys(self::TABLES);
    }

    /**
     * 某个标签的整张表；没有这张表 ⇒ 空。
     *
     * @internal 对账工具（`tools/i18n.php`）用；应用侧只该问 `for()`
     * @return array<string, string>
     */
    public static function entries(string $tag): array
    {
        return self::TABLES[$tag] ?? [];
    }
}
