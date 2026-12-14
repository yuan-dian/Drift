<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Text\DateFormatData;
use Drift\Text\Locale;

/**
 * 按 locale 排版日期与时刻 —— 「怎么排」查 CLDR 表，「填进去」在这里。
 *
 * 例：`2026-10-29` 在 `en` 是 `10/29/2026`、`de` 是 `29.10.2026`、`zh` 是 `2026/10/29`；
 * 时刻恒 24 小时制、恒补零（`09:05`），`fi` 的分隔符是 `.`、`fr-CA` 是 ` h `。
 *
 * ## 边界（都不做，缺的读出来是纯数字形态而不是错译）
 *
 * - **月名 / 星期名**：要逐语言的翻译表，走 `Messages`（`calendar.month.*` 已有）；
 * - **12 小时制与 AM/PM**：要语缀翻译；本类恒 24 小时；
 * - **非拉丁数字**（`arab` / `deva` 等）：要数字映射表，本类恒拉丁数字；
 * - **时区**：值类型是"本地日期/时刻"，没有时区语义；
 * - **相对时间**（"3 天前"）、**复数**：没有消费者，等真实需求。
 *
 * ## 为什么住 `Widget` 而不是 `Text`
 *
 * 它要读 `LocalDate` / `LocalTime`，而这些值类型住 `Widget`（`Text` 层不许反向依赖）。
 * 表本身在 `Text\DateFormatData`（与 `Locale` 同层）。等出现 `Widget` 之外的消费者
 * （例如 `Messages` 上的复数），再把值类型下移，那时 `Format` 跟着走。
 *
 * @api
 */
final readonly class DateFormat
{
    /** @param string $order 三个字符的字段顺序（`y`/`m`/`d`） */
    private function __construct(
        private string $order,
        private string $separator,
        private string $timeSeparator,
    ) {
    }

    /**
     * 取一门语言的格式；`null`（应用没装 i18n）与未收录的标签都退到 CLDR 根格式。
     *
     * 回退沿 {@see Locale::parents()} 走，与 `BuiltinMessages` 同一条链 —— 两套回退
     * 规则会让"文案是英文、日期是 ISO"这种半截本地化出现。
     */
    public static function of(?Locale $locale): self
    {
        $date = DateFormatData::ROOT_DATE;
        $time = DateFormatData::ROOT_TIME;

        if ($locale !== null) {
            foreach ($locale->parents() as $tag) {
                if (isset(DateFormatData::DATE[$tag])) {
                    $date = DateFormatData::DATE[$tag];

                    break;
                }
            }

            foreach ($locale->parents() as $tag) {
                if (isset(DateFormatData::TIME[$tag])) {
                    $time = DateFormatData::TIME[$tag];

                    break;
                }
            }
        }

        return new self(\substr($date, 0, 3), \substr($date, 3), $time);
    }

    /** `2026-10-29` ⇒ `10/29/2026`（顺序与分隔符按语言；恒补零） */
    public function date(LocalDate $date): string
    {
        $parts = [];

        for ($i = 0; $i < 3; $i++) {
            $parts[] = match ($this->order[$i]) {
                'y' => \sprintf('%04d', $date->year),
                'm' => \sprintf('%02d', $date->month),
                default => \sprintf('%02d', $date->day),
            };
        }

        return \implode($this->separator, $parts);
    }

    /** `09:05:00` ⇒ `09:05`（`$seconds` 为真时带秒；分隔符按语言） */
    public function time(LocalTime $time, bool $seconds = false): string
    {
        if (!$seconds) {
            return \sprintf('%02d%s%02d', $time->hour, $this->timeSeparator, $time->minute);
        }

        return \sprintf(
            '%02d%s%02d%s%02d',
            $time->hour,
            $this->timeSeparator,
            $time->minute,
            $this->timeSeparator,
            $time->second,
        );
    }

    /** 日期 + 空格 + 时刻（两段各自按语言排） */
    public function dateTime(LocalDateTime $value, bool $seconds = false): string
    {
        return $this->date($value->date) . ' ' . $this->time($value->time, $seconds);
    }
}
