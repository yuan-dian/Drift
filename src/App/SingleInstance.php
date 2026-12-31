<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\Platform\InstanceLock;
use Drift\Platform\Platform;

/**
 * 单实例入口：组合根一行。
 *
 *     if (!SingleInstance::claim($platform, 'hello')) {
 *         return;   // 已有实例，本进程已留下载荷并请求它前置
 *     }
 *
 * ★ **不默认开启**：示例应用要开两窗（`DRIFT_TWO_WINDOWS`）、测试要并行跑，
 *   框架强制单实例会把它们全挡住。要不要单实例是应用的产品决定。
 * ★ 拿到的锁存在**静态变量**里：`InstanceLock` 代表一把活着的锁，对象不该在
 *   `claim()` 返回后消失。现在 Win32 实现把句柄放在壳里，丢了对象也不会丢锁；
 *   但那是实现细节，契约是"拿到就一直有效"。
 * ★ 平台没接（`instanceLock()` 返回 `null`）⇒ 放行。宁可多开，也不要起不来。
 * ★ 隔离不另设放行开关：探针/测试用 `DRIFT_PROFILE_DIR` 把配置目录换成临时 profile，
 *   锁（X11/macOS 锁文件、Win32 按 profile 作用域化的 mutex）与激活 mailbox 随之隔离。
 *
 * @api
 */
final class SingleInstance
{
    private static ?InstanceLock $held = null;

    private static ?Platform $platform = null;

    private static string $id = '';

    /** @return bool `true` = 本进程继续启动；`false` = 已有实例，调用方直接返回 */
    public static function claim(Platform $platform, string $id, ?ActivationPayload $payload = null): bool
    {
        $lock = $platform->instanceLock($id);
        if ($lock === null) {
            return true;
        }

        if ($lock->isPrimary()) {
            self::$held = $lock;
            self::$platform = $platform;
            self::$id = $id;

            return true;
        }

        // 第二实例：先留载荷，再尽力前置；失败也退出 —— 它的职责就是退出。
        ActivationMailbox::write($platform->configDir(), $id, $payload ?? ActivationPayload::current());
        $lock->activateExisting();
        $lock->release();

        return false;
    }

    /**
     * 主实例取走一次待处理的激活载荷（短寿命 mailbox，读完即删）。
     *
     * @internal 只有 `EventLoop` 该调
     */
    public static function nextActivation(): ?ActivationPayload
    {
        if (self::$held === null || self::$platform === null) {
            return null;
        }

        return ActivationMailbox::take(self::$platform->configDir(), self::$id);
    }

    /** 测试用：放掉本进程持有的锁（生产不调，靠进程退出）。 */
    public static function release(): void
    {
        self::$held?->release();
        self::$held = null;
        self::$platform = null;
        self::$id = '';
    }
}
