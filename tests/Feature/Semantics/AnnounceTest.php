<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Semantics;

use Drift\App\Window;
use Drift\Dev\Smoke\App\EchoApplication;
use Drift\Dev\Smoke\WindowState\FakeWindowHost;
use PHPUnit\Framework\TestCase;

/**
 * 读屏实时播报（live region / announce，A314）。
 *
 * 三条口径：没有消费者不播报（未接语义树 ⇒ false）；空白消息拒绝且不调桥；
 * `$assertive` 原样透传。`onSemantics()` 把播报接到 windows 宿主上。
 */
final class AnnounceTest extends TestCase
{
    public function testAnnounceWithoutSinkReturnsFalse(): void
    {
        $app = new EchoApplication();

        self::assertFalse($app->announce('已保存'));
        self::assertFalse($app->announce('已保存', true));
    }

    public function testAnnounceDeliversMessageAndPoliteness(): void
    {
        $app = new EchoApplication();
        $calls = [];
        $app->setAnnounceSink(static function (string $message, bool $assertive) use (&$calls): void {
            $calls[] = [$message, $assertive];
        });

        self::assertTrue($app->announce('已保存'));
        self::assertTrue($app->announce('保存失败', true));
        self::assertSame([['已保存', false], ['保存失败', true]], $calls);
    }

    public function testBlankMessageIsRejectedWithoutCallingSink(): void
    {
        $app = new EchoApplication();
        $calls = 0;
        $app->setAnnounceSink(static function (string $message, bool $assertive) use (&$calls): void {
            ++$calls;
        });

        self::assertFalse($app->announce(''));
        self::assertFalse($app->announce("  \t\n "));
        self::assertSame(0, $calls);
    }

    public function testOnSemanticsWiresWindowHostAnnounce(): void
    {
        $app = new EchoApplication();
        $host = new FakeWindowHost();
        $window = new Window(21, $app, $host);

        self::assertSame($window, $window->onSemantics());
        self::assertTrue($app->announce('第 1 页，共 3 页'));
        self::assertTrue($app->announce('保存失败', true));
        self::assertSame(
            [[21, '第 1 页，共 3 页', false], [21, '保存失败', true]],
            $host->announces,
        );
        self::assertFalse($app->announce('   '));
        self::assertCount(2, $host->announces);
    }
}
