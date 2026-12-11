<?php
declare(strict_types=1);

namespace Drift\Text;

/**
 * 回退链的确定性实现（§8.1 第二层）。
 *
 * ★ 链是**能力顺序**（拉丁 → CJK），不是候选名单：`faceFor()` 沿链找第一个
 *   `hasGlyph()` 为真的 face，都不含才退到兜底 —— "某个字不显示"因此在结构上
 *   有一个确定答案（§8.2 坑 5）。
 *
 * ★ 家族解析分两档（§8.2 坑 1）：**逻辑家族**（`sans`/`serif`/`mono`）找不到时
 *   退默认链（落地名是平台配置的事）；**显式家族名**（`FontFamily::named()`）
 *   找不到就返回空 —— 名字是钉死的，没有替代品。
 *
 * @api
 */
final class DeterministicFontCollection implements FontCollection
{
    /**
     * @param array<string, list<FontFace>> $chains 家族名 → 回退链
     */
    /**
     * 已解析的链：`[家族名][逻辑?1:0][字重][倾斜]`。
     *
     * ★ **嵌套数组而不是拼串键**：`resolve()` 每次排版要被问两遍（塑形一遍、
     *   行高与基线一遍），而拼那个 `名字|L|400|normal` 本身就要 307ns（4 次拼接 +
     *   2 次枚举读值），占命中路径 423ns 的七成。按值直接查表零分配 ⇒ 140ns。
     * ★ 四层都按**值**做键，不引入摘要、不做字符串规范化 —— 查表本来就该是查表。
     *
     * @var array<string, array<int, array<int, array<string, list<FontFace>>>>>
     */
    private array $resolved = [];

    public function __construct(
        private readonly array $chains,
        private readonly FontFace $notdef,
        private readonly string $defaultFamily = 'sans',
    ) {
    }

    public function resolve(FontFamily $family, FontWeight $weight, FontSlant $slant): array
    {
        // ★ 链只取决于样式，不取决于码位。塑形里每字符都问一次，排序链是主要成本
        //   （63 KB 实测占塑形约一半）；缓存已排好的链，faceFor() 只做覆盖判定。
        $name = $family->name;
        $logical = $family->isLogical() ? 1 : 0;
        $weightValue = $weight->value;
        $slantValue = $slant->value;

        $cached = $this->resolved[$name][$logical][$weightValue][$slantValue] ?? null;
        if ($cached !== null) {
            return $cached;
        }

        $chain = $this->chains[$name] ?? null;
        if ($chain === null) {
            if (!$family->isLogical()) {
                return $this->resolved[$name][$logical][$weightValue][$slantValue] = [];
            }
            $chain = $this->chains[$this->defaultFamily] ?? [];
        }

        // 排序键 = (倾斜是否匹配, 字重距离, 注册序)：注册序兜底 ⇒ 结果与 usort 稳定性无关
        $ranked = [];
        foreach ($chain as $index => $face) {
            $ranked[] = [
                $face->slant() === $slant ? 0 : 1,
                $face->weight()->distanceTo($weight),
                $index,
                $face,
            ];
        }
        usort($ranked, static function (array $a, array $b): int {
            return [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]];
        });

        $faces = [];
        foreach ($ranked as $entry) {
            $faces[] = $entry[3];
        }

        return $this->resolved[$name][$logical][$weightValue][$slantValue] = $faces;
    }

    public function faceFor(int $codepoint, FontFamily $family, FontWeight $weight, FontSlant $slant): FontFace
    {
        foreach ($this->resolve($family, $weight, $slant) as $face) {
            if ($face->hasGlyph($codepoint)) {
                return $face;
            }
        }
        return $this->notdef;
    }

    public function notdef(): FontFace
    {
        return $this->notdef;
    }
}
