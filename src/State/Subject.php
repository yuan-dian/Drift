<?php
declare(strict_types=1);

namespace Drift\State;

use Drift\Core\Versioned;
use Drift\Errors;

/**
 * 业务数据的广播端。
 *
 * ★ 不认识 GUI：`Store` 只依赖本类，"业务层零 GUI 依赖"是结构事实。
 * ★ 本类无门控：一次通知可能改了多个字段，比较任何一端都没意义。有值的子类
 *   （`Cell`）自带门控；纯广播端由调用点决定要不要比。
 * ★ `Store` 与 `AsyncCommand` 都是它的子类，跨页与页内共用一套订阅设施。
 * ★ 实现 `Versioned` 给 `Computed` 判依赖，版本号只说"变了没有"。
 *
 * @api
 */
abstract class Subject implements Versioned
{
    /**
     * @var array<int, array{string, callable(): void}> 订阅者；键 = 自增 id
     *     （自增而不是数组下标：退订要能定位到具体条目）。第 0 项是属主类名，只作诊断。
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
     * ★ 遍历的是订阅表的快照：回调里 `cancel()` 掉**还没轮到的**订阅者，它本次
     *   仍会收到通知（与 Flutter `ChangeNotifier` / Qt 信号一致）。要"退订即刻
     *   安静"得自己在回调里判。
     */
    public function notifyChanged(): void
    {
        $this->version++;        // 先推版本：回调里读到的就是新版本

        $failures = [];

        foreach ($this->subscribers as $entry) {
            try {
                ($entry[1])();
            } catch (\Throwable $e) {
                $failures[] = sprintf('%s: %s', $entry[0], $e->getMessage());
            }
        }

        foreach ($failures as $failure) {
            Errors::report('订阅者异常已隔离，其余订阅者已收到通知 —— ' . $failure, Errors::RECOVERABLE);
        }
    }

    /**
     * 订阅。`$owner` 只用于诊断（报错时点出是谁的回调炸了）。
     *
     * ★ 不记属主身份、也不提供"按属主整批退"：存强引用则 handler 几乎总捕获属主
     *   ⇒ 属主永不回收；存 `WeakMap` 弱标识可行，但那个场景里订阅方本来就拿着这些
     *   句柄（否则无法单独 `cancel()`），袋子在它手上 —— 多一张弱表只换掉一个数组，
     *   还要再答"cancel 后残留怎么清、同属主两处订阅怎么分账"。
     */
    public function subscribeFor(object $owner, callable $handler): Subscription
    {
        $id = $this->nextId++;
        $this->subscribers[$id] = [get_class($owner), $handler];

        return Subscription::of($this, $id);
    }

    /** @internal `Subscription::cancel()` 走这里；按 id 退，不碰别的订阅 */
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
