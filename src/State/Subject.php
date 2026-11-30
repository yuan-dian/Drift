<?php
declare(strict_types=1);

namespace Drift\State;

use Drift\Core\Versioned;
use Drift\Errors;

/**
 * 业务数据的广播端。
 *
 * ★ 不认识 GUI：`Store` 只依赖本类，"业务层零 GUI 依赖"是结构事实。
 * ★ 无门控：一次通知可能改了多个字段，比较任何一端都没意义；
 *   "设同值不重建"的门控写在调用点。
 * ★ `Store` 与 `AsyncCommand` 都是它的子类，跨页与页内共用一套订阅设施。
 * ★ 实现 `Versioned` 给 `Computed` 判依赖，版本号只说"变了没有"。
 *
 * @api
 */
abstract class Subject implements Versioned
{
    /**
     * @var array<int, array{int, string, callable(): void}> 订阅者；键 = 自增 id
     *     （稳定 id 才能在"遍历中退订"时不出错）。第 0 项是**属主的对象身份**。
     */
    private array $subscribers = [];

    private int $nextId = 1;

    /** @internal 版本号：广播一次 +1（`Computed` 的依赖判据） */
    private int $version = 0;

    /**
     * 广播"我的数据变了"。业务代码改完数据手动调一次。
     *
     * ★ 每个订阅者异常隔离：异常先记账，通知完所有订阅者之后才往 `Errors` 报 ——
     *   当场报会当场中止，其余订阅者又收不到，隔离就白做了。
     */
    public function notifyChanged(): void
    {
        $this->version++;        // 先推版本：回调里读到的就是新版本

        $failures = [];

        foreach ($this->subscribers as $entry) {
            try {
                ($entry[2])();
            } catch (\Throwable $e) {
                $failures[] = sprintf('%s: %s', $entry[1], $e->getMessage());
            }
        }

        foreach ($failures as $failure) {
            Errors::report('订阅者异常已隔离，其余订阅者已收到通知 —— ' . $failure, Errors::RECOVERABLE);
        }
    }

    /**
     * 订阅。
     *
     * @param object $owner 订阅的属主 —— `unsubscribeAllOf()` 按它整批退
     */
    public function subscribeFor(object $owner, callable $handler): Subscription
    {
        $id = $this->nextId++;
        $this->subscribers[$id] = [spl_object_id($owner), get_class($owner), $handler];

        return Subscription::of($this, $id);
    }

    /** 退掉某个 `$owner` 的全部订阅 */
    public function unsubscribeAllOf(object $owner): void
    {
        // ★ 属主按**对象身份**认，不按类名 —— 同一个类会有很多实例（每个页面的
        //   State 各一个），按类名认会把别人的订阅一起退掉。
        $ownerId = spl_object_id($owner);

        foreach ($this->subscribers as $id => $entry) {
            if ($entry[0] === $ownerId) {
                unset($this->subscribers[$id]);
            }
        }
    }

    /** @internal `Subscription::cancel()` 走这里；按 id 退，不碰同属主的其他订阅 */
    public function unsubscribeId(int $id): void
    {
        unset($this->subscribers[$id]);
    }

    /** @inherit */
    public function version(): int
    {
        return $this->version;
    }
}
