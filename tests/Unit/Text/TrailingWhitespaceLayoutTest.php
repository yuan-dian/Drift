<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Text;

use Drift\App\Application;
use Drift\Text\TextStyle;
use Drift\Widget\Column;
use PHPUnit\Framework\TestCase;

/**
 * 行尾空格的排版口径：静态文本裁掉（不影响宽度 / 对齐），编辑框保留（插入符跟手）。
 *
 * 两边走同一个 `TextMetricsProvider`，靠显式开关分流；缓存键必须含开关，
 * 否则同一串文本在标签与输入框之间串用段落几何。
 */
final class TrailingWhitespaceLayoutTest extends TestCase
{
    public function testStaticTextTrimsTrailingWhitespaceButEditingKeepsIt(): void
    {
        $app = new class extends Application {
            public function buildRoot(): Column
            {
                return Column::make();
            }
        };
        $metrics = $app->metrics();
        $style = new TextStyle();

        $plain = $metrics->layout('ab ', $style, INF);
        $editing = $metrics->layout('ab ', $style, INF, true);

        self::assertSame(16.53, \round($plain->width, 2));
        self::assertSame(\round($plain->width, 2), \round($plain->caretX(3), 2), '静态：尾空格不占几何');

        self::assertGreaterThan($plain->width, $editing->width, '编辑：尾空格有宽度');
        self::assertSame(\round($editing->width, 2), \round($editing->caretX(3), 2), '编辑：插入符被尾空格推到末尾');

        $twoSpaces = $metrics->layout('ab  ', $style, INF, true);
        self::assertGreaterThan($editing->width, $twoSpaces->width, '两个空格累加，不是只要一个');
    }

    public function testMiddleAndLeadingWhitespaceUnchanged(): void
    {
        $app = new class extends Application {
            public function buildRoot(): Column
            {
                return Column::make();
            }
        };
        $metrics = $app->metrics();
        $style = new TextStyle();

        $plain = $metrics->layout('a b', $style, INF);
        $editing = $metrics->layout('a b', $style, INF, true);

        self::assertSame(\round($plain->width, 2), \round($editing->width, 2), '词间空格两种口径一致');
    }
}
