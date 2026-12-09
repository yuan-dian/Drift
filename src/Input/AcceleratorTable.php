<?php
declare(strict_types=1);

namespace Drift\Input;

use Drift\Errors;

/**
 * 应用级加速键表，排在焦点链之后：焦点控件认得的键归它，认不得才轮到全局快捷键。
 *
 * ★ 让位靠路由顺序而非逐键声明白名单：白名单会漏键，也表达不了"只在编辑时抢"。
 * ★ 剪贴板族在更前面的环，理由不同：它要平台剪贴板，`State` 拿不到。
 * ★ 冲突即 Fatal：同一组合绑两次响亮失败，不静默覆盖（否则用户按了没反应）。
 *
 * @api
 */
final class AcceleratorTable
{
    /**
     * @var array<string, array{0: KeyChord, 1: string}> 组合键 ⇒ [chord, 命令名]
     *
     * ★ 用字符串键而不是 `KeyChord` 对象键：PHP 数组键不接受对象，而 `spl_object_id`
     *   会混淆"同一个值对象的不同实例"——值对象按值相等（`is()` 全字段比较）。
     */
    private array $bindings = [];

    private function __construct()
    {
    }

    public static function make(): self
    {
        return new self();
    }

    /**
     * 绑一条加速键。**重复绑定同一组合 ⇒ Fatal**（见类 docblock）。
     *
     * @param string $command 命令名（走全链：冒泡 → 注册表）
     */
    public function bind(KeyChord $chord, string $command): static
    {
        if ($command === '') {
            Errors::report('AcceleratorTable：命令名不能为空（' . $chord->label() . '）');
        }

        $key = self::keyOf($chord);
        if (isset($this->bindings[$key])) {
            Errors::report(sprintf(
                'AcceleratorTable：组合 %s 被绑了两次（%s 与 %s）—— 冲突必须显式解决，不是后绑覆盖',
                $chord->label(),
                $this->bindings[$key][1],
                $command,
            ));
        }

        $this->bindings[$key] = [$chord, $command];

        return $this;
    }

    /** 查表：命中 ⇒ 命令名；未命中 ⇒ `null`（调用方继续走焦点链） */
    public function resolve(KeyChord $chord): ?string
    {
        return $this->bindings[self::keyOf($chord)][1] ?? null;
    }

    public function isEmpty(): bool
    {
        return $this->bindings === [];
    }

    public function count(): int
    {
        return count($this->bindings);
    }

    /**
     * 组合的字符串键（值语义）。
     *
     * ★ 四个字段全进键：`Ctrl+R` 与 `Ctrl+Shift+R` 是两条不同的加速键，
     *   只按 `label()` 拼会在修饰键顺序变化时漏判 —— 而 `label()` 是给人看的。
     */
    private static function keyOf(KeyChord $chord): string
    {
        return sprintf(
            '%s|%d|%d|%d|%d',
            $chord->key,
            $chord->ctrl ? 1 : 0,
            $chord->alt ? 1 : 0,
            $chord->shift ? 1 : 0,
            $chord->control ? 1 : 0,
        );
    }
}
