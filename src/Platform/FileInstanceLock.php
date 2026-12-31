<?php
declare(strict_types=1);

namespace Drift\Platform;

/**
 * 文件锁版单实例（X11 / macOS）：`<configDir>/<id>/instance.lock` + `flock`。
 *
 * ★ `flock` 随进程退出 / 崩溃释放，不靠 pid 存活检查；锁文件不 unlink
 *   （删除会让后来者拿到新 inode 的锁，与仍持锁进程并行）。
 * ★ 唤起进程的平台差异由调用方注入的闭包承担；窗口未建好的竞态在这里有界重试。
 *
 * @internal 平台实现内部复用；应用只认 `InstanceLock`
 */
final class FileInstanceLock implements InstanceLock
{
    private const RETRY_COUNT = 10;
    private const RETRY_DELAY_US = 50000;

    /** @var array<string, self> 同进程重复 acquire 返回同一把锁 */
    private static array $held = [];

    /** @var resource|null */
    private $handle = null;

    private bool $released = false;

    public function __construct(
        private readonly string $path,
        private readonly bool $primary,
        mixed $handle,
        private readonly \Closure $activate,
    ) {
        $this->handle = $handle;
    }

    /** @param \Closure(int): bool $activate */
    public static function acquire(string $id, string $configDir, \Closure $activate): ?self
    {
        $base = \rtrim($configDir, '/\\');
        if ($base === '' || \trim($id) === '') {
            return null;
        }
        $safe = self::safeId($id);

        $dir = $base . \DIRECTORY_SEPARATOR . $safe;
        if (!\is_dir($dir) && !@\mkdir($dir, 0700, true) && !\is_dir($dir)) {
            return null;
        }

        $path = $dir . \DIRECTORY_SEPARATOR . 'instance.lock';
        if (isset(self::$held[$path])) {
            return self::$held[$path];
        }

        // ★ `e`（close-on-exec）：`ProcessTaskHost` 用 `proc_open` 起 worker；子进程若继承锁句柄，
        //   主进程退出/崩溃后 flock 仍被占着 ⇒ 下次启动误判"已有实例"，而锁里写的 pid 已死唤不起。
        $handle = @\fopen($path, 'c+e');
        if ($handle === false) {
            return null;
        }

        if (@\flock($handle, \LOCK_EX | \LOCK_NB)) {
            @\ftruncate($handle, 0);
            @\fwrite($handle, (string) \getmypid());
            @\fflush($handle);
            $lock = new self($path, true, $handle, $activate);
            self::$held[$path] = $lock;

            return $lock;
        }

        @\fclose($handle);

        return new self($path, false, null, $activate);
    }

    public function isPrimary(): bool
    {
        return $this->primary;
    }

    public function activateExisting(): bool
    {
        if ($this->primary) {
            return false;
        }

        // ★ 主实例 `flock` 后到写完 pid 之间有空窗（文件还是空的）：pid 必须在重试循环内重读，
        //   不能一次读空就返回，否则唤起方在竞态窗口里恒失败。
        for ($i = 0; $i < self::RETRY_COUNT; $i++) {
            $raw = @\file_get_contents($this->path);
            $pid = \is_string($raw) ? (int) \trim($raw) : 0;
            if ($pid > 0 && ($this->activate)($pid)) {
                return true;
            }
            if ($i + 1 < self::RETRY_COUNT) {
                \usleep(self::RETRY_DELAY_US);
            }
        }

        return false;
    }

    public function release(): void
    {
        if ($this->released) {
            return;
        }
        $this->released = true;
        if (!$this->primary) {
            return;
        }

        unset(self::$held[$this->path]);
        if (\is_resource($this->handle)) {
            @\flock($this->handle, \LOCK_UN);
            @\fclose($this->handle);
        }
        $this->handle = null;
    }

    public static function safeId(string $id): string
    {
        $safe = (string) \preg_replace('/[^A-Za-z0-9._-]+/', '_', $id);

        return ($safe === '' || $safe === '.' || $safe === '..') ? '_' : $safe;
    }
}
