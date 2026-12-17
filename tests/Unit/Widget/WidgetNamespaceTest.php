<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Widget;

use Drift\Dev\Tests\Support\SmokeTestCase;

/**
 * 控件层命名空间分组的登记表（A267）。
 *
 * 根目录平铺通用控件与核心机制；子目录 = 族或角色，且**只有共享协议或值对象
 * 的类型群才成族**。取舍写在这里 —— 新增目录要改这张表，删组也要。
 * 每组至少两个类型：单文件命名空间是过度切分。
 */
final class WidgetNamespaceTest extends SmokeTestCase
{
    /** 子目录 => 一句话理由 */
    private const GROUPS = [
        'Animation' => '动画设施与驱动控件（Curve / AnimationController / Animated*）',
        'Interaction' => '交互协议与值对象（InteractionSpec / FocusHost / PasteTarget / Activatable / ActivationContext / Draggable / DragTarget）',
        'Menu' => '菜单族（Menu / MenuBar / MenuItem / ContextMenu）',
        'Picker' => '日期时间选择族（DatePicker / DateTimePicker / CalendarPickerState / CalendarView / TimeView / PickerPanelSignal）',
        'Semantics' => '无障碍语义协议（SemanticsSpec / SemanticsBuilder / SemanticsExpandable / SemanticsValueEditable）',
        'Table' => '表格族（Table / TableState / TableColumn / TableBox / ...）',
        'Traits' => '能力面与宿主 helper 的 trait',
    ];

    /** 每组最少类型数：单文件命名空间不值得存在 */
    private const MIN_TYPES = 2;

    public function testEverySubdirectoryIsARegisteredGroup(): void
    {
        $actual = [];
        foreach ((array) glob(dirname(__DIR__, 3) . '/src/Widget/*', GLOB_ONLYDIR) as $dir) {
            $actual[] = basename((string) $dir);
        }
        \sort($actual);
        $expected = \array_keys(self::GROUPS);
        \sort($expected);

        check(
            'Widget 命名空间 · 子目录 = 登记表（新增分组要先写理由）',
            $actual === $expected,
            '实际：' . \implode(',', $actual) . '；登记：' . \implode(',', $expected)
        );

        $this->flushChecks();
    }

    public function testEveryGroupHasAtLeastTwoTypes(): void
    {
        foreach (self::GROUPS as $group => $why) {
            $count = \count((array) glob(dirname(__DIR__, 3) . '/src/Widget/' . $group . '/*.php'));
            check(
                'Widget 命名空间 · ' . $group . ' 至少 ' . self::MIN_TYPES . ' 个类型（' . $why . '）',
                $count >= self::MIN_TYPES,
                '实际 ' . $count . ' 个'
            );
        }

        $this->flushChecks();
    }

    public function testTimeValueTypesLiveInTextLayer(): void
    {
        foreach (['LocalDate', 'LocalTime', 'LocalDateTime', 'YearMonth', 'DateFormat'] as $short) {
            $inText = \class_exists('Drift\\Text\\' . $short);
            $inWidget = \class_exists('Drift\\Widget\\' . $short);
            check(
                'Widget 命名空间 · ' . $short . ' 住 Drift\\Text',
                $inText && !$inWidget,
                'Text 侧：' . ($inText ? '有' : '无') . '；Widget 侧：' . ($inWidget ? '有' : '无')
            );
        }

        $this->flushChecks();
    }
}
