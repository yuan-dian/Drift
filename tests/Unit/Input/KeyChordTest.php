<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Input;

use Drift\Input\KeyChord;
use Drift\Input\OsFamily;
use PHPUnit\Framework\TestCase;

/**
 * 键位的**显示**：同一 chord 在两套习惯下的写法。
 *
 * ★ 表里必须有「不该变」的行（`F5` / 无修饰键）：只测 macOS 符号时，
 *   「全部符号化」也能全绿。
 */
final class KeyChordTest extends TestCase
{
    /**
     * @return array<string, array{0: KeyChord, 1: string, 2: string}>
     */
    private static function table(): array
    {
        return [
            '⌘R / Ctrl+R' => [KeyChord::ctrl('R'), '⌘R', 'Ctrl+R'],
            '⇧⌘Z / Ctrl+Shift+Z' => [
                KeyChord::make('Z', ctrl: true, shift: true),
                '⇧⌘Z',
                'Ctrl+Shift+Z',
            ],
            '⌥← / Alt+Left' => [KeyChord::alt('Left'), '⌥←', 'Alt+Left'],
            'F5 不变' => [KeyChord::f(5), 'F5', 'F5'],
            '无修饰键不变' => [KeyChord::enter(), '↩', 'Enter'],
            'Esc 缩写' => [KeyChord::escape(), 'Esc', 'Escape'],
        ];
    }

    public function testNativeLabelTable(): void
    {
        foreach (self::table() as $label => [$chord, $mac, $win]) {
            self::assertSame($mac, $chord->nativeLabel(OsFamily::Macos), $label . '（macOS）');
            self::assertSame($win, $chord->nativeLabel(OsFamily::Windows), $label . '（Windows）');
        }
    }

    public function testFromPhpFamily(): void
    {
        self::assertSame(OsFamily::Macos, OsFamily::fromPhpFamily('Darwin'));
        self::assertSame(OsFamily::Linux, OsFamily::fromPhpFamily('Linux'));
        self::assertSame(OsFamily::Windows, OsFamily::fromPhpFamily('Windows'));
        // 未知家族按 Windows：`Ctrl+R` 比把 ⌘ 摆错平台安全
        self::assertSame(OsFamily::Windows, OsFamily::fromPhpFamily('FreeBSD'));
    }

    public function testControlIsSeparateFromCommand(): void
    {
        // ⌃A 与 ⌘A 必须是两个不同的 chord：前者行首，后者全选
        self::assertFalse(KeyChord::ctrl('A')->is(KeyChord::control('A')));
        self::assertSame('⌃A', KeyChord::control('A')->nativeLabel(OsFamily::Macos));
        self::assertSame('Control+A', KeyChord::control('A')->label());
    }
}
