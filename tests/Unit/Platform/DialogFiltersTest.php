<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Platform;

use Drift\Platform\DialogFilters;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * 三端共用的筛选表 / 路径串形态。
 *
 * ★ Win32 的双 NUL、X11 的 `--file-filter=`、macOS 的 `allowedFileTypes` 都从这份
 *   中间形态再翻译，所以形状一旦漂了会三端一起错。
 */
final class DialogFiltersTest extends TestCase
{
    #[Test]
    public function testFormatParseRoundTripAndDefault(): void
    {
        $text = DialogFilters::format([
            ['文本文件 (*.txt)', '*.txt'],
            ['图片', '*.png;*.jpg'],
            ['缺项'],
            ['', '*.md'],
        ]);

        self::assertSame("文本文件 (*.txt)\t*.txt\n图片\t*.png;*.jpg", $text);
        self::assertSame(
            [['文本文件 (*.txt)', '*.txt'], ['图片', '*.png;*.jpg']],
            DialogFilters::parse($text),
        );

        self::assertSame("所有文件 (*.*)\t*.*", DialogFilters::format([]));
        self::assertSame([], DialogFilters::parse(''), '空串解析为空表');
        self::assertSame([], DialogFilters::parse("无制表符行\n\t\n只有标签\t"), '残行跳过');
    }

    #[Test]
    public function testExtensionsLowercaseDedupeAndWildcard(): void
    {
        self::assertSame(
            ['txt', 'png', 'jpg'],
            DialogFilters::extensions(DialogFilters::format([
                ['文本', '*.TXT'],
                ['图片', '*.png;*.jpg'],
                ['重复', '*.txt'],
            ])),
        );
        self::assertSame(['md'], DialogFilters::extensions("文档\t*.md"), '无扩展名模式跳过');
        self::assertSame([], DialogFilters::extensions("所有\t*.*"), '*.* = 不限制');
        self::assertSame([], DialogFilters::extensions("所有\t*"), '* = 不限制');
        self::assertSame([], DialogFilters::extensions(''), '空文本 = 不限制');
    }

    #[Test]
    public function testSplitPathListTrimsCrAndSkipsEmpty(): void
    {
        self::assertSame([], DialogFilters::splitPathList(''));
        self::assertSame([], DialogFilters::splitPathList("\n\n"));
        self::assertSame(
            ['/tmp/a.txt', '/tmp/b c.txt'],
            DialogFilters::splitPathList("/tmp/a.txt\r\n/tmp/b c.txt\n"),
        );
    }
}
