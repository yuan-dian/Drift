<?php
declare(strict_types=1);

namespace Drift\Text;

/**
 * 一门语言：BCP 47 标签（`zh-CN` / `en` / `ar-EG`）。
 *
 * 只做**判定**，不做翻译 —— 翻译在 `Messages`。两者分开是因为"用哪种语言"
 * 是语境（沿树继承、可局部覆盖），"这句话怎么说"是数据（按 key 查表）。
 *
 * ★ 空标签是配置错误，构造即抛：`''` 常来自"读了空配置没判"，静默当成
 *   "没设语言"会让整棵树回退到无提示的默认语言。
 *
 * @api
 */
final readonly class Locale
{
    public function __construct(public string $tag)
    {
        if ($tag === '') {
            throw new \InvalidArgumentException('Locale tag 不能为空');
        }
    }

    /** 主语言子标签：`zh-CN` ⇒ `zh`。 */
    public function language(): string
    {
        $parents = $this->parents();

        // 退化标签（`x-foo` 这种全是单字母子标签）切不出父级，原样小写返回。
        return $parents === [] ? \strtolower(\str_replace('_', '-', $this->tag)) : $parents[\count($parents) - 1];
    }

    /**
     * 回退链：由具体到泛化，末项即 {@see self::language()}。
     *
     * `zh-Hant-TW` ⇒ `['zh-hant-tw', 'zh-hant', 'zh']`；`en_US` ⇒ `['en-us', 'en']`。
     *
     * ★ 一律小写：BCP 47 的标签大小写不承载语义，查表时两套大小写就是两份真相。
     * ★ 单字母子标签（`-u-` 扩展 / `-x-` 私有）之后**不再切**：`en-US-u-ca-gregory`
     *   的父级是 `en-US`，继续切会造出 `en-us-u-ca` 这种谁也不认识的中间标签 ——
     *   查表时它只是白查一次，但会让人以为"回退链有三级"。
     *
     * @return list<string>
     */
    public function parents(): array
    {
        $parts = [];
        foreach (\explode('-', \str_replace('_', '-', $this->tag)) as $part) {
            if ($part === '' || \strlen($part) === 1) {
                break;
            }
            $parts[] = \strtolower($part);
        }

        $out = [];
        for ($n = \count($parts); $n >= 1; $n--) {
            $out[] = \implode('-', \array_slice($parts, 0, $n));
        }

        return $out;
    }

    public function equals(self $other): bool
    {
        return $this->tag === $other->tag;
    }
}
