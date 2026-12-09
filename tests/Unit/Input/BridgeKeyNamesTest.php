<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Input;

use Drift\Input\KeyChord;
use PHPUnit\Framework\TestCase;

/**
 * 三个 C++ 桥的键名必须在框架认的集合里（白名单，不是黑名单）。
 *
 * ★ 黑名单（`Arrow*` / `BackSpace`）只能抓已经犯过的错；白名单对**任意拼写**
 *   生效 —— `Return` / `Page_Up` / `ArrowUp` 都会红。
 * ★ 单字符（字母 / 数字 / 标点）与 F1–F24 由形状放行，不进常量表。
 */
final class BridgeKeyNamesTest extends TestCase
{
    /** @return array<string, string> */
    private static function bridges(): array
    {
        $root = \dirname(__DIR__, 3);

        return [
            'macos' => $root . '/cpp-src/macos/drift_macos.mm',
            'x11' => $root . '/cpp-src/x11/drift_x11.cc',
            'win32' => $root . '/cpp-src/win32/drift_win32.cc',
        ];
    }

    public function testBridgeKeyNamesAreKnown(): void
    {
        $known = KeyChord::knownKeyNames();

        foreach (self::bridges() as $name => $path) {
            $text = (string) \file_get_contents($path);
            self::assertNotSame('', $text, $name . ' 桥文件读不到');

            // 三平台的函数名不同，取最早出现的那个；函数体到第一个 default: 为止。
            $start = null;
            foreach (['keyNameFromCode', 'keyNameFromVk', 'keyName'] as $fn) {
                $pos = \strpos($text, $fn);
                if ($pos !== false && ($start === null || $pos < $start)) {
                    $start = $pos;
                }
            }
            self::assertNotNull($start, $name . ' 找不到 keyName 函数');
            $end = \strpos($text, 'default:', $start);
            self::assertNotFalse($end, $name . ' 找不到 default:');

            \preg_match_all('/return "([^"]*)"/', \substr($text, $start, $end - $start), $m);
            self::assertNotSame([], $m[1], $name . ' 没解析到任何键名');

            foreach (\array_unique($m[1]) as $raw) {
                // C++ 字面量里的 `\\` 是反斜杠键，先还原成单字符再判形状。
                $key = \stripcslashes($raw);
                if ($key === '' || \strlen($key) === 1) {
                    continue;
                }
                if (\preg_match('/^F(?:[1-9]|1[0-9]|2[0-4])$/', $key) === 1) {
                    continue;
                }
                self::assertContains(
                    $key,
                    $known,
                    $name . ' 桥返回了框架不认的键名：' . $key,
                );
            }
        }
    }
}
