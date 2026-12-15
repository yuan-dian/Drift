<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\Async\Future;
use Drift\Errors;
use Drift\Rendering\ImageHandle;
use Drift\Rendering\ImageLoader;
use Drift\Rendering\ImageSource;

/**
 * 异步图片端口 —— 由 `AppScope::setTaskHost()` 自动装配，业务不接触。
 *
 * 用静态端口而不是 ThemeExtension：`ThemeScope` 会整体替换 `ThemeData`，
 * 挂在主题上的服务在第一层覆盖点就丢了；`ImageLoader` 本身已是静态缓存 +
 * 静态基目录，端口同形。实例由 `AppScope` 持有（每进程一份，多窗口共享），
 * `AppShell::attach()` 把它绑进本窗 `Pipeline`，`ImageState` 经管线取源 ——
 * 不再有进程静态"最后一个 install 赢"，测试与多 scope 互不覆盖。
 *
 * ★ `$cacheKey` 回调只做 URL → 稳定身份的纯文本变换：CDN 签名 URL 的 query
 *   每次都变，按完整 URL 做键永远不命中。回调结果随 Job 参数递给 worker，
 *   worker 不需要注册同样的回调。
 */
final class ImageAssets implements ImageSource
{
    public function __construct(
        private readonly ?TaskHost $host,
        private readonly string $cacheDir = '',
        private readonly ?\Closure $cacheKey = null,
    ) {
    }

    /** @internal 自检用：装配到的后台端口（`null` = 没装 ⇒ 网络图会 rejected） */
    public function host(): ?TaskHost
    {
        return $this->host;
    }

    public function cached(string $url, int $width): ?ImageHandle
    {
        $path = $this->cachePath($url);
        if (!FetchImageJob::isUsableCacheFile($path)) {
            return null;
        }
        $handle = ImageLoader::load($path, $width);
        if ($handle === null) {
            @\unlink($path); // 够长但解不出：多半是写一半被杀，删掉让下一轮重下
        }

        return $handle;
    }

    /** UI 侧判磁盘命中，算法与 worker 写盘共用 */
    public function cachePath(string $url): string
    {
        $dir = $this->cacheDir !== '' ? $this->cacheDir : \sys_get_temp_dir();

        return FetchImageJob::cachePath($url, $dir, $this->keyFor($url));
    }

    /** 回调返回空串等于不收敛：按原 URL 算键。 */
    private function keyFor(string $url): string
    {
        $callback = $this->cacheKey;

        return $callback === null ? '' : (string) $callback($url);
    }

    /**
     * 下载 + 解码 + 诊断全在 App 侧完成，Widget 只收一个 handle。
     *
     * ★ `Future` 不穿 Widget 层（§4.3 的 Widget→Async 禁令）；这条缝只递回调。
     *
     * @param callable(ImageHandle): void $onReady 帧内回调
     */
    public function fetch(string $url, int $width, callable $onReady): mixed
    {
        if ($this->host === null) {
            return Future::rejected(new \RuntimeException('没有后台执行端口，网络图不加载：' . $url));
        }

        $future = $this->host->submit(new FetchImageJob($url, $this->cacheDir, $this->keyFor($url)));
        $future->catch(static function (\Throwable $error) use ($url): void {
            Errors::report(
                'Image：网络图加载失败 ' . $url . ' —— ' . $error->getMessage(),
                Errors::DIAGNOSTIC,
            );
        });

        return $future->then(static function (mixed $path) use ($width, $onReady): mixed {
            $handle = \is_string($path)
                ? (ImageLoader::load($path, $width) ?? ImageLoader::placeholder())
                : ImageLoader::placeholder();
            $onReady($handle);

            return $handle;
        });
    }
}
