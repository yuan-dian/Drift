<?php
declare(strict_types=1);

namespace Drift\Text;

/**
 * `:name` 占位符替换 —— 全仓唯一实现。
 *
 * ★ 用 `strtr()` 的数组形式：**最长键优先 + 单次扫描**。逐条 `str_replace` 会让
 *   `:n` 吃掉 `:num` 的前缀，而且结果随 `$args` 的书写顺序变 —— 换个参数顺序
 *   bug 就消失，是最难查的那类。
 * ★ 单次扫描还保证替换结果不会被二次替换：`[':a' => ':b', ':b' => 'X']` 对 `:a`
 *   得 `:b`，不会串成 `X`。
 *
 * @internal `Messages` 实现与 `BuildContext::text()` 共用这一份，别各写一套
 */
final class Placeholders
{
    /**
     * @param array<string, int|float|string> $args 空数组 ⇒ 原样返回（不做任何扫描）
     */
    public static function apply(string $text, array $args): string
    {
        if ($args === []) {
            return $text;
        }

        $pairs = [];
        foreach ($args as $name => $value) {
            $pairs[':' . $name] = (string) $value;
        }

        return \strtr($text, $pairs);
    }
}
