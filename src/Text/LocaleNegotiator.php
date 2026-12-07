<?php
declare(strict_types=1);

namespace Drift\Text;

/**
 * 从平台偏好里挑一门**应用能渲染**的语言。
 *
 * 两侧都是数据：`$preferred` 是平台回答的"用户想要什么"（`Platform::uiLanguages()`），
 * `$available` 是应用"有表可翻"的那几门。框架不替谁做主 —— 只做一次 RFC 4647
 * lookup：按偏好顺序、每门语言由具体到泛化（{@see Locale::parents()}）找第一个
 * 落在 `$available` 里的。
 *
 * ★ **不做近似匹配**：`zh-TW` 不命中 `zh-CN`。两者共享 `zh` 父级，但把繁体用户
 *   悄悄塞进简体，比"用默认"更难排查 —— 所以 `available` 里没有精确的父级就返回
 *   `null`，由调用方决定默认（通常 `$available[0]`）。
 * ★ 返回 `null` 不是失败：`?? new Locale($available[0])` 一行就够；"猜一个"会让
 *   调用方丢掉"这次没匹配上"这个信息（日志、埋点、给用户看的语言开关都靠它）。
 * ★ 不读环境、不碰平台：纯粹是两份清单的匹配，所以能单测到底。
 *
 * @api
 */
final class LocaleNegotiator
{
    /**
     * @param list<string> $available 应用有表的语言标签（顺序即默认优先级）
     * @param list<string> $preferred 用户偏好，最想要的在前
     * @return Locale|null 没匹配上 ⇒ `null`
     */
    public static function negotiate(array $available, array $preferred): ?Locale
    {
        // 归一化只用于比对；返回时保留应用自己的写法（`zh_CN` 不会变成 `zh-CN`）
        $lookup = [];
        foreach ($available as $tag) {
            if ($tag === '') {
                continue;
            }
            $lookup[\strtolower(\str_replace('_', '-', $tag))] = $tag;
        }

        if ($lookup === []) {
            return null;
        }

        foreach ($preferred as $tag) {
            if ($tag === '') {
                continue;
            }

            foreach ((new Locale($tag))->parents() as $parent) {
                if (isset($lookup[$parent])) {
                    return new Locale($lookup[$parent]);
                }
            }
        }

        return null;
    }
}
