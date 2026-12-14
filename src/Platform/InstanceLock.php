<?php
declare(strict_types=1);

namespace Drift\Platform;

/**
 * 单实例锁（进程级壳服务；平台没接 ⇒ `Platform::instanceLock()` 返回 `null`）。
 *
 * 两件事必须成对：**互斥**（谁是主）与**唤起**（后来者把主实例提到前台再退出）。
 * 只做互斥 = 双击图标没反应，比多开更糟。
 *
 * ★ 锁的生命周期是**进程**：内核对象随句柄关闭释放（含崩溃、被杀）。
 *   不用"启动时检查 pid 文件"—— 那会被 pid 复用骗过，也会被崩溃残留卡死。
 * ★ `isPrimary()` 与 `activateExisting()` 分开：第二实例两问都要问
 *   （"我不是主" + "去把主实例叫出来"），合成一个 bool 就分不清"平台没接"。
 *
 * @api platform
 */
interface InstanceLock
{
    /** 本进程是否拿到了锁（`true` = 主实例，继续启动） */
    public function isPrimary(): bool;

    /**
     * 请求已有实例前置（仅第二实例调）；`true` = 真的把某个窗口提到了前台。
     *
     * 返回 `false` 不是失败：主实例可能还在建窗，或被前台锁挡住（已退到任务栏闪烁）。
     * 调用方**无论真假都该退出** —— 第二实例的职责就是退出。
     */
    public function activateExisting(): bool;

    /**
     * 主动释放（测试用；生产靠进程退出）。
     *
     * ★ 释放后同一 id 可以再拿 —— 这是"锁真的随句柄释放"的唯一可测形状。
     */
    public function release(): void;
}
