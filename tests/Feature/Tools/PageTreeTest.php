<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Tools;

use Drift\Dev\Golden\PageTree;
use Drift\Dev\Smoke\Frame\RecordingSurface;
use Drift\Text\DeterministicFontManager;
use Drift\Text\DeterministicMetricsProvider;
use Drift\Text\DeterministicShaper;
use Drift\Theme\ThemeData;
use Drift\Widget\BuildContext;
use Drift\Widget\Element;
use Drift\Widget\Padding;
use Drift\Widget\SizedBox;
use PHPUnit\Framework\TestCase;

/**
 * golden 的元素树投影：**跑真帧、绝对矩形、结构路径**。
 *
 * ★ 为什么值得测：这份数据是失败归因与 HTML 报告树的唯一来源，而它的前身
 *   （`tools/Inspect/Snapshot`）477 行里有 350 行没有任何消费者 —— 没有测试钉住
 *   契约，腐坏不会被发现，只会被下一个读它的人当成"一直是这样"。
 */
final class PageTreeTest extends TestCase
{
    public function testFlattenUsesStructuralPathsAndDocumentOrder(): void
    {
        $tree = PageTree::flatten($this->mountNested());

        self::assertSame(['0', '0.0', '0.0.0'], array_column($tree, 'p'));
        self::assertSame([0, 1, 2], array_column($tree, 'd'));
        self::assertSame(['Padding', 'Padding', 'SizedBox'], array_column($tree, 'w'));
    }

    public function testRectsAreAbsoluteNotParentRelative(): void
    {
        $leaf = PageTree::flatten($this->mountNested())[2];

        // 两层内距 10 + 5 ⇒ 绝对原点 (15,15)；只看自己那层的偏移会得到 (5,5)。
        self::assertSame(15.0, $leaf['r'][0]);
        self::assertSame(15.0, $leaf['r'][1]);
    }

    public function testMountRunsTheRealPipeline(): void
    {
        $root = PageTree::flatten($this->mountNested())[0];

        // 只 `createElement()` 不跑帧 ⇒ 尺寸是 0、盒类是空串。这两条一起判"真跑了"。
        self::assertSame([0.0, 0.0, 200.0, 100.0], $root['r']);
        self::assertSame('RenderProxy', $root['b']);
    }

    private function mountNested(): Element
    {
        $page = Padding::make(
            Padding::make(SizedBox::make())->all(5.0),
        )->all(10.0);

        $context = new BuildContext(
            200.0,
            100.0,
            ThemeData::light(),
            new DeterministicMetricsProvider(
                DeterministicFontManager::standard()->collection(),
                new DeterministicShaper(),
            ),
        );

        return PageTree::mount($page, $context, 200, 100, new RecordingSurface());
    }
}
