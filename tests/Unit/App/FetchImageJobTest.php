<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\App;

use Drift\App\AppScope;
use Drift\App\CoreJobs;
use Drift\App\FetchImageJob;
use Drift\App\ImageAssets;
use Drift\App\SyncTaskHost;
use Drift\Dev\Smoke\App\EchoApplication;
use Drift\Dev\Smoke\Frame\SurfaceProbe;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Rendering\ImageLoader;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * 异步资源入口的三条缝：来源判定、缓存路径、装配。
 *
 * ★ 缓存路径必须 UI / worker 同一算法：一边算出来的文件另一边找不到，
 *   症状只是"每次都重新下载"，没有任何报错。
 */
final class FetchImageJobTest extends TestCase
{
    #[Test]
    public function testSourceHasThreeCategories(): void
    {
        self::assertSame('local', ImageLoader::classify('demo/logo.png'));
        self::assertSame('local', ImageLoader::classify('/var/tmp/a.png'));
        self::assertSame('local', ImageLoader::classify('C:\\img\\a.png'));
        self::assertSame('network', ImageLoader::classify('http://cdn/a.png'));
        self::assertSame('network', ImageLoader::classify('https://cdn/a.png?x=1'));
        self::assertSame('reject', ImageLoader::classify('file:///tmp/a.png'));
        self::assertSame('reject', ImageLoader::classify('data:image/png;base64,AAAA'));
    }

    #[Test]
    public function testCachePathIsDeterminedByUrlAlone(): void
    {
        $a = FetchImageJob::cachePath('https://cdn/a.png', 'C:\\cache');
        $b = FetchImageJob::cachePath('https://cdn/a.png', 'C:\\cache');
        $c = FetchImageJob::cachePath('https://cdn/b.png', 'C:\\cache');

        self::assertSame($a, $b, '同一 URL 两次解析不一样 ⇒ 磁盘缓存永远不命中');
        self::assertNotSame($a, $c);
        self::assertStringEndsWith('.png', $a);
        self::assertStringEndsWith('.jpg', FetchImageJob::cachePath('https://cdn/a', 'C:\\cache'));
    }

    #[Test]
    public function testSignedUrlConvergesFromStableKey(): void
    {
        $dir = 'C:\\cache';
        $first = FetchImageJob::cachePath('https://cdn/a.png?X-Amz-Signature=aaa', $dir);
        $second = FetchImageJob::cachePath('https://cdn/a.png?X-Amz-Signature=bbb', $dir);
        $stableFirst = FetchImageJob::cachePath('https://cdn/a.png?X-Amz-Signature=aaa', $dir, 'cdn/a.png');
        $stableSecond = FetchImageJob::cachePath('https://cdn/a.png?X-Amz-Signature=bbb', $dir, 'cdn/a.png');

        self::assertNotSame($first, $second, '按完整 URL 算键时，签名不同必须落到不同文件');
        self::assertSame($stableFirst, $stableSecond, '给了稳定键，不同签名必须命中同一文件');
        self::assertStringEndsWith('.png', $stableFirst, '稳定键不能把扩展名带走');
    }

    #[Test]
    public function testExtensionIgnoresQueryString(): void
    {
        self::assertStringEndsWith(
            '.png',
            FetchImageJob::cachePath('https://cdn/a.png?sig=1.2', 'C:\\cache'),
            'query 里的点不能当成后缀'
        );
    }

    #[Test]
    public function testPartialCacheIsNotAHit(): void
    {
        $dir = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'drift-cache-' . \uniqid('', true);
        @\mkdir($dir, 0777, true);
        $path = FetchImageJob::cachePath('https://cdn/a.png', $dir);

        try {
            \file_put_contents($path, 'short');
            self::assertFalse(FetchImageJob::isUsableCacheFile($path), '短文件不能再冒充命中');
            \file_put_contents($path, \str_repeat('x', 32));
            self::assertTrue(FetchImageJob::isUsableCacheFile($path), '完整文件应当命中');
        } finally {
            @\unlink($path);
            @\rmdir($dir);
        }
    }

    #[Test]
    public function testWiringOrderDoesNotAffectStableKey(): void
    {
        $scope = AppScope::make();
        $scope->setImageCache('C:\\imgcache', static fn(string $url): string => 'stable-id');
        $scope->setTaskHost(new SyncTaskHost());

        self::assertNotNull($scope->imageAssets());
        self::assertSame(
            FetchImageJob::cachePath('https://cdn/a.png?sig=xyz', 'C:\\imgcache', 'stable-id'),
            $scope->imageAssets()->cachePath('https://cdn/a.png?sig=xyz'),
            'setTaskHost 重新装配时必须带着此前配置的稳定键'
        );
    }

    #[Test]
    public function testImageCacheAloneUsesScopedTaskHost(): void
    {
        $scope = AppScope::make();
        $scope->setImageCache('C:\\imgcache', static fn(string $url): string => 'stable-id');

        self::assertNotNull($scope->imageAssets());
        self::assertSame(
            $scope->taskHost(),
            $scope->imageAssets()->host(),
            '只调 setImageCache 也要接默认/已配的 TaskHost；装成 null 会让所有网络图静默 rejected'
        );
    }

    #[Test]
    public function testImageCacheAfterAttachIsRejected(): void
    {
        $scope = AppScope::make();
        $app = new EchoApplication([], $scope);
        $app->attach(new SurfaceProbe(), BoxConstraints::tight(new Size(200.0, 100.0)));

        $this->expectException(\LogicException::class);
        $scope->setImageCache('C:\\imgcache');
    }

    #[Test]
    public function testLocalFilePassesThroughWithoutRequest(): void
    {
        $file = (string) \tempnam(\sys_get_temp_dir(), 'drift-img-');
        try {
            self::assertSame($file, (new FetchImageJob($file))->run());
        } finally {
            @\unlink($file);
        }
    }

    #[Test]
    public function testEmptyUrlFailsImmediately(): void
    {
        $this->expectException(\RuntimeException::class);
        (new FetchImageJob(''))->run();
    }

    #[Test]
    public function testCoreJobsInjectedWithoutOverridingAppTable(): void
    {
        $map = CoreJobs::register([]);
        self::assertArrayHasKey(FetchImageJob::NAME, $map);

        $factory = static fn(array $args): \Drift\App\Job => new FetchImageJob('x');
        self::assertSame($factory, CoreJobs::register([FetchImageJob::NAME => $factory])[FetchImageJob::NAME]);
    }

    #[Test]
    public function testImageServiceInstalledWithBackgroundPort(): void
    {
        self::assertNull(AppScope::make()->imageAssets());

        $scope = AppScope::make()->setTaskHost(new SyncTaskHost());
        self::assertNotNull($scope->imageAssets());
        self::assertStringContainsString('drift-image-', $scope->imageAssets()->cachePath('https://cdn/a.png'));
    }

    #[Test]
    public function testScopesKeepIndependentImageAssets(): void
    {
        $a = AppScope::make()->setTaskHost(new SyncTaskHost());
        $b = AppScope::make()->setImageCache('C:\\other');

        self::assertNotNull($a->imageAssets());
        self::assertNotNull($b->imageAssets());
        self::assertNotSame($a->imageAssets(), $b->imageAssets(), '两个 scope 各持自己的图片端口，不再进程静态覆盖');
        self::assertNotSame(
            $a->imageAssets()->cachePath('https://cdn/a.png'),
            $b->imageAssets()->cachePath('https://cdn/a.png'),
        );
    }

    #[Test]
    public function testCacheEvictsOldestByCountLimit(): void
    {
        $dir = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'drift-prune-' . \uniqid('', true);
        @\mkdir($dir, 0777, true);

        $file = static fn(string $n): string => $dir . \DIRECTORY_SEPARATOR . 'drift-image-' . \md5($n) . '.jpg';

        try {
            for ($i = 1; $i <= 5; $i++) {
                \file_put_contents($file((string) $i), \str_repeat('x', 32));
                \touch($file((string) $i), \time() - (10 - $i) * 60); // i 越大越新
            }

            FetchImageJob::pruneCache($dir, 10);
            self::assertCount(5, \glob($dir . \DIRECTORY_SEPARATOR . 'drift-image-*') ?: [], '没超上限时一个都不该删');

            FetchImageJob::pruneCache($dir, 2);
            $left = \glob($dir . \DIRECTORY_SEPARATOR . 'drift-image-*') ?: [];
            \sort($left);

            $expected = [$file('4'), $file('5')];
            \sort($expected);
            self::assertSame($expected, $left, '超限时只留最新的，按 mtime 而不是文件名');
        } finally {
            foreach (\glob($dir . \DIRECTORY_SEPARATOR . '*') ?: [] as $one) {
                @\unlink($one);
            }
            @\rmdir($dir);
        }
    }

    #[Test]
    public function testNoNetworkRequestWithoutBackgroundPort(): void
    {
        $assets = new ImageAssets(null);
        $future = $assets->fetch('https://cdn/a.png', 0, static function (): void {
        });

        // 同步结算成失败（rejected）；不能退回同步下载把 UI 线程占住。
        self::assertTrue($future->isDone());
        self::assertFalse($future->isCancelled());
    }
}
