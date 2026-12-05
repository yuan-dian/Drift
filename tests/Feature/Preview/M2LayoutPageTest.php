<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Preview;

use Drift\App\FocusManager;
use Drift\App\Frame;
use Drift\Dev\Preview\M2LayoutPage;
use Drift\Dev\Smoke\Frame\SurfaceProbe;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Errors;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Layout\Overflow;
use Drift\Layout\RenderBox;
use Drift\Layout\RenderFlex;
use Drift\Layout\RenderObject;
use Drift\Rendering\DisplayList;
use Drift\Rendering\RecordingCanvas;
use Drift\Text\DeterministicFontManager;
use Drift\Text\DeterministicMetricsProvider;
use Drift\Text\DeterministicShaper;
use Drift\Theme\ThemeData;
use Drift\Widget\BuildContext;
use Drift\Widget\Element;
use Drift\Widget\Padding;

/**
 * 控件族夹具页**整体**的性质（原 tools/M2Conformance.php 的运行时半场，A136 / A138）。
 *
 * 这一层断的不是"某个控件对不对"，而是"一页真装起来之后"的整页性质：挂载即封存、
 * 两帧几何稳定、平移无关、弹性容器显式声明溢出、全程零 Errors、录制栈归零、Tab 序。
 * 单控件绿了不等于组合起来绿 —— 这些只有把夹具页真的挂载跑帧才判得出来。
 *
 * ## 为什么在 PHPUnit 而不在 smoke 脚本
 *
 * 这八条判据的依赖闭包完全自包含（所有 `$m2*` 都在段内定义，`M2LayoutPage` 走 autoload），
 * 不带 `exit(3)` 子进程语义，也不需要 `$probe` 那类跨 17 个区的脚本级全局 —— 正是 A138
 * 说的「按域迁移」的形状。搬过来后 `check()` 一个字没改，仍由 `SmokeTestCase` 汇总失败。
 *
 * ## 框架对应与排坑
 *
 * Flutter `testWidgets` 的 `pumpWidget` 与 Qt `QTest` 的 widget test 都要先真挂载、再推进
 * 事件循环才断言几何：这里对应的就是 `mount()` + 两次 `Frame::run()`。最常见的坑是只推
 * 一帧就判"稳定" —— 那一帧只是首次布局，身份/几何在第二次 pump 才暴露漂移，所以两条
 * 帧判据必须各跑一次，不能合并。
 */
final class M2LayoutPageTest extends SmokeTestCase
{
    public function testWholeFixturePageHasComposedProperties(): void
    {
        $m2Theme = ThemeData::light();
        $m2Metrics = new DeterministicMetricsProvider(
            DeterministicFontManager::standard()->collection(),
            new DeterministicShaper(),
        );
        $m2Page = new M2LayoutPage();
        $m2Element = $m2Page->createElement();
        $m2Element->mount(null, new BuildContext(360.0, 300.0, $m2Theme, $m2Metrics));

        // 挂载即封存：封存漏一个，那个控件就还能在帧间被改，所有"按版本缓存"的前提都没了
        $m2Unsealed = [];
        $m2WalkElements = function (Element $e) use (&$m2WalkElements, &$m2Unsealed): void {
            if (!$e->widget()->isSealed()) {
                $m2Unsealed[] = $e->widget()::class;
            }
            $e->visitChildren($m2WalkElements);
        };
        $m2WalkElements($m2Element);
        check('Seal · 夹具页挂载后全树 Widget 已封存', $m2Unsealed === [], implode('；', $m2Unsealed));

        $m2Surface = new SurfaceProbe();
        $m2Surface->resize(360, 300, 1.0);
        $m2Frame = new Frame($m2Surface);
        $m2Constraints = BoxConstraints::tight(new Size(360.0, 300.0));

        Errors::reset();
        $m2Frame->run($m2Element, $m2Constraints, 16.0);
        $m2First = self::boxes($m2Element->effectiveBox());
        $m2Frame->run($m2Element, $m2Constraints, 32.0);
        $m2Second = self::boxes($m2Element->effectiveBox());

        check(
            'Box · 无状态变化的两帧之间盒身份稳定（没有第二条造盒路径每帧造新盒）',
            array_column($m2First, 'id') === array_column($m2Second, 'id') && $m2First !== [],
            sprintf('帧1 %d 盒 / 帧2 %d 盒', count($m2First), count($m2Second))
        );
        check('Layout · 夹具页同约束两帧 ⇒ 盒树几何逐一相等', self::normalize($m2First) === self::normalize($m2Second));

        // 位置无关：整体平移 20,20 之后内部几何不该变（子不自定位）
        $m2Padded = Padding::make($m2Page)->all(20.0)->createElement();
        $m2Padded->mount(null, new BuildContext(400.0, 340.0, $m2Theme, $m2Metrics));
        $m2Padded->effectiveBox()?->layout(BoxConstraints::tight(new Size(400.0, 340.0)));
        $m2PaddedBoxes = self::boxes($m2Padded->effectiveBox());
        check(
            'Layout · 夹具页整体位置无关（平移 20,20 后内部几何逐一相等）',
            self::normalize($m2First) === self::normalize(array_slice($m2PaddedBoxes, 1))
        );

        // 会超的容器不许静默：弹性容器必须显式声明 Report（默认 Clip 会让溢出无声消失）
        $m2FlexCount = 0;
        $m2FlexBad = [];
        $m2WalkObjects = function (RenderObject $ro) use (&$m2WalkObjects, &$m2FlexCount, &$m2FlexBad): void {
            if ($ro instanceof RenderFlex) {
                ++$m2FlexCount;
                if ($ro->overflow() !== Overflow::Report) {
                    $m2FlexBad[] = $ro::class . '=' . $ro->overflow()->name;
                }
            }
            $ro->visitChildren($m2WalkObjects);
        };
        $m2WalkObjects($m2Element->effectiveBox());
        check(
            'Layout · 夹具页内弹性容器全部显式声明 Report（' . $m2FlexCount . ' 个 RenderFlex）',
            $m2FlexCount > 0 && $m2FlexBad === [],
            implode('；', $m2FlexBad)
        );

        $m2Diagnostics = Errors::recentDiagnostics();
        check(
            'Errors · 夹具页渲染全程零记录（没有安静发生的坏事）',
            $m2Diagnostics === [],
            count($m2Diagnostics) . ' 条：' . implode('；', array_slice($m2Diagnostics, 0, 3))
        );

        // 录制结束栈必须归零 —— 缓冲复用的前提
        $m2List = new DisplayList();
        $m2Element->effectiveBox()?->paint(new RecordingCanvas($m2List));
        check(
            'Rendering · 夹具页录制结束 save/clip 栈深度归零',
            $m2List->saveDepth() === 0 && $m2List->clipDepth() === 0,
            sprintf('save=%d clip=%d', $m2List->saveDepth(), $m2List->clipDepth())
        );

        // Tab 序按文档序：整页装配之后仍然成立（顺序错位只有在真实容器嵌套里才暴露）
        $m2Focus = new FocusManager();
        $m2Focus->collect([$m2Element]);
        $m2FocusOrder = array_map(static fn (Element $e): string => $e->widget()::class, $m2Focus->order());
        check(
            'Focus · 夹具页内可聚焦控件按文档序进链',
            $m2FocusOrder === ['Drift\Widget\Button', 'Drift\Widget\Button', 'Drift\Widget\Button'],
            implode(' → ', $m2FocusOrder)
        );

        $this->flushChecks();
    }

    /**
     * 盒树扁平化：类名 / 尺寸 / 偏移 / 身份。
     *
     * @return list<array{class: string, w: ?float, h: ?float, ox: float, oy: float, id: int}>
     */
    private static function boxes(?RenderObject $root): array
    {
        if ($root === null) {
            return [];
        }
        $out = [];
        $walk = function (RenderObject $ro) use (&$out, &$walk): void {
            if ($ro instanceof RenderBox) {
                $out[] = [
                    'class' => $ro::class,
                    'w' => $ro->size()?->width,
                    'h' => $ro->size()?->height,
                    'ox' => $ro->offsetX(),
                    'oy' => $ro->offsetY(),
                    'id' => spl_object_id($ro),
                ];
            }
            $ro->visitChildren($walk);
        };
        $walk($root);

        return $out;
    }

    /** 以首盒为基准归一化（剥掉整体平移，只留内部几何） */
    private static function normalize(array $boxes): array
    {
        if ($boxes === []) {
            return [];
        }
        $rx = $boxes[0]['ox'];
        $ry = $boxes[0]['oy'];

        return array_map(
            static fn (array $b): array => [$b['class'], $b['w'], $b['h'], $b['ox'] - $rx, $b['oy'] - $ry],
            $boxes,
        );
    }
}
