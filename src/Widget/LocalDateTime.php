<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Errors;

/**
 * 日期 + 时刻 —— `DateTimePicker` 的受控值。
 *
 * ★ 组合 `LocalDate` + `LocalTime` 而非六个整数：两个面板是独立交互面，
 *   拆成六字段后"哪半变了"只能靠应用自己比对。
 * ★ `fromIso()` 收 `T` / `t` / 空格（HTTP/JS 给 T，DB 给空格），其余一律报错：
 *   缺秒时"秒是 0 还是没给"分不清。
 *
 * @api
 */
final class LocalDateTime
{
    public function __construct(
        public readonly LocalDate $date,
        public readonly LocalTime $time,
    ) {
    }

    public static function make(LocalDate $date, LocalTime $time): self
    {
        return new self($date, $time);
    }

    /** 解析 `YYYY-MM-DDTHH:MM:SS` 或 `YYYY-MM-DD HH:MM:SS` */
    public static function fromIso(string $iso): self
    {
        if (\strlen($iso) !== 19) {
            Errors::report(sprintf(
                '日期时间必须是 YYYY-MM-DDTHH:MM:SS 或 YYYY-MM-DD HH:MM:SS，给了 "%s"',
                $iso,
            ));
        }

        $sep = \substr($iso, 10, 1);

        if ($sep !== 'T' && $sep !== 't' && $sep !== ' ') {
            Errors::report(sprintf(
                '日期时间的日期与时刻之间只收 T / t / 空格，给了 "%s"',
                $iso,
            ));
        }

        return new self(
            LocalDate::fromIso(\substr($iso, 0, 10)),
            LocalTime::fromIso(\substr($iso, 11, 8)),
        );
    }

    /** 序列化形态：`2026-10-29T09:05:00`（恒带秒，无损） */
    public function iso(): string
    {
        return $this->date->iso() . 'T' . $this->time->iso();
    }

    /** 给人看的形态：`2026-10-29 09:05`（`$seconds` 为真时带秒；不跟 locale，见 `LocalTime::label()`） */
    public function label(bool $seconds = false): string
    {
        return DateFormat::of(null)->dateTime($this, $seconds);
    }

    public function withDate(LocalDate $date): self
    {
        return new self($date, $this->time);
    }

    public function withTime(LocalTime $time): self
    {
        return new self($this->date, $time);
    }

    public function equals(self $other): bool
    {
        return $this->date->equals($other->date) && $this->time->equals($other->time);
    }

    public function compareTo(self $other): int
    {
        $byDate = $this->date->compareTo($other->date);

        return $byDate !== 0 ? $byDate : $this->time->compareTo($other->time);
    }
}
