<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Input;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Input\AcceleratorTable;
use Drift\Input\KeyChord;
use Drift\Input\OsFamily;
use Drift\Input\ShortcutResolution;

/**
 * AcceleratorTable：快捷键表（§9.1 第 ① 环）。
 *
 * 判据全部落在值语义上，不碰树也不碰帧 ⇒ Unit 层。
 * 「同一组合绑两次 ⇒ Fatal」那条是**冲突不静默**（G2），要真起子进程验
 * `exit 3` + Errors.log ⇒ 走 `runFatalCase()`（用例在 `tests/Support/fatal_cases.php`）。
 */
final class AcceleratorTableTest extends SmokeTestCase
{
    private function logPath(): string
    {
        return \sys_get_temp_dir() . '/drift-accel-' . \getmypid() . '.log';
    }
    public function testResolveAndCount(): void
    {
        $accel = AcceleratorTable::make()
            ->bind(KeyChord::ctrl('R'), 'users.refresh')
            ->bind(KeyChord::f(5), 'users.refresh');

        check(
            'AcceleratorTable · 绑定后可查（Ctrl+R / F5 ⇒ 同一命令）',
            $accel->resolve(KeyChord::ctrl('R')) === 'users.refresh'
                && $accel->resolve(KeyChord::f(5)) === 'users.refresh',
        );
        check(
            'AcceleratorTable · 未绑定的组合 ⇒ null（调用方继续走焦点链）',
            $accel->resolve(KeyChord::ctrl('N')) === null,
        );
        check(
            'AcceleratorTable · 修饰键不同 ⇒ 不同组合（Ctrl+R ≠ Ctrl+Shift+R）',
            $accel->resolve(KeyChord::make('R', true, false, true)) === null,
        );
        check('AcceleratorTable · 计数 2 / 空表 isEmpty', $accel->count() === 2 && AcceleratorTable::make()->isEmpty());

        $this->flushChecks();
    }

    /**
     * G2：同一组合绑两次 ⇒ 响亮失败。
     *
     * ★ 后绑覆盖前绑的表现是"用户按了没反应，也不报错" —— 典型的半静默，
     *   所以这里必须验到 `exit 3`（`Errors::report()` 的 FATAL 落点）而
     *   不是"返回了什么"。
     * ★ 退出码用 `=== 3` 而不是 `!== 0`：`2` 是 case 名拼错（`unknown case`），
     *   照 `!== 0` 判会把"用例根本没跑"当成通过。
     */
    public function testDuplicateBindingFailsLoudly(): void
    {
        $log = $this->logPath();
        fresh($log);
        [$code, $out] = runFatalCase('accel-conflict', $log);

        check(
            'AcceleratorTable · 同一组合绑两次 ⇒ 退出码 = 3（不后绑覆盖前绑）',
            $code === 3,
            '实际 ' . $code . ' / ' . $out,
        );
        check(
            'AcceleratorTable · 冲突写了 Errors.log（点名 AcceleratorTable）',
            \str_contains(logText($log), 'AcceleratorTable'),
            '日志：' . \trim(logText($log)),
        );

        $this->flushChecks();
    }

    public function testResolveShortcutStates(): void
    {
        $table = AcceleratorTable::make()
            ->bind(KeyChord::ctrl('R'), 'users.refresh')
            ->bind(KeyChord::f(5), 'users.refresh')
            ->bind(KeyChord::enter(), 'dialog.confirm');

        check(
            '快捷键状态 · 已绑定（含显式绑 Enter）⇒ Matched',
            $table->resolveShortcut(KeyChord::ctrl('R')) === ShortcutResolution::Matched
                && $table->resolveShortcut(KeyChord::f(5)) === ShortcutResolution::Matched
                && $table->resolveShortcut(KeyChord::enter()) === ShortcutResolution::Matched,
        );
        check(
            '快捷键状态 · 未绑定修饰键组合 ⇒ None（交回焦点链）',
            $table->resolveShortcut(KeyChord::ctrl('N')) === ShortcutResolution::None
                && $table->resolveShortcut(KeyChord::shift('F10')) === ShortcutResolution::None,
        );
        check(
            '快捷键状态 · 未绑定普通键 ⇒ NotAccelerator（文本 / 导航不归加速键）',
            $table->resolveShortcut(KeyChord::tab()) === ShortcutResolution::NotAccelerator
                && $table->resolveShortcut(KeyChord::make('A')) === ShortcutResolution::NotAccelerator,
        );
        check(
            '快捷键状态 · Ctrl+Alt 与 AltGr 同形 ⇒ Conflict（不匹配任何绑定）',
            $table->resolveShortcut(KeyChord::make('E', ctrl: true, alt: true)) === ShortcutResolution::Conflict,
        );

        $this->flushChecks();
    }

    public function testShortcutHelpSnapshot(): void
    {
        $table = AcceleratorTable::make()
            ->bind(KeyChord::ctrl('R'), 'users.refresh', 'Refresh')
            ->bind(KeyChord::ctrl('N'), 'file.new', 'New')
            ->bind(KeyChord::f(5), 'users.refresh');

        $windows = $table->shortcutHelp(OsFamily::Windows);
        $mac = $table->shortcutHelp(OsFamily::Macos);

        check(
            '快捷键帮助 · Windows 快照（按标签排序，缺标签回落命令名）',
            $windows === [
                ['shortcut' => 'Ctrl+N', 'label' => 'New', 'command' => 'file.new'],
                ['shortcut' => 'Ctrl+R', 'label' => 'Refresh', 'command' => 'users.refresh'],
                ['shortcut' => 'F5', 'label' => 'users.refresh', 'command' => 'users.refresh'],
            ],
            \json_encode($windows, \JSON_UNESCAPED_UNICODE) ?: '',
        );
        check(
            '快捷键帮助 · macOS 快照（Ctrl 语义位映射 ⌘）',
            $mac[0]['shortcut'] === '⌘N' && $mac[1]['shortcut'] === '⌘R' && $mac[2]['shortcut'] === 'F5',
            \json_encode(\array_column($mac, 'shortcut'), \JSON_UNESCAPED_UNICODE) ?: '',
        );
        check('快捷键帮助 · 空表 ⇒ 空数组', AcceleratorTable::make()->shortcutHelp(OsFamily::Linux) === []);

        $this->flushChecks();
    }

    /** Ctrl+Alt 与 AltGr 同形：绑它把文本输入抢成命令 ⇒ 必须响亮失败 */
    public function testAltGrChordFailsLoudly(): void
    {
        $log = $this->logPath();
        fresh($log);
        [$code, $out] = runFatalCase('accel-altgr', $log);

        check(
            'AcceleratorTable · Ctrl+Alt 绑定 ⇒ 退出码 = 3（AltGr 冲突不静默）',
            $code === 3,
            '实际 ' . $code . ' / ' . $out,
        );
        check(
            'AcceleratorTable · AltGr 冲突日志点名 AltGr',
            \str_contains(logText($log), 'AltGr') && \str_contains(logText($log), 'AcceleratorTable'),
            '日志：' . \trim(logText($log)),
        );

        $this->flushChecks();
    }
}
