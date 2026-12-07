<?php
declare(strict_types=1);

namespace Drift\Dev\Build;

/**
 * 框架内置文案与随包表的**对账**：键集合 + 占位符集合。
 *
 * 四类漂移都是静默的：新控件加了 `text('foo.bar', '…')` 却没进表 ⇒ 英文用户看到
 * 中文；表里留着早就删掉的键 ⇒ 译者维护一份幽灵清单；动态键家族
 * （`'calendar.month.' . $n`）整族漏翻 ⇒ 只在一个视图里露中文；**表里的占位符
 * 拼错**（`:months` / `:month`）⇒ 英文界面直接露出 `:months`，而中文一切正常。
 *
 * ★ 解析用正则不用词法：这里要的就是 `->text('…', '…')` 这一个形状，写歪到正则
 *   认不出的形态宁可报红让人看（与 `WebRoutes` 同口径）。缺省文案因此**必须写成
 *   字面量** —— 占位符集合从它读，读不到就报红，不静默跳过。
 */
final class I18nKeys
{
    /** 占位符词法：与 `Placeholders::apply()` 认的 `:name` 同一条（标识符形） */
    private const string PLACEHOLDER = '~:([A-Za-z_][A-Za-z0-9_]*)~';

    /**
     * @param array<string, string> $sources 相对路径 => 源码
     * @return array{
     *     literal: array<string, string>,
     *     family: array<string, string>,
     *     default: array<string, string>
     * } literal：键 => 首次出现位置；family：前缀（含尾点）=> 位置；
     *   default：键 => 源码里的缺省文案（占位符对账的唯一依据）
     */
    public static function scan(array $sources): array
    {
        $literal = [];
        $family = [];
        $default = [];

        foreach ($sources as $path => $code) {
            // 完整形态：键 + 字面量缺省一次抓
            \preg_match_all("~->text\\(\\s*'([^']*)'\\s*,\\s*'([^']*)'~", $code, $pairs, \PREG_SET_ORDER);
            foreach ($pairs as [, $key, $fallback]) {
                $literal[$key] ??= $path;
                $default[$key] ??= $fallback;
            }

            // 只有键：家族键（`'calendar.month.' . $n`）走这条 —— 它的缺省是算出来的，
            // 不参与占位符对账。字面量键走到这里说明缺省不是字面量，`diff()` 会报红。
            \preg_match_all("~->text\\(\\s*'([^']*)'~", $code, $keys);
            foreach ($keys[1] as $key) {
                if (\str_ends_with($key, '.')) {
                    $family[$key] ??= $path;
                } else {
                    $literal[$key] ??= $path;
                }
            }
        }

        return ['literal' => $literal, 'family' => $family, 'default' => $default];
    }

    /**
     * @param string $text 缺省文案或表条目
     * @return list<string> 占位符名（去重、排序）
     */
    public static function placeholders(string $text): array
    {
        \preg_match_all(self::PLACEHOLDER, $text, $m);

        $names = \array_values(\array_unique($m[1]));
        \sort($names);

        return $names;
    }

    /**
     * 四项对账：键双向、家族有覆盖、缺省可读、占位符一致。
     *
     * @param array<string, string> $literal  键 => 位置
     * @param array<string, string> $family   前缀 => 位置
     * @param array<string, string> $defaults 键 => 源码缺省文案
     * @param array<string, string> $entries  表：键 => 译文
     * @return list<string> 红条目（空 = 对得上）
     */
    public static function diff(array $literal, array $family, array $defaults, array $entries): array
    {
        $errors = [];

        foreach ($literal as $key => $path) {
            if (!isset($entries[$key])) {
                $errors[] = "{$path}：{$key} 没有随包翻译（表里缺这条）";
            }
            if (!isset($defaults[$key])) {
                $errors[] = "{$path}：{$key} 的缺省文案不是字面量（占位符对账读不到它）";
            }
        }

        foreach ($family as $prefix => $path) {
            $suffixes = self::suffixesOf($entries, $prefix);

            if ($suffixes === []) {
                $errors[] = "{$path}：{$prefix}* 这一族一条翻译都没有";
                continue;
            }

            // ★ "有一条"不等于"翻全了"：`calendar.month.1..12` 少一条，那一格会静默
            //   回退中文（整族判据照样绿）。全是数字后缀时才判 1..N 连续 —— 非数字后缀
            //   的家族没有"第几格"的概念，硬判只会误报。
            $gap = self::firstGap($suffixes);
            if ($gap !== null) {
                $errors[] = "{$path}：{$prefix}* 编号不连续（缺 {$prefix}{$gap}）"
                    . ' —— 缺的那格会静默回退中文';
            }
        }

        foreach ($entries as $key => $text) {
            if (!isset($literal[$key])) {
                if (self::startsWithAnyPrefix($family, $key)) {
                    continue;   // 家族键：键名是拼出来的，没有字面量引用
                }
                $errors[] = "表里的 {$key} 没有任何源码引用（死键，删掉它）";
                continue;
            }

            if (!isset($defaults[$key])) {
                continue;       // 缺省不可读已经报过，别重复
            }

            // ★ 只比集合不比顺序：语序本来就该由译文决定（`October 2026`）
            $want = self::placeholders($defaults[$key]);
            $got = self::placeholders($text);
            if ($want !== $got) {
                $errors[] = "{$key}：占位符不一致 —— 源码缺省用 ["
                    . self::named($want) . ']，表里写 ['
                    . self::named($got) . ']（漏的会原样显示成 `:name`）';
            }
        }

        return $errors;
    }

    /** @param list<string> $names */
    private static function named(array $names): string
    {
        return \implode(' ', \array_map(static fn (string $n): string => ':' . $n, $names));
    }

    /**
     * 家族里每条键去掉前缀后的尾巴。
     *
     * @param array<string, string> $entries
     * @return list<string>
     */
    private static function suffixesOf(array $entries, string $prefix): array
    {
        $out = [];
        foreach ($entries as $key => $_) {
            if (\str_starts_with($key, $prefix)) {
                $out[] = \substr($key, \strlen($prefix));
            }
        }

        return $out;
    }

    /**
     * 1..N 里第一个缺号；全数字且连续 ⇒ `null`。
     *
     * @param list<string> $suffixes
     */
    private static function firstGap(array $suffixes): ?int
    {
        foreach ($suffixes as $suffix) {
            if ($suffix === '' || !\ctype_digit($suffix)) {
                return null;   // 非数字后缀：没有"第几格"的概念，不判
            }
        }

        $seen = \array_fill_keys(\array_map('intval', $suffixes), true);
        for ($n = 1; $n <= \count($seen); $n++) {
            if (!isset($seen[$n])) {
                return $n;
            }
        }

        return null;
    }

    /** @param array<string, string> $family */
    private static function startsWithAnyPrefix(array $family, string $key): bool
    {
        foreach ($family as $prefix => $_) {
            if (\str_starts_with($key, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
