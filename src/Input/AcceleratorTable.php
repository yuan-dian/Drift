<?php
declare(strict_types=1);

namespace Drift\Input;

use Drift\Errors;

/**
 * 应用级加速键表，排在焦点链之后：焦点控件认得的键归它，认不得才轮到全局快捷键。
 *
 * ★ 唯一一张「chord → 命令」表：不另设 owner 作用域 —— 上下文可用性归 `CommandGate`，
 *   键位归本表（同名命令在不同上下文是否生效由门控答，不由键位答）。
 * ★ 让位靠路由顺序而非逐键声明白名单：白名单会漏键，也表达不了"只在编辑时抢"。
 * ★ 剪贴板族在更前面的环，理由不同：它要平台剪贴板，`State` 拿不到。
 * ★ 冲突即 Fatal：同一组合绑两次响亮失败，不静默覆盖（否则用户按了没反应）。
 *   `Ctrl+Alt` 同样 Fatal：Windows 上 AltGr 以 `Ctrl+Alt` 上报（AltGr+E 输入 `€`），
 *   绑它会把文本输入抢成命令；改用 `Ctrl+Shift` / 单 `Alt`（macOS 用 ⌘）。
 *
 * @api
 */
final class AcceleratorTable
{
    /**
     * @var array<string, array{0: KeyChord, 1: string, 2: string}> 组合键 ⇒ [chord, 命令名, 帮助标签]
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
     * 绑一条加速键。**重复绑定或 `Ctrl+Alt` ⇒ Fatal**（见类 docblock）。
     *
     * @api
     * @param string $command 命令名（走全链：冒泡 → 注册表）
     * @param ?string $label 帮助里的可读名（`shortcutHelp()`）；不给用命令名
     */
    public function bind(KeyChord $chord, string $command, ?string $label = null): static
    {
        if ($command === '') {
            Errors::report('AcceleratorTable：命令名不能为空（' . $chord->label() . '）');
        }
        if ($chord->ctrl && $chord->alt) {
            Errors::report(sprintf(
                'AcceleratorTable：组合 %s 同时带 Ctrl+Alt —— 与 AltGr 输入字符同形（AltGr=Ctrl+Alt），'
                . '会抢占文本输入；改用 Ctrl+Shift 或单 Alt',
                $chord->label(),
            ));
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

        $text = $label === null || \trim($label) === '' ? $command : $label;
        $this->bindings[$key] = [$chord, $command, $text];

        return $this;
    }

    /** @api 查表：命中 ⇒ 命令名；未命中 ⇒ `null`（调用方继续走焦点链） */
    public function resolve(KeyChord $chord): ?string
    {
        return $this->bindings[self::keyOf($chord)][1] ?? null;
    }

    /**
     * 纯函数状态解析（见 {@see ShortcutResolution}）。
     *
     * 顺序：`Ctrl+Alt` 先判 `Conflict`（即使未绑定也不当快捷键）；已绑定 ⇒ `Matched`
     * （显式绑定普通键，如 Enter 覆盖激活，仍算命中）；未绑定且无命令修饰又不是 F 键
     * ⇒ `NotAccelerator`；其余 `None`。
     *
     * @api
     */
    public function resolveShortcut(KeyChord $chord): ShortcutResolution
    {
        if ($chord->ctrl && $chord->alt) {
            return ShortcutResolution::Conflict;
        }
        if (isset($this->bindings[self::keyOf($chord)])) {
            return ShortcutResolution::Matched;
        }
        if (!$chord->ctrl && !$chord->alt && !$chord->control && !self::isFunctionKey($chord->key)) {
            return ShortcutResolution::NotAccelerator;
        }

        return ShortcutResolution::None;
    }

    /**
     * 快捷键帮助行（按标签 / 快捷键 / 命令稳定排序）。
     *
     * @api
     * @return list<array{shortcut: string, label: string, command: string}>
     */
    public function shortcutHelp(?OsFamily $os = null): array
    {
        $os ??= OsFamily::current();
        $rows = [];
        foreach ($this->bindings as [$chord, $command, $label]) {
            $rows[] = ['shortcut' => $chord->nativeLabel($os), 'label' => $label, 'command' => $command];
        }
        \usort($rows, static fn (array $a, array $b): int
            => [$a['label'], $a['shortcut'], $a['command']] <=> [$b['label'], $b['shortcut'], $b['command']]);

        return $rows;
    }

    /** @api */
    public function isEmpty(): bool
    {
        return $this->bindings === [];
    }

    /** @api */
    public function count(): int
    {
        return count($this->bindings);
    }

    private static function isFunctionKey(string $key): bool
    {
        return \preg_match('/^F(?:[1-9]|1[0-9]|2[0-4])$/', $key) === 1;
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
