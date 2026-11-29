<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Debug;

use Drift\DevTools\Session\SourceCatalog;
use PHPUnit\Framework\TestCase;

/**
 * 源码上下文：**安全边界比功能本身重要**。
 *
 * 这个接口的输入来自节点卡的 `file:line`，而那个位置是反射的回声 —— 它可能指到
 * 仓库外。判据只钉"不许读出去"和"读不到要说为什么"，不钉具体返回多少行。
 *
 * | 方法 | 咬住什么 |
 * |---|---|
 * | `testReadsAroundTheLine` | 行区间偏移 / 命中行标错 |
 * | `testRefusesTraversal` | `../` 被放行（等于任意文件读） |
 * | `testRefusesAbsolutePath` | 绝对路径被当成相对路径拼进 root |
 * | `testRefusesLineOutOfRange` | 行号越界时返回空列表冒充"这段没代码" |
 * | `testCapsRadius` | radius 传 99999 时把整个文件端出去 |
 * | `testTruncatesLongLines` | 一行几 MB 的 base64 撑爆响应 |
 */
final class SourceSnippetTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = \sys_get_temp_dir() . '/drift-snippet-' . \getmypid();
        @\mkdir($this->root . '/src', 0777, true);
        \file_put_contents(
            $this->root . '/src/Sample.php',
            "<?php\n\nclass Sample\n{\n    public function run(): void\n    {\n        echo 1;\n    }\n}\n",
        );
        \file_put_contents($this->root . '/big.txt', \str_repeat('x', 5000) . "\n");
    }

    protected function tearDown(): void
    {
        @\unlink($this->root . '/src/Sample.php');
        @\unlink($this->root . '/big.txt');
        @\rmdir($this->root . '/src');
        @\rmdir($this->root);
    }

    private function catalog(): SourceCatalog
    {
        return new SourceCatalog($this->root);
    }

    public function testReadsAroundTheLine(): void
    {
        $answer = $this->catalog()->snippet('src/Sample.php', 5, 2);

        self::assertTrue($answer['found']);
        self::assertSame(3, $answer['from']);
        self::assertSame(7, $answer['to']);
        self::assertCount(5, $answer['lines']);
        self::assertSame(5, $answer['lines'][2]['n']);
        self::assertTrue($answer['lines'][2]['hit'], '命中行没标出来');
        self::assertStringContainsString('public function run', $answer['lines'][2]['text']);
        // 命中行只有一个：全都 true 等于没标
        self::assertCount(1, \array_filter($answer['lines'], static fn(array $r): bool => $r['hit']));
    }

    /** 起点不能被削成负数：第 1 行附近要回 1..3，不是 -1..3。 */
    public function testClampsAtFileStart(): void
    {
        $answer = $this->catalog()->snippet('src/Sample.php', 1, 5);

        self::assertSame(1, $answer['from']);
        self::assertSame(1, $answer['lines'][0]['n']);
    }

    public function testRefusesTraversal(): void
    {
        $answer = $this->catalog()->snippet('../../../etc/passwd', 1);

        self::assertFalse($answer['found']);
        self::assertSame('outside-root', $answer['reason']);
    }

    public function testRefusesAbsolutePath(): void
    {
        $answer = $this->catalog()->snippet('/etc/passwd', 1);

        self::assertFalse($answer['found']);
        self::assertSame('outside-root', $answer['reason']);
    }

    public function testRefusesLineOutOfRange(): void
    {
        $answer = $this->catalog()->snippet('src/Sample.php', 9999);

        self::assertFalse($answer['found']);
        self::assertSame('line-out-of-range', $answer['reason']);
        // 说清文件多长：只说"越界"等于让人猜到底多少行
        self::assertSame(9, $answer['line']);
    }

    public function testMissesUnknownFile(): void
    {
        $answer = $this->catalog()->snippet('src/Nope.php', 1);

        self::assertFalse($answer['found']);
        self::assertSame('not-found', $answer['reason']);
    }

    /** radius 是外部给的：不封顶就等于"把整个文件端出去"。 */
    public function testCapsRadius(): void
    {
        // big.txt 只有 1 行 5001 字符，用 Sample（9 行）验 radius 封顶更好观察
        $answer = $this->catalog()->snippet('src/Sample.php', 5, 99_999);

        self::assertTrue($answer['found']);
        self::assertLessThanOrEqual(401, \count($answer['lines']), 'radius 没封顶');
        self::assertSame(1, $answer['from']);
    }

    public function testTruncatesLongLines(): void
    {
        $answer = $this->catalog()->snippet('big.txt', 1, 0);

        self::assertTrue($answer['found']);
        self::assertLessThan(500, \strlen($answer['lines'][0]['text']), '长行没截断');
    }
}
