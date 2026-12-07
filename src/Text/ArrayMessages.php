<?php
declare(strict_types=1);

namespace Drift\Text;

/**
 * 内存表实现：`key => 文案`，支持 `:name` 占位符。
 *
 * 不做复数、不做嵌套、不做 ICU —— 那些要 CLDR 数据与语法树，桌面应用的
 * 绝大多数文案用不上；真需要时按 `Messages` 另写实现，不必改契约。
 *
 * @api
 */
final readonly class ArrayMessages implements Messages
{
    /**
     * @param array<string, string> $table
     */
    public function __construct(private array $table)
    {
    }

    public function translate(string $key, array $args = []): string
    {
        $text = $this->table[$key] ?? null;
        if ($text === null) {
            // 返回 key 本身：界面上看得见"这里漏了翻译"，比空白可追。
            return $key;
        }

        return Placeholders::apply($text, $args);
    }

    public function has(string $key): bool
    {
        return isset($this->table[$key]);
    }
}
