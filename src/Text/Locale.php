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
    /**
     * 语言级 RTL：ISO 639 主语言子标签。
     *
     * 表外的语言即使在某些地区用阿拉伯字母书写（脚本级 RTL）也不收 —— 那要读
     * script subtag，判据不同。
     */
    private const array RTL_LANGUAGES = ['ar', 'ckb', 'dv', 'fa', 'he', 'ps', 'sd', 'ug', 'ur', 'yi'];

    public function __construct(public string $tag)
    {
        if ($tag === '') {
            throw new \InvalidArgumentException('Locale tag 不能为空');
        }
    }

    /** 主语言子标签：`zh-CN` ⇒ `zh`。 */
    public function language(): string
    {
        $tag = \str_replace('_', '-', $this->tag);
        $dash = \strpos($tag, '-');

        return \strtolower($dash === false ? $tag : \substr($tag, 0, $dash));
    }

    /**
     * 是否从右往左书写。
     *
     * 只判**语言级** RTL。脚本级 RTL（`az-Arab` / `pa-Arab` 这种）要按 script
     * subtag 判，当前没有消费者，别在这里堆特例。
     *
     * ★ `ku` 不在表里：库尔德语整体用拉丁字母，只有中库尔德语 `ckb` 是 RTL。
     * ★ 框架内部暂无消费者 —— 布局镜像（对齐 / 图标 / 滚动条方向）还没做，
     *   这个方法目前只供应用侧自己判方向；真做镜像时它会成为第一个消费者。
     */
    public function isRtl(): bool
    {
        return \in_array($this->language(), self::RTL_LANGUAGES, true);
    }

    public function equals(self $other): bool
    {
        return $this->tag === $other->tag;
    }
}
