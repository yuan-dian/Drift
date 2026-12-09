<?php
declare(strict_types=1);

namespace Drift\Platform\Macos;

/**
 * macOS 键位 → 框架语义键位的规范化。
 *
 * ★ `KeyChord::$ctrl` 是「命令修饰键位」：Windows / Linux 上是 Ctrl，macOS 上是 ⌘。
 *   桥只把原生修饰位翻成这三个语义位，平台差异全部收在这一层。
 * ★ 无歧义映射：`⌘↑/↓` = 文档首/尾（macOS 笔记本没有 Home/End 物理键）；
 *   `⌘←/→` = 行首/行尾，落成裸 `Home/End`（多行框由 `moveToLineEdge` 处理）。
 * ★ `⌥←/→` **不在这里改写**：它与应用的 `Alt+Left`（后退）同名，全局改写会吞掉
 *   后者。改由 `TextKeymap` 认 `Alt+←/→` —— 文本控件先消费，其他控件落回加速键。
 * ★ 纯函数、无状态：`MacosPlatform::translate()` 只转调，判据可以逐条喂。
 *
 * @internal 平台实现；应用只认 Drift\Input\KeyChord
 */
final class MacosKeymap
{
    /**
     * @return array{key: string, ctrl: bool, alt: bool}
     */
    public static function normalize(string $key, bool $ctrl, bool $alt): array
    {
        if ($ctrl) {
            if ($key === 'Up') {
                return ['key' => 'Home', 'ctrl' => true, 'alt' => false];
            }
            if ($key === 'Down') {
                return ['key' => 'End', 'ctrl' => true, 'alt' => false];
            }
            // ⌘←/→ 是行首/行尾：落成裸 Home/End，多行框走 moveToLineEdge，
            // 单行框的 Home/End 本就等于文档首（行首）。
            if ($key === 'Left') {
                return ['key' => 'Home', 'ctrl' => false, 'alt' => false];
            }
            if ($key === 'Right') {
                return ['key' => 'End', 'ctrl' => false, 'alt' => false];
            }
        }

        return ['key' => $key, 'ctrl' => $ctrl, 'alt' => $alt];
    }
}
