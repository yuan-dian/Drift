<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Layout;

use Drift\Layout\ExtentIndex;
use PHPUnit\Framework\TestCase;

/**
 * `ExtentIndex` 的判据必须**独立于实现**：这里保留旧 `ExtentWindow` 的线性扫描
 * 作为参照，而不是把新索引的结果再喂给自己。否则"前缀少算一个 gap"这类错误
 * 会让两边一起错、判据照绿。
 *
 * ★ 还钉住 `TableGeometry` 的接缝：列窗口 / 列命中 / 列起点只读同一份索引。
 *   性能收益不靠"代码看起来用了索引"，靠这三种查询不再各自线性扫宽度表。
 */
final class ExtentIndexTest extends TestCase
{
    public function testVisibleMatchesTheOldLinearScan(): void
    {
        foreach (self::extentSets() as $extents) {
            foreach ([0.0, 10.0, 33.5] as $gap) {
                foreach ([0.0, 1.0, 59.9, 60.0, 70.0, 150.0, 250.0, 999.0] as $offset) {
                    foreach ([0.0, 60.0, 100.0, 320.0] as $viewport) {
                        foreach ([0.0, 50.0, 200.0] as $cache) {
                            $index = ExtentIndex::of($extents, $gap);
                            self::assertSame(
                                self::naiveVisible($extents, $gap, $offset, $viewport, $cache),
                                $index->visible($offset, $viewport, $cache),
                                \sprintf(
                                    'visible: widths=%s gap=%s offset=%s viewport=%s cache=%s',
                                    \json_encode($extents),
                                    $gap,
                                    $offset,
                                    $viewport,
                                    $cache,
                                ),
                            );
                        }
                    }
                }
            }
        }
    }

    public function testIndexAtMatchesTheOldLinearScanAndKeepsGapToTheLeft(): void
    {
        foreach (self::extentSets() as $extents) {
            foreach ([0.0, 10.0, 33.5] as $gap) {
                $index = ExtentIndex::of($extents, $gap);
                foreach ([-1.0, 0.0, 59.9, 60.0, 69.9, 70.0, 139.9, 140.0, 999.0] as $x) {
                    self::assertSame(
                        self::naiveIndexAt($extents, $gap, $x),
                        $index->indexAt($x),
                        \sprintf('indexAt: widths=%s gap=%s x=%s', \json_encode($extents), $gap, $x),
                    );
                }
            }
        }

        // 两个具体的"缝隙归左格"锚点：变异把 `>` 改成 `>=` 必须在这里红。
        $gaps = ExtentIndex::of([60.0, 60.0], 10.0);
        self::assertSame(0, $gaps->indexAt(60.0), '缝隙起点仍归左格');
        self::assertSame(1, $gaps->indexAt(70.0), '下一格起点归下一格');
        self::assertNull($gaps->indexAt(140.0), '最后一格尾部 gap 之后不属于任何格');
    }

    public function testExtentOfAndContentWidthCountOnlyInnerGaps(): void
    {
        foreach (self::extentSets() as $extents) {
            foreach ([0.0, 10.0, 33.5] as $gap) {
                $index = ExtentIndex::of($extents, $gap);
                self::assertSame(self::naiveContentWidth($extents, $gap), $index->contentWidth());

                $n = \count($extents);
                for ($first = 0; $first <= $n; $first++) {
                    for ($end = $first; $end <= $n; $end++) {
                        self::assertSame(
                            self::naiveExtentOf($extents, $first, $end, $gap),
                            $index->extentOf($first, $end),
                        );
                    }
                }
            }
        }
    }

    public function testStartAtExposesCumulativeOriginAndRejectsOutOfRange(): void
    {
        $index = ExtentIndex::of([60.0, 80.0, 40.0], 10.0);

        self::assertSame(0.0, $index->startAt(0));
        self::assertSame(70.0, $index->startAt(1));
        self::assertSame(160.0, $index->startAt(2));
        self::assertNull($index->startAt(-1));
        self::assertNull($index->startAt(3));
        self::assertSame(3, $index->count());
        self::assertSame(0, ExtentIndex::of([], 10.0)->count());
        self::assertNull(ExtentIndex::of([], 10.0)->startAt(0));
    }

    public function testTableGeometryReadsOneIndexInsteadOfRescanningWidths(): void
    {
        $path = \dirname(__DIR__, 3) . '/src/Widget/Table/TableGeometry.php';
        $src = (string) \file_get_contents($path);

        self::assertTrue(\str_contains($src, '$this->columns = ExtentIndex::of('), 'TableGeometry 建一份列索引');
        self::assertTrue(\str_contains($src, '$this->columns->visible('), '列窗口读索引');
        self::assertTrue(\str_contains($src, '$this->columns->extentOf('), '窗口长度读索引');
        self::assertTrue(
            \str_contains($src, 'return $this->columns->indexAt($contentX);'),
            '列命中读索引',
        );
        self::assertTrue(\str_contains($src, '$this->columns->startAt($col)'), '列起点读索引');
        self::assertStringNotContainsString('ExtentWindow::', $src, '不再回退到 ExtentWindow');
        self::assertStringNotContainsString(
            'for ($j = 0; $j < $col; $j++)',
            $src,
            '不再有列起点线性累加',
        );
    }

    /** @return list<list<float>> */
    private static function extentSets(): array
    {
        return [
            [],
            [0.0],
            [100.0],
            [150.0, 150.0, 150.0, 150.0],
            [60.0, 60.0],
            [0.0, 100.0, 0.0, 50.0],
            [100.0, 40.0, 250.0, 10.0, 80.0],
        ];
    }

    /**
     * 旧 `ExtentWindow::visible()` 的线性版本；作为独立参照留在判据里。
     *
     * @param list<float> $extents
     * @return array{0: int, 1: int, 2: float}
     */
    private static function naiveVisible(
        array $extents,
        float $gap,
        float $offset,
        float $viewport,
        float $cache,
    ): array {
        $n = \count($extents);
        if ($n === 0) {
            return [0, 0, 0.0];
        }

        $from = \max(0.0, $offset - $cache);
        $to = $offset + $viewport + $cache;

        $pos = 0.0;
        $first = -1;
        $leading = 0.0;
        $end = $n;
        for ($i = 0; $i < $n; $i++) {
            if ($pos >= $to) {
                $end = $i;
                break;
            }
            if ($first < 0 && $pos + $extents[$i] > $from) {
                $first = $i;
                $leading = $pos;
            }
            $pos += $extents[$i] + $gap;
        }

        if ($first < 0) {
            return [0, $n, 0.0];
        }

        return [$first, $end, $leading];
    }

    /**
     * 旧 `TableGeometry::colAt()` 的线性版本。
     *
     * @param list<float> $extents
     */
    private static function naiveIndexAt(array $extents, float $gap, float $x): ?int
    {
        $pos = 0.0;
        foreach ($extents as $index => $extent) {
            if ($x < $pos + $extent + $gap) {
                return $index;
            }
            $pos += $extent + $gap;
        }

        return null;
    }

    /** @param list<float> $extents */
    private static function naiveContentWidth(array $extents, float $gap): float
    {
        $n = \count($extents);
        if ($n === 0) {
            return 0.0;
        }

        $sum = 0.0;
        foreach ($extents as $extent) {
            $sum += $extent;
        }

        return $sum + $gap * ($n - 1);
    }

    /** @param list<float> $extents */
    private static function naiveExtentOf(array $extents, int $first, int $end, float $gap): float
    {
        $sum = 0.0;
        for ($i = $first; $i < $end; $i++) {
            $sum += $extents[$i];
        }
        $k = $end - $first;
        if ($k > 1) {
            $sum += $gap * ($k - 1);
        }

        return $sum;
    }
}
