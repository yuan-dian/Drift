<?php
declare(strict_types=1);

namespace Drift\Text;

/**
 * 消息表：把 key 翻成当前语言的一句话。
 *
 * 契约只有一条 —— **缺失必须返回可见的 key，不能返回空串**。空串在界面上
 * 与"这行本来就没内容"无法区分，是静默失败；返回 key 至少一眼能看出漏了翻译。
 *
 * @api
 */
interface Messages
{
    /**
     * @param array<string, int|float|string> $args 占位符 `:name` 的取值；只做字符串化，
     *        不做数字本地化（千分位 / 小数点）—— 要那样就在传进来之前自己格式化
     */
    public function translate(string $key, array $args = []): string;

    /** 表里有没有这条（用于"缺失时走另一条文案"这种显式回退）。 */
    public function has(string $key): bool;
}
