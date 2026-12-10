<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Layout;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Layout\RenderScrollView;
use Drift\Layout\RenderTable;
use Drift\Layout\RenderTextArea;
use Drift\Layout\Traits\ScrollBarHostDefaults;

/**
 * `ScrollBarHostDefaults`：三个滚动宿主的协议实现只住一处。
 *
 * ★ 三个宿主曾各抄一遍 `setBarOpacity` / `canScrollBy` / `thumbRectInRoot`，
 *   `thumbRect` / `thumbTravel` / `paintScrollbar` 也几乎逐字 —— 漂移表现是
 *   "条画在这儿、抓不到"或"滚轮在容器边界处越层"，都不报错。
 * ★ 结构判据落在**代码**上（跳过 docblock）：注释里出现方法名不算违规。
 * ★ 反射再钉一次「真住在 trait 里」：只查"有没有同名方法"挡不住有人把实现抄回类里、
 *   又在 trait 里留个空壳。
 */
final class ScrollBarHostDefaultsTest extends SmokeTestCase
{
    /** @return array<string, class-string> 文件名 => 类 */
    private static function hosts(): array
    {
        return [
            'RenderScrollView.php' => RenderScrollView::class,
            'RenderTable.php' => RenderTable::class,
            'RenderTextArea.php' => RenderTextArea::class,
        ];
    }

    public function testThreeHostsShareTheProtocolTrait(): void
    {
        $traitFile = (new \ReflectionClass(ScrollBarHostDefaults::class))->getFileName();
        $owned = ['setBarOpacity', 'canScrollBy', 'thumbRectInRoot', 'thumbTravel', 'thumbRect', 'paintScrollbar'];
        $bad = [];
        $seen = 0;

        foreach (self::hosts() as $name => $class) {
            $path = \repoRoot() . '/src/Layout/' . $name;
            if (!\is_file($path)) {
                $bad[] = $name . '（文件不存在）';
                continue;
            }
            $seen++;

            $code = self::codeOnly((string) \file_get_contents($path));

            if (\preg_match('/^[ \t]*use[ \t]+ScrollBarHostDefaults[ \t]*;/m', $code) !== 1) {
                $bad[] = $name . '（未 use ScrollBarHostDefaults）';
            }

            foreach ($owned as $method) {
                if (\preg_match('/function[ \t]+' . $method . '\s*\(/', $code) === 1) {
                    $bad[] = $name . '（仍自持 ' . $method . '()）';
                }
            }

            // trait 不持字段：淡出透明度与条色必须留在宿主（trait 读写它们）
            foreach (['barOpacity', 'thumb'] as $field) {
                if (\preg_match('/\$' . $field . '\b/', $code) !== 1) {
                    $bad[] = $name . '（丢了 $' . $field . ' 字段：trait 读写它）';
                }
            }

            $declared = (new \ReflectionMethod($class, 'thumbRect'))->getFileName();
            if ($declared !== $traitFile) {
                $bad[] = $name . '（thumbRect 不在 trait 里：'
                    . \basename((string) $declared) . '）';
            }
        }

        check('量具自证：扫到三个宿主', $seen === 3, (string) $seen);
        \sort($bad);
        check(
            '三宿主共用 ScrollBarHostDefaults：不自持协议方法，但各自保留 $barOpacity / $thumb',
            $bad === [],
            $bad === [] ? '' : \implode(', ', $bad),
        );

        $this->flushChecks();
    }

    private static function codeOnly(string $src): string
    {
        $keep = [];
        foreach (\explode("\n", $src) as $line) {
            $trim = \ltrim($line);
            if (\str_starts_with($trim, '*') || \str_starts_with($trim, '/*')
                || \str_starts_with($trim, '//') || \str_starts_with($trim, '#')) {
                continue;
            }
            $keep[] = $line;
        }

        return \implode("\n", $keep);
    }
}
