<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Platform;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Platform\Macos\MacosKeymap;

/**
 * macOS 键位规范化：三条平台惯例 + 不该动的组合。
 *
 * ★ 这张表是「桥的键名 + 修饰位」到「框架语义键位」的唯一契约。桥改键名
 *   （`ArrowLeft` → `Left`）或修饰位（⌘/⌃ 分家）时，这里先红，再改实现。
 * ★ 必须有无变化的行（`⌘A` / `⌥8`）：只测三条改写时，"全部改写"也能全绿。
 */
final class MacosKeymapTest extends SmokeTestCase
{
    /**
     * @return array<string, array{0: string, 1: bool, 2: bool, 3: string, 4: bool, 5: bool}>
     */
    private static function table(): array
    {
        return [
            '⌘↑ ⇒ Ctrl+Home（无 Home 物理键）' => ['Up', true, false, 'Home', true, false],
            '⌘↓ ⇒ Ctrl+End' => ['Down', true, false, 'End', true, false],
            '⌥← 不变（交给 TextKeymap）' => ['Left', false, true, 'Left', false, true],
            '⌥→ 不变' => ['Right', false, true, 'Right', false, true],
            '⌘A 不变' => ['A', true, false, 'A', true, false],
            '⌥↑ 不变（不是文档首）' => ['Up', false, true, 'Up', false, true],
            '⌥8 不变（特殊字符）' => ['8', false, true, '8', false, true],
            '⌘⌥↑ 取 ⌘' => ['Up', true, true, 'Home', true, false],
            '⌘← ⇒ Home（行首）' => ['Left', true, false, 'Home', false, false],
            '⌘→ ⇒ End（行尾）' => ['Right', true, false, 'End', false, false],
        ];
    }

    public function testNormalizeTable(): void
    {
        foreach (self::table() as $label => [$key, $ctrl, $alt, $wantKey, $wantCtrl, $wantAlt]) {
            $got = MacosKeymap::normalize($key, $ctrl, $alt);
            check(
                'MacosKeymap · ' . $label,
                $got['key'] === $wantKey && $got['ctrl'] === $wantCtrl && $got['alt'] === $wantAlt,
                \sprintf('实际 %s ctrl=%d alt=%d', $got['key'], $got['ctrl'] ? 1 : 0, $got['alt'] ? 1 : 0),
            );
        }

        $this->flushChecks();
    }
}
