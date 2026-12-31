<?php
declare(strict_types=1);

namespace Drift\Platform;

/**
 * 基础配置目录的 profile 覆盖：`DRIFT_PROFILE_DIR`。
 *
 * ★ 普通启动不设该变量 ⇒ 平台桥回答的目录原样使用，行为不变。
 * ★ 置了非空路径 ⇒ 所有框架状态（窗口几何、业务恢复、激活 mailbox、X11/macOS
 *   文件锁、应用 `WindowSet::file()` 文件）都落到该目录下的 `<应用名>/`，
 *   不碰用户真实配置。用途：探针 / 自检 / 多 profile 隔离 —— 原先探针只挪
 *   `window.state`，业务状态、激活 mailbox 等仍会污染真实目录。
 * ★ Win32 单实例锁是命名 mutex（不走文件路径），因此 `lockId()` 在覆盖模式下
 *   把基础目录哈希进 id：不同 profile 互不抢锁，同一 profile 仍正确互斥与唤起。
 * ★ 环境读取集中在本类（PHP 侧唯一的显式隔离契约，与平台探测无关；平台原生目录
 *   仍由桥回答），后续若迁移到桥只需替换 `override()`。
 *
 * @internal
 */
final class ProfileDir
{
    public const string ENV = 'DRIFT_PROFILE_DIR';

    /** 当前 profile 覆盖目录；`null` = 未设置（走平台原目录） */
    public static function override(): ?string
    {
        $dir = \getenv(self::ENV);

        return \is_string($dir) && $dir !== '' ? $dir : null;
    }

    /** 平台原生配置目录 → 生效的基础配置目录（覆盖优先） */
    public static function resolve(string $native): string
    {
        return self::override() ?? $native;
    }

    /**
     * 单实例锁 id：未覆盖时原样返回；覆盖时按基础目录作用域化。
     */
    public static function lockId(string $id, string $baseDir): string
    {
        if (self::override() === null) {
            return $id;
        }

        return $id . '@' . \substr(\md5($baseDir), 0, 16);
    }
}
