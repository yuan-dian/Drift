<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Debug;

use Drift\App\Application;
use Drift\Core\Pipeline;
use Drift\Dev\Smoke\Frame\SurfaceProbe;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\DevTools\App\DebugSession;
use Drift\DevTools\Inspect\BoxLayers;
use Drift\DevTools\Debug\FrameRecord;
use Drift\DevTools\Inspect\Hud;
use Drift\DevTools\Inspect\Label;
use Drift\DevTools\Inspect\PerfHud;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\EdgeInsets;
use Drift\Geometry\Rect;
use Drift\Geometry\Size;
use Drift\Layout\RenderBox;
use Drift\Rendering\Color;
use Drift\Rendering\DisplayList;
use Drift\Rendering\RecordingCanvas;
use Drift\Widget\Button;
use Drift\Widget\Column;
use Drift\Widget\Element;
use Drift\Widget\Text;
use Drift\Widget\Widget;

/**
 * 真机检查器叠加：四层数值必须与几何记录逐值相同，且"没东西可画"要如实上报。
 *
 * | 方法 | 咬住什么 |
 * |---|---|
 * | `testBoxLayersAgreeWithGeometryRecord` | `BoxLayers` 自己算错一层（含 content 原点） |
 * | `testBoxModelNeedsASelection` | "开着但没选中"时假装画了 / 选中了却不画 |
 * | `testHudAgreesWithStatsAndBoxModel` | HUD 的帧号/耗时/重画数另算一遍，或几何对不上 |
 * | `testHudNeedsASelection` | 没选中也给选中摘要 / 没选中仍上屏 |
 * | `testHudDrawsWhenSelected` | HUD 开着但闭包没接上（像素不变） |
 * | `testAllLayersOffDrawsNothing` | 全关时仍在画（叠加层关不掉） |
 *
 * ★ 第一条是**数据判据**：活树四层与 `boxModel()` 记录四层逐值比。两边若各算一套，
 *   迟早给出"叠加层说 padding 12、Web 说 padding 8"这种没人报错的错位。
 * ★ 后两条是**像素判据**：`paint()` 的返回值可以被写错（无条件 true），但屏幕不会。
 */
final class InspectorOverlayTest extends SmokeTestCase
{
    private const W = 300;

    private const H = 200;

    public function testBoxLayersAgreeWithGeometryRecord(): void
    {
        [$app, $session] = $this->open();
        try {
            $node = $this->targetNode($app);
            check('找得到 Column 节点', $node > 0, 'node=' . $node);
            if ($node <= 0) {
                return;
            }

            $model = $session->query('boxModel', ['node' => $node]);
            check('盒模型查得到', ($model['found'] ?? false) === true, \json_encode($model));

            $element = Element::findInRoots($app->treeRoots(), $node, fn(Element $e): bool => $e->debugId === $node);
            $box = $element?->effectiveBox();
            check('活树里找得到这个盒', $box !== null);
            if ($box === null) {
                return;
            }

            $layers = BoxLayers::of($box);
            check('活树的盒有尺寸', $layers !== null);
            if ($layers === null) {
                return;
            }

            check('margin 逐值相同', $layers['margin'] == $model['margin'], \json_encode([$layers['margin'], $model['margin']]));
            check('padding 逐值相同', $layers['padding'] == $model['padding'], \json_encode([$layers['padding'], $model['padding']]));
            check('border 宽度相同', $layers['borderWidth'] == $model['border']['width'], \json_encode([$layers['borderWidth'], $model['border']]));
            check('border box 尺寸相同', [$layers['border']['w'], $layers['border']['h']] == [$model['size']['w'], $model['size']['h']], \json_encode([$layers['border'], $model['size']]));

            // content 原点 = 绝对原点 + padding：本项目的 border 是描边，**不占**布局
            // 空间，所以这里不能再减 borderWidth。减了就是"叠加层的 content 框比
            // 文字实际的起点偏内半个边框"——一个像素级的、只有量过才知道的错。
            [$ax, $ay] = RenderBox::absoluteOrigin($box);
            check(
                'content 原点 = 绝对原点 + padding',
                $layers['content']['x'] == $ax + $layers['padding']['l']
                    && $layers['content']['y'] == $ay + $layers['padding']['t'],
                \json_encode([$layers['content'], $ax, $ay, $layers['padding']]),
            );
        } finally {
            $session->close();
        }
    }

    public function testBoxModelNeedsASelection(): void
    {
        [$app, $session, $probe] = $this->open();
        try {
            $before = $this->pixels($probe);

            $answer = $session->inspect(['box-model']);
            check('回执报出生效的层', ($answer['layers'] ?? []) === ['box-model'], \json_encode($answer));
            check('还没画过时 drawnFrame 是 null', ($answer['drawnFrame'] ?? null) === null, \json_encode($answer));

            $session->pump(16.0);
            check(
                '没选中时不上屏',
                $this->pixels($probe) === $before,
                '变了 —— 没选中也在画（画的谁的盒？）',
            );

            $node = $this->targetNode($app);
            $session->highlight($node);
            $session->pump(48.0);

            check(
                '选中之后盒模型上了屏',
                $this->pixels($probe) !== $before,
                '像素没变 —— 选中了也不画',
            );
        } finally {
            $session->close();
        }
    }

    public function testHudAgreesWithStatsAndBoxModel(): void
    {
        [$app, $session] = $this->open();
        try {
            $node = $this->targetNode($app);
            check('找得到 Column 节点', $node > 0, 'node=' . $node);
            if ($node <= 0) {
                return;
            }

            // 几何记录只留"有变化"的帧：pump 之后的最新帧可能没有这个节点的记录。
            // 先取有记录的那一帧，再取 HUD —— 布局没变，两边该逐值相同。
            $model = $session->query('boxModel', ['node' => $node]);
            check('盒模型查得到', ($model['found'] ?? false) === true, \json_encode($model));

            $session->highlight($node);
            $session->inspect(['hud']);
            $session->pump(16.0);

            $hud = $session->inspect(['hud'])['hud'] ?? [];
            check('HUD 认得出选中类型', ($hud['type'] ?? null) === 'Column', \json_encode($hud));

            $stats = $session->query('stats');
            check(
                '耗时与 stats 同源',
                ($hud['costMs'] ?? null) == ($stats['lastCostMs'] ?? null),
                \json_encode([$hud['costMs'] ?? null, $stats['lastCostMs'] ?? null]),
            );
            check(
                '重画数与 stats 同源',
                ($hud['rebuilt'] ?? null) === ($stats['lastRebuilt'] ?? null),
                \json_encode([$hud['rebuilt'] ?? null, $stats['lastRebuilt'] ?? null]),
            );

            // 帧号必须也是**上一完成帧**：HUD 画在帧中间，拿正在录的号会与耗时差一帧。
            $frames = $session->query('frames', ['limit' => 1])['frames'] ?? [];
            $latest = $frames === [] ? 0 : (int) $frames[0]['id'];
            check('帧号取上一完成帧', ($hud['frame'] ?? -1) === $latest, \json_encode([$hud['frame'] ?? null, $latest]));

            check(
                '尺寸与几何记录相同',
                [$hud['width'] ?? null, $hud['height'] ?? null] == [$model['size']['w'], $model['size']['h']],
                \json_encode([$hud['width'] ?? null, $hud['height'] ?? null, $model['size']]),
            );
            check('padding 与几何记录相同', ($hud['padding'] ?? null) == $model['padding'], \json_encode([$hud['padding'] ?? null, $model['padding']]));
            check('border 与几何记录相同', ($hud['border'] ?? null) == $model['border']['width'], \json_encode([$hud['border'] ?? null, $model['border']]));
            check('margin 与几何记录相同', ($hud['margin'] ?? null) == $model['margin'], \json_encode([$hud['margin'] ?? null, $model['margin']]));

            // 段名取自渲染段（stageNs），不是壳的执行段（stages）：后者只有 pump*。
            $stage = (string) ($hud['stage'] ?? '');
            check('段来自渲染段而非 pump 噪声', !\str_contains($stage, 'pump'), $stage);
            if ($stage !== '') {
                check('渲染段带人话标签', \str_contains($stage, '布局') || \str_contains($stage, '绘制') || \str_contains($stage, '整理'), $stage);
                check('段耗时带 ms 单位', \str_contains($stage, 'ms'), $stage);
            }
            check(
                '面包屑与会话路径一致',
                ($hud['path'] ?? null) === $session->query('highlight')['path'],
                \json_encode([$hud['path'] ?? null, $session->query('highlight')['path']]),
            );
        } finally {
            $session->close();
        }
    }

    public function testHudNeedsASelection(): void
    {
        [, $session, $probe] = $this->open();
        try {
            $before = $this->pixels($probe);

            $answer = $session->inspect(['hud']);
            check('回执报出生效的层', ($answer['layers'] ?? []) === ['hud'], \json_encode($answer));
            $hud = $answer['hud'] ?? [];
            check(
                '没选中时没有选中摘要',
                \array_key_exists('type', $hud) && $hud['type'] === null,
                \json_encode($hud),
            );

            $session->pump(16.0);
            check(
                '没选中时不上屏',
                $this->pixels($probe) === $before,
                '变了 —— 没选中也在画 HUD（摘要从哪来的？）',
            );
        } finally {
            $session->close();
        }
    }

    public function testHudDrawsWhenSelected(): void
    {
        [$app, $session, $probe] = $this->open();
        try {
            $baseline = $this->pixels($probe);
            $baselineOps = $probe->list()->count();

            $node = $this->targetNode($app);
            check('找得到 Column 节点', $node > 0, 'node=' . $node);
            if ($node <= 0) {
                return;
            }

            $session->highlight($node);
            $session->inspect(['hud']);
            $session->pump(32.0);

            check('HUD 上了屏', $this->pixels($probe) !== $baseline, '像素没变 —— 开了 hud 也不画');
            check(
                'HUD 真的多画了命令',
                $probe->list()->count() > $baselineOps,
                'ops=' . $probe->list()->count() . ' baseline=' . $baselineOps,
            );
            $drawn = $session->query('state')['inspectorDrawn'] ?? null;
            check('上屏帧记账前进了', $drawn !== null && (int) $drawn > 0, \json_encode($drawn));
        } finally {
            $session->close();
        }
    }

    public function testHudMarksPickMode(): void
    {
        [$app, $session] = $this->open();
        try {
            $node = $this->targetNode($app);
            check('找得到 Column 节点', $node > 0, 'node=' . $node);
            if ($node <= 0) {
                return;
            }

            $session->highlight($node);
            $session->inspect(['hud']);
            $before = $session->inspect(['hud'])['hud'] ?? [];
            check('默认不在拾取模式', ($before['picking'] ?? true) === false, \json_encode($before));

            $app->setDebugPickArmed(true);
            $session->pump(16.0);
            $after = $session->inspect(['hud'])['hud'] ?? [];
            check('宿主编排后 HUD 回执报拾取中', ($after['picking'] ?? false) === true, \json_encode($after));

            $app->setDebugPickArmed(false);
            $off = $session->inspect(['hud'])['hud'] ?? [];
            check('关掉后不再报拾取中', ($off['picking'] ?? true) === false, \json_encode($off));
        } finally {
            $session->close();
        }
    }

    public function testHudLinesOmitZeroValues(): void
    {
        [$app, $session] = $this->open();
        try {
            $node = $this->targetNode($app);
            check('找得到 Column 节点', $node > 0, 'node=' . $node);
            if ($node <= 0) {
                return;
            }

            $session->highlight($node);
            $session->inspect(['hud']);
            $session->pump(16.0);
            $hud = $session->inspect(['hud'])['hud'] ?? [];
            $text = \implode("\n", Hud::lines($hud));

            check('标题带节点号与类型', \str_contains($text, '#' . $node) && \str_contains($text, 'Column'), $text);
            check('有 border 就只说 border', \str_contains($text, '边框 3'), $text);
            check(
                '0 值不占位',
                !\str_contains($text, 'margin 0') && !\str_contains($text, 'padding 0'),
                $text,
            );
            check('约束翻成人话', \str_contains($text, '锁定') || \str_contains($text, '最多') || \str_contains($text, '内容决定'), $text);
            check('尺寸带单位与屏幕参照', \str_contains($text, 'px · 屏幕('), $text);
            check('帧耗时带 60fps 预算', \str_contains($text, '60fps 预算'), $text);
            check('渲染段优先，pump 噪声不上屏', !\str_contains($text, 'pumpIo') && !\str_contains($text, 'pumpTasks'), $text);
            check('间距翻成人话', \str_contains($text, '边框') || \str_contains($text, '无间距'), $text);
        } finally {
            $session->close();
        }
    }

    public function testStageTextReadsRenderStagesNotPumpNoise(): void
    {
        // pump 段给大值、渲染段给小值：旧口径（遍历 stages 取前三个）会显示 pump，
        // 新口径只认渲染段。这是能咬红的判据 —— 夹具真实帧的 pump 都低于阈值，
        // 只靠 inspect 回执无法区分"取对了"和"恰好没有 pump"。
        $frame = new FrameRecord(
            7,
            112.0,
            9.0,
            [],
            [],
            ['pumpIo', 'pumpTasks', 'pumpTimers', 'layout', 'paint', 'present'],
            [
                'pumpIo' => 6_000_000,
                'pumpTasks' => 2_000_000,
                'pumpTimers' => 1_000_000,
                'layout' => 1_200_000,
                'paint' => 800_000,
                'present' => 300_000,
                'settle' => 40_000,   // 0.04ms，低于阈值，不该出现
            ],
            false,
            false,
        );
        $text = (string) Hud::stageText($frame);

        check('布局、绘制与呈现在屏上', \str_contains($text, '布局 1.2ms') && \str_contains($text, '绘制 0.8ms') && \str_contains($text, '呈现 0.3ms'), $text);
        check('pump 段即使很大也不上屏', !\str_contains($text, 'pump'), $text);
        check('低于 0.05ms 的段不占位', !\str_contains($text, '整理'), $text);
        check('段名翻成人话', !\str_contains($text, 'layout') && !\str_contains($text, 'paint') && !\str_contains($text, 'present'), $text);
    }

    public function testHudLinesExplainInvisible(): void
    {
        $lines = Hud::lines([
            'type' => 'Text',
            'node' => 7,
            'width' => null,
            'height' => null,
            'x' => null,
            'y' => null,
            'frame' => 1,
            'costMs' => 0.0,
            'rebuiltNode' => false,
            'stage' => null,
            'parentNode' => null,
            'constraint' => null,
            'padding' => null,
            'border' => null,
            'margin' => null,
            'picking' => false,
            'visibility' => 'no box',
        ]);
        $text = \implode("\n", $lines);

        check('没有盒时仍报身份', \str_contains($text, 'Text #7'), $text);
        check('说清为什么看不见', \str_contains($text, '⚠ no box'), $text);
        check('没有盒时不编尺寸', !\str_contains($text, '×'), $text);
    }

    /**
     * 尺寸读数：只标选中的那一个，且只在几何稳定的帧标。
     *
     * ★ 为什么"稳定帧"是一条判据：拖窗口时每帧尺寸都变，而标签文本是度量缓存的
     *   键 —— 每帧标新尺寸等于每帧往一个无上限的缓存里灌条目。不钉这一条，
     *   将来有人把 `$annotate` 写成恒真，功能看起来更好，代价要跑十分钟才看得见。
     */
    public function testLabelsOnlyOnSelectedBoxAndOnlyWhenStable(): void
    {
        [$app, $session] = $this->open();
        try {
            $node = $this->targetNode($app);
            check('找得到 Column 节点', $node > 0, 'node=' . $node);
            if ($node <= 0) {
                return;
            }

            $session->inspect(['bounds']);
            $session->highlight($node);

            // 第一帧：没有历史签名，视为稳定 —— 静态页只有一帧，不许它永远标不出来。
            $session->pump(16.0);
            $first = $session->inspect(['bounds'])['labels'] ?? [];
            check('第一帧就标上（静态页只有一帧）', \count($first) === 1, \json_encode($first));
            check('标的是选中的那个节点', ($first[0]['node'] ?? -1) === $node, \json_encode($first));

            $element = Element::findInRoots($app->treeRoots(), $node, fn(Element $e): bool => $e->debugId === $node);
            $layers = $element?->effectiveBox() === null ? null : BoxLayers::of($element->effectiveBox());
            check('活树里量得到这个盒', $layers !== null);
            if ($layers === null) {
                return;
            }
            // 与几何记录（不是查询回执）逐值比：回执取的是"最后一帧有记录的帧"，
            // 而标签标的是此刻的盒 —— 拿回执比会撞上"这一帧没记录"的 0×0。
            $expect = Label::size((float) $layers['border']['w'], (float) $layers['border']['h']);
            check('文案与几何逐值相同', ($first[0]['text'] ?? '') === $expect, \json_encode([$first[0]['text'] ?? null, $expect]));

            // 尺寸不变的下一帧：仍然标，且只有一条（没有"每个框都标"）。
            $session->pump(16.0);
            $again = $session->inspect(['bounds'])['labels'] ?? [];
            check('静止帧继续标', \count($again) === 1, \json_encode($again));
            check('不重复标祖先', ($again[0]['node'] ?? -1) === $node, \json_encode($again));
        } finally {
            $session->close();
        }
    }

    /**
     * 只标选中的那一个，不标它的祖先。
     *
     * 夹具里 Column 是根（链长 1），拿它测"只标一个"与"标整条链"结果相同 ——
     * 那是一条恒绿的判据。所以这里选 Button（它在 Column 里，链长 2）。
     */
    public function testLabelsSkipAncestors(): void
    {
        [$app, $session] = $this->open();
        try {
            $node = $this->nestedNode($app);
            check('找得到 Button 节点', $node > 0, 'node=' . $node);
            if ($node <= 0) {
                return;
            }

            $session->inspect(['bounds']);
            $session->highlight($node);
            $session->pump(16.0);

            $labels = $session->inspect(['bounds'])['labels'] ?? [];
            check('只标一个（链上祖先不标）', \count($labels) === 1, \json_encode($labels));
            check('标的是选中的那个', ($labels[0]['node'] ?? -1) === $node, \json_encode($labels));
            // 链长 ≥ 2 才算真的验过：否则"只标一个"是链短的结果，不是判断的结果。
            $element = Element::findInRoots($app->treeRoots(), $node, fn(Element $e): bool => $e->debugId === $node);
            $depth = 0;
            for ($cursor = $element?->parent(); $cursor !== null; $cursor = $cursor->parent()) {
                ++$depth;
            }
            check('这个节点确实有祖先（夹具有效）', $depth >= 1, 'depth=' . $depth);
        } finally {
            $session->close();
        }
    }

    /**
     * 标签缓存的定界：文本种类再多，缓存也不许超过上限。     *
     * 这是"用了没定界"那条纪律的落点。度量器自己的缓存没有上限、也不在接口上
     * 可清，所以叠加层标文字这条路径必须有闸 —— 一条永真的判据抓不住这个，
     * 只有"灌满再看条目数"能抓住。
     */
    public function testLabelCacheIsBounded(): void
    {
        [$app, $session] = $this->open();
        try {
            $label = new Label();
            $canvas = new RecordingCanvas(new DisplayList());
            $theme = $app->theme();
            $metrics = $app->metrics();

            for ($i = 0; $i < 400; ++$i) {
                $label->paint($canvas, new Rect(10.0, 40.0, 100.0, 30.0), 'v' . $i, $theme, $metrics);
            }

            check('缓存条目有上限', $label->cachedCount() <= 128, 'cachedCount=' . $label->cachedCount());
            check('没有退化成"永不缓存"', $label->cachedCount() > 0);
        } finally {
            $session->close();
        }
    }

    public function testPerfLayerDrawsWithoutSelectionAndAgreesWithRecorderAndDamage(): void
    {
        [$app, $session, $probe] = $this->open();
        try {
            $baseline = $this->pixels($probe);
            $baselineOps = $probe->list()->count();

            $answer = $session->inspect(['perf']);
            check('perf 层不依赖选中即可生效', ($answer['layers'] ?? []) === ['perf'], \json_encode($answer['layers'] ?? null));
            $perf = $answer['perf'] ?? [];
            check(
                'perf 回执带帧窗口与 60fps 预算',
                \is_array($perf) && \array_key_exists('frame', $perf)
                    && \array_key_exists('window', $perf)
                    && ($perf['budgetMs'] ?? null) == Application::BUDGET_MS,
                \json_encode($perf),
            );

            $session->pump(32.0);
            check('perf 层无选中也上屏', $this->pixels($probe) !== $baseline, '像素没变 —— perf 需要选中才能画？');
            check(
                'perf 层真的多画了命令',
                $probe->list()->count() > $baselineOps,
                'ops=' . $probe->list()->count() . ' baseline=' . $baselineOps,
            );
            $state = $session->query('state');
            check('state 镜像 perf 层', ($state['inspector'] ?? []) === ['perf'], \json_encode($state['inspector'] ?? null));
            $drawn = $state['inspectorDrawn'] ?? null;
            check('perf 层上屏帧前进了', $drawn !== null && (int) $drawn > 0, \json_encode($drawn));

            $perf = $session->inspect(['perf'])['perf'] ?? [];
            $page = $session->query('frames', ['limit' => 60]);
            $frames = \is_array($page['frames'] ?? null) ? $page['frames'] : [];
            $expectedAvg = 0.0;
            $expectedWorst = 0.0;
            $expectedOver = 0;
            foreach ($frames as $frame) {
                $cost = (float) ($frame['cost'] ?? 0.0);
                $expectedAvg += $cost;
                $expectedWorst = \max($expectedWorst, $cost);
                if ($cost > Application::BUDGET_MS) {
                    ++$expectedOver;
                }
            }
            $expectedAvg = $frames === [] ? 0.0 : $expectedAvg / \count($frames);
            $latestId = $frames === [] ? -2 : (int) ($frames[\count($frames) - 1]['id'] ?? -2);
            check(
                'perf 帧号取上一完成帧',
                ($perf['frame'] ?? -1) === $latestId,
                \json_encode([$perf['frame'] ?? null, $latestId]),
            );
            check(
                'perf 平均耗时与 frames 同源',
                \abs((float) ($perf['avgMs'] ?? -1.0) - $expectedAvg) < 0.01,
                \json_encode([$perf['avgMs'] ?? null, $expectedAvg]),
            );
            check(
                'perf 最差耗时与 frames 同源',
                \abs((float) ($perf['worstMs'] ?? -1.0) - $expectedWorst) < 0.001,
                \json_encode([$perf['worstMs'] ?? null, $expectedWorst]),
            );
            check(
                'perf 超预算帧数与 frames 同源',
                ($perf['overBudget'] ?? -1) === $expectedOver,
                \json_encode([$perf['overBudget'] ?? null, $expectedOver]),
            );

            $region = $app->pipeline()->lastPaintRegion();
            $damage = $perf['damage'] ?? null;
            check(
                'perf 损伤区与 Pipeline 同源',
                $region !== null && \is_array($damage)
                    && ($damage['full'] ?? null) === $region->isFull()
                    && \count($damage['rects'] ?? []) === \count($region->rects),
                \json_encode([$damage, $region?->isFull(), $region === null ? null : \count($region->rects)]),
            );

            $fullReason = $perf['fullReason'] ?? null;
            check(
                'perf 整帧原因与 Pipeline 同源（SurfaceProbe 不支持损伤 ⇒ no-damage-support）',
                $fullReason === $app->pipeline()->lastPaintFullReason()
                    && $fullReason === Pipeline::FULL_UNSUPPORTED,
                \json_encode([$fullReason, $app->pipeline()->lastPaintFullReason()]),
            );

            $session->inspect([]);
            $session->pump(32.0);
            check('perf 关层后像素回到基线', $this->pixels($probe) === $baseline, 'perf 关不掉');
        } finally {
            $session->close();
        }
    }

    public function testPerfBudgetFollowsActualFrameBudget(): void
    {
        [$app, $session] = $this->open();
        try {
            // 非 60Hz 的预算：远小于固定的 16.7ms，用来区分「读实际预算」与「写死 16.7」
            $app->setFrameBudgetMs(0.001);
            $session->pump(32.0);

            $perf = $session->inspect(['perf'])['perf'] ?? [];
            check(
                'perf 回执的预算取实际帧预算（不是写死的 16.7ms）',
                ($perf['budgetMs'] ?? null) == 0.001,
                \json_encode($perf['budgetMs'] ?? null),
            );

            $page = $session->query('frames', ['limit' => 60]);
            $frames = \is_array($page['frames'] ?? null) ? $page['frames'] : [];
            $expectedOver = 0;
            foreach ($frames as $frame) {
                if ((float) ($frame['cost'] ?? 0.0) > 0.001) {
                    ++$expectedOver;
                }
            }
            check(
                'perf 超预算帧数按实际预算算（不是按 16.7ms）',
                ($perf['overBudget'] ?? -1) === $expectedOver,
                \json_encode([$perf['overBudget'] ?? null, $expectedOver]),
            );
        } finally {
            $session->close();
        }
    }

    public function testRepaintLayerDrawsRainbowAndReportsFacts(): void
    {
        [, $session, $probe] = $this->open(new RepaintFixtureApplication());
        try {
            $baseline = $this->pixels($probe);
            $baselineOps = $probe->list()->count();

            $answer = $session->inspect(['repaint']);
            check('repaint 层不依赖选中', ($answer['layers'] ?? []) === ['repaint'], \json_encode($answer['layers'] ?? null));

            $session->pump(32.0);
            $repaint = $session->inspect(['repaint'])['repaint'] ?? [];
            check(
                'repaint 层上了屏',
                $this->pixels($probe) !== $baseline && $probe->list()->count() > $baselineOps,
                '像素没变 —— 彩虹层没画出来',
            );
            check(
                'repaint 统计含盒与重绘边界',
                ($repaint['boxes'] ?? 0) > 0 && ($repaint['boundaries'] ?? 0) > 0,
                \json_encode($repaint),
            );

            $session->inspect([]);
            $session->pump(32.0);
            check('repaint 关层后像素回到基线', $this->pixels($probe) === $baseline, 'repaint 关不掉');
        } finally {
            $session->close();
        }
    }

    public function testPerfLinesDescribeBudgetRebuildAndDamage(): void
    {
        $full = PerfHud::lines([
            'frame' => 9,
            'window' => 12,
            'avgMs' => 2.5,
            'worstMs' => 18.0,
            'worstFrame' => 7,
            'overBudget' => 1,
            'budgetMs' => Application::BUDGET_MS,
            'rebuilt' => 3,
            'stage' => '布局 1.2ms',
            'damage' => ['full' => true, 'rects' => []],
            'fullReason' => Pipeline::FULL_BACKDROP_BLUR,
        ]);
        $text = \implode("\n", $full);
        check('perf 行带平均/最差/最差帧', \str_contains($text, '均 2.5ms') && \str_contains($text, '最差 18ms (#7)'), $text);
        check('perf 行带预算口径', \str_contains($text, '预算 16.7ms'), $text);
        $custom = \implode("\n", PerfHud::lines([
            'frame' => 11,
            'window' => 12,
            'avgMs' => 5.0,
            'worstMs' => 9.0,
            'worstFrame' => 11,
            'overBudget' => 0,
            'budgetMs' => 8.3,
            'rebuilt' => 0,
            'stage' => null,
            'damage' => ['full' => true, 'rects' => []],
        ]));
        check('perf 行显示调用方给的实际预算', \str_contains($custom, '预算 8.3ms'), $custom);
        check('perf 行带超预算/重建/阶段', \str_contains($text, '超预算 1 帧') && \str_contains($text, '重建 3') && \str_contains($text, '布局 1.2ms'), $text);
        check('整屏损伤直说', \str_contains($text, '损伤：整屏'), $text);
        check('整屏损伤带原因人话', \str_contains($text, '损伤：整屏（背景模糊）'), $text);

        $partial = \implode("\n", PerfHud::lines([
            'frame' => 10,
            'window' => 12,
            'avgMs' => 1.0,
            'worstMs' => 2.0,
            'worstFrame' => 10,
            'overBudget' => 0,
            'budgetMs' => Application::BUDGET_MS,
            'rebuilt' => 0,
            'stage' => null,
            'damage' => ['full' => false, 'rects' => [
                ['x' => 0.0, 'y' => 0.0, 'w' => 120.0, 'h' => 40.0],
                ['x' => 10.0, 'y' => 10.0, 'w' => 20.0, 'h' => 10.0],
            ]],
            'fullReason' => Pipeline::FULL_FIRST,
        ]));
        check('局部损伤报块数与最大矩形', \str_contains($partial, '损伤：2 块 · 最大 120×40'), $partial);
        check('局部帧即便给了原因也不显示', !\str_contains($partial, '首帧'), $partial);
        check('无超预算直说预算内', \str_contains($partial, '全部在预算内'), $partial);

        $unknown = \implode("\n", PerfHud::lines([
            'frame' => 12,
            'window' => 12,
            'avgMs' => 1.0,
            'worstMs' => 1.0,
            'worstFrame' => 12,
            'overBudget' => 0,
            'budgetMs' => Application::BUDGET_MS,
            'rebuilt' => 0,
            'stage' => null,
            'damage' => ['full' => true, 'rects' => []],
            'fullReason' => 'experimental-reason',
        ]));
        check('未知整帧原因原样显示（不吞）', \str_contains($unknown, '损伤：整屏（experimental-reason）'), $unknown);

        check(
            '无帧时也给说明行',
            PerfHud::lines(['window' => 0]) === ['性能 · 暂无帧（跑一帧后出现）'],
            \json_encode(PerfHud::lines(['window' => 0])),
        );
        $this->flushChecks();
    }

    public function testAllLayersOffDrawsNothing(): void
    {
        [$app, $session, $probe] = $this->open();
        try {
            $baseline = $this->pixels($probe);
            $baselineOps = $probe->list()->count();

            $node = $this->targetNode($app);
            $session->inspect(['bounds', 'box-model']);
            $session->highlight($node);
            $session->pump(16.0);
            $withOverlay = $this->pixels($probe);
            $overlayOps = $probe->list()->count();

            check('叠加打开了（对照）', $withOverlay !== $baseline, '叠加层压根没画出东西');
            check('叠加层真的多画了命令', $overlayOps > $baselineOps, "ops={$overlayOps} baseline={$baselineOps}");
            check('两层都开着', $session->query('state')['inspector'] === ['bounds', 'box-model'], \json_encode($session->query('state')['inspector'] ?? null));

            $session->inspect([]);
            $session->highlight(0);
            $closed = $session->inspect([]);
            $session->pump(32.0);
            $after = $session->inspect([]);

            check('全关的回执是空层', $closed['layers'] === []);
            check(
                '全关后像素回到基线',
                $this->pixels($probe) === $baseline,
                '没回到基线 —— 有一层关不掉',
            );
            // 全关之后**一帧都不该再记"上屏"**：`paint()` 说"我没画"，录制器就不该
            // 把这一帧记成 inspect 层的成功。这条比像素硬 —— 全透明的叠加在像素上
            // 看不出来，但"报了一次上屏"一定记在账上。
            check(
                '全关后不再报新的上屏帧',
                ($after['drawnFrame'] ?? null) === ($closed['drawnFrame'] ?? null),
                '上屏帧从 ' . \json_encode($closed['drawnFrame'] ?? null) . ' 前进到 ' . \json_encode($after['drawnFrame'] ?? null) . '：全关还在画',
            );
        } finally {
            $session->close();
        }
    }

    /** @return array{0: Application, 1: DebugSession, 2: SurfaceProbe} */
    private function open(?Application $app = null): array
    {
        $constraints = BoxConstraints::tight(new Size((float) self::W, (float) self::H));
        $app ??= new InspectorFixtureApplication();
        $probe = new SurfaceProbe();
        $probe->resize(self::W, self::H, 1.0);
        $app->attach($probe, $constraints);
        $session = DebugSession::open($app, $constraints);

        // 走一帧让录制器给活树发号：`attach()` 的首帧发生在装录制器之前，
        // 那一帧的节点 `debugId` 还是 0（"号"是录制器发的，不是 Element 自带的）。
        $session->pump(0.0);

        return [$app, $session, $probe];
    }

    private function pixels(SurfaceProbe $probe): string
    {
        return \hash('sha256', (string) $probe->raster()?->toRgba());
    }

    private function targetNode(Application $app): int
    {
        $found = 0;
        $walk = function (Element $element) use (&$walk, &$found): void {
            if ($found > 0) {
                return;
            }
            if ($element->widget() instanceof Column) {
                $found = $element->debugId;
                return;
            }
            $element->visitChildren($walk);
        };

        $root = $app->root();
        if ($root !== null) {
            $walk($root);
        }

        return $found;
    }

    /** 有祖先的那个节点（Button 在 Column 里）：链长 ≥ 2，"只标选中"才区分得出来。 */
    private function nestedNode(Application $app): int
    {
        $found = 0;
        $walk = function (Element $element) use (&$walk, &$found): void {
            if ($found > 0) {
                return;
            }
            if ($element->widget() instanceof Button) {
                $found = $element->debugId;
                return;
            }
            $element->visitChildren($walk);
        };

        $root = $app->root();
        if ($root !== null) {
            $walk($root);
        }

        return $found;
    }
}

/** @internal 判据夹具：一个 padding 与 border 都可量的盒子 */
final class InspectorFixtureApplication extends Application
{
    public function buildRoot(): Widget
    {
        // 边框放在 `Column` 上而不是按钮上：自绘 chrome 的控件（Button）的盒样式
        // 由 `RenderButton` 自己画，`Element::syncBox()` 不往盒上落 ⇒ 盒的
        // `boxStyle` 是 null，那上面量 border 永远是 0，判据恒绿。
        return Column::make()
            ->border(Color::fromRgb(0x30, 0x30, 0x30), 3.0)
            ->padding(EdgeInsets::all(20.0))
            ->children([
                Button::make('box'),
            ]);
    }
}

/** @internal 判据夹具：带一个真实 `RepaintBoundary`，供彩虹层统计边界数 */
final class RepaintFixtureApplication extends Application
{
    public function buildRoot(): Widget
    {
        return Column::make()
            ->repaintBoundary()
            ->padding(EdgeInsets::all(8.0))
            ->children([
                Text::make('rainbow'),
                Button::make('ok'),
            ]);
    }
}
