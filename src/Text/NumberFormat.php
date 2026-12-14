<?php
declare(strict_types=1);

namespace Drift\Text;

/**
 * 按 locale 排版数字 —— 分组符、小数符、分组位数（`hi` 是 3 / 2）跟着语言走。
 *
 * 例：`1234567.5` ⇒ `en` `1,234,567.5`、`de` `1.234.567,5`、`hi` `12,34,567.5`、
 * `fr` `1 234 567,5`（分组符是窄空格 U+202F）。
 *
 * ## 边界（都不做）
 *
 * - **非拉丁数字**（`arab` / `deva` 数字系统）：要一张数字映射表，而可复制性会变差；
 * - **负号恒 ASCII `-`**：CLDR 里还有 `−`（U+2212）与带 RTL 标记的变体，差异只在字形；
 * - **百分比 / 货币 / 紧凑形态**（`1.2K`）：消费者还不存在，先不做半套；
 * - **小数位按语言收窄**：全部 locale 的 `standard` 都是 `#,##0.###`（最多 3 位、
 *   最少 0 位）。要固定位数自己传 `$decimals`。
 *
 * 住 `Text`（只依赖 `Locale`）—— 与 `Widget\DateFormat` 的差别是后者要读 `LocalDate`，
 * 而 `Text` 层不许反向依赖 `Widget`。
 *
 * @api
 */
final readonly class NumberFormat
{
    private function __construct(
        private string $decimal,
        private string $group,
        private int $primary,
        private int $secondary,
    ) {
    }

    /**
     * 取一门语言的数字格式；`null` 与未收录的标签都退到 CLDR 根格式（`1,234.5`）。
     *
     * 回退链与 `BuiltinMessages` / `Widget\DateFormat` 同一条（`Locale::parents()` 只砍子标签）。
     */
    public static function of(?Locale $locale): self
    {
        $entry = NumberFormatData::ROOT;

        if ($locale !== null) {
            foreach ($locale->parents() as $tag) {
                if (isset(NumberFormatData::BY_LOCALE[$tag])) {
                    $entry = NumberFormatData::BY_LOCALE[$tag];

                    break;
                }
            }
        }

        // 用 `|` 切而不是按下标取：分组符可能是窄空格这类多字节字符
        $parts = \explode('|', $entry);

        return new self(
            $parts[0],
            $parts[1],
            (int) $parts[2][0],
            (int) $parts[2][1],
        );
    }

    /**
     * 按语言分组。
     *
     * `$decimals` 为 `null` ⇒ 最多 3 位小数、**去掉尾零**（`1.5` 不写成 `1.500`）；
     * 给了就固定位数（`format(1.5, 2)` ⇒ `1.50`）。一次性数值（不是数据列）用它，
     * 表格列用 `TableColumn::numeric()`，两条路走同一份实现。
     */
    public function format(int|float $value, ?int $decimals = null): string
    {
        if (\is_float($value) && !\is_finite($value)) {
            // 不静默变成 `0`：inf / nan 走到这里说明上游算错了，让它在界面上看得见
            // （`(string)` 强转 NaN 会触发 PHP warning，所以显式给名）
            return $value > 0 ? 'INF' : ($value < 0 ? '-INF' : 'NAN');
        }

        if (\is_int($value)) {
            // 整数不过 `number_format`：它内部转 float，超过 2^53 的 id 会被改写
            $digits = (string) $value;
            $negative = \str_starts_with($digits, '-');
            $whole = $negative ? \substr($digits, 1) : $digits;
            $frac = $decimals === null ? '' : \str_repeat('0', $decimals);
        } else {
            $negative = $value < 0;
            // 先取纯数字串（不带任何分隔）：`number_format` 的两种分隔符参数一次只能一种形态，
            // 而 `hi` 的主组 / 次组位数不同，分组必须自己拼
            $raw = \number_format(\abs($value), $decimals ?? 3, '.', '');
            $dot = \strpos($raw, '.');

            if ($dot === false) {
                $whole = $raw;
                $frac = '';
            } else {
                $whole = \substr($raw, 0, $dot);
                $frac = \substr($raw, $dot + 1);
            }

            if ($decimals === null) {
                $frac = \rtrim($frac, '0');
            }
        }

        $out = $this->groupDigits($whole) . ($frac === '' ? '' : $this->decimal . $frac);

        // `-0.4` 收到 0 位小数时是 `0`，别写成 `-0`
        return $negative && $out !== '0' ? '-' . $out : $out;
    }

    /** 从右往左分组：第一组 `$primary` 位，其后每组 `$secondary` 位 */
    private function groupDigits(string $digits): string
    {
        if ($this->primary <= 0 || \strlen($digits) <= $this->primary) {
            return $digits;
        }

        $groups = [\substr($digits, -$this->primary)];
        $rest = \substr($digits, 0, \strlen($digits) - $this->primary);
        $step = $this->secondary > 0 ? $this->secondary : $this->primary;

        while ($rest !== '') {
            $take = \strlen($rest) > $step ? $step : \strlen($rest);
            \array_unshift($groups, \substr($rest, -$take));
            $rest = \substr($rest, 0, \strlen($rest) - $take);
        }

        return \implode($this->group, $groups);
    }
}
