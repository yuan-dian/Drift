<?php
declare(strict_types=1);

namespace Drift\App\Io;

use Drift\Core\Pipeline;

/**
 * 非阻塞 I/O 的每帧轮询器 —— 把"等待"从线程里拿出来。
 *
 * ★ 形态由实测结论定：Swoole 协程阻塞（单帧 57ms、hook 全局替换）、PHP `Fiber`
 *   不让出阻塞 IO ⇒ IO 先非阻塞 + 每帧 `select(0)`，零线程、零扩展。
 * ★ 分工：`TaskHost` 管"在别处跑"、本类管"就绪没"、`AsyncScope` 管"下一步"。
 * ★ `poll()` 在 UI 线程帧内（`settle()` 之前）跑 ⇒ 回调里可做任何 UI 事。
 * ★ 只问"IO 就绪没"，不管粘包（那是协议层的事）。
 *
 * @api
 */
final class IoPoller
{
    /**
     * 已注册的流。
     *
     * @var array<int, array{stream: mixed, forRead: bool, callback: \Closure}>
     */
    private array $watchers = [];

    /** token 自增（`0` 保留给"无效"） */
    private int $next = 1;

    /**
     * 监听一个流。
     *
     * ★ 调用方**必须**先把流设成非阻塞（`stream_set_blocking($s, false)`）——
     *   否则 `fread` 在回调里仍会卡住整个线程（`poll()` 只保证"问一下就走"，
     *   保证不了你自己读的时候不阻塞）。
     *
     * @param mixed $stream `stream` 资源（`stream_socket_client` / `stream_socket_pair` / 管道）
     * @param bool $forRead true = 等可读，false = 等可写
     * @param callable(mixed): void $callback 就绪回调（收那个流；在 UI 线程的帧内执行）
     *
     * @return int token（交给 `unwatch()`）
     *
     * @api
     */
    public function watch(mixed $stream, bool $forRead, callable $callback): int
    {
        $token = $this->next;
        $this->next = $this->next + 1;

        $this->watchers[$token] = [
            'stream' => $stream,
            'forRead' => $forRead,
            'callback' => \Closure::fromCallable($callback),
        ];

        // 注册即要帧：`poll()` 只在帧里跑，注册后若应用空闲就没人要帧 ⇒
        // 这个流永远不会被问（死锁）。按帧节奏举手，不立刻。
        Pipeline::current()->scheduleNextFrame();

        return $token;
    }

    /**
     * 取消监听。
     *
     * ★ 幂等：token 不存在（重复取消 / 流已关）⇒ 什么也不做。回调里取消自己也是安全的
     *   （`poll()` 遍历的是快照）。
     *
     * @api
     */
    public function unwatch(int $token): void
    {
        unset($this->watchers[$token]);
    }

    /** 当前监听数（测试与 devtools 用） */
    public function watchCount(): int
    {
        return count($this->watchers);
    }

    /**
     * 问一轮"谁就绪了"（**不阻塞**）。
     *
     * ★ `stream_select(..., 0)`：超时 0 ⇒ 立即返回，这是与 Swoole 阻塞派发的根本差别。
     *
     * ★ 回调抛异常不在这里吞：冒到 `PumpHost::pumpIo()` 的 try/catch
     *   （与 `pumpTasks()` 同一策略）。
     */
    public function poll(): void
    {
        if ($this->watchers === []) {
            return;
        }

        $read = [];
        $write = [];
        foreach ($this->watchers as $watcher) {
            if ($watcher['forRead']) {
                $read[] = $watcher['stream'];
            } else {
                $write[] = $watcher['stream'];
            }
        }

        $except = [];

        // `@`：对端关流时 stream_select 会 warning；返回 false 跳过这帧，
        // 真正的错误由回调里的 `fread` / `feof` 决定。
        $ready = @stream_select($read, $write, $except, 0);
        if ($ready === false || $ready === 0) {
            return;
        }

        // 用 `===` 反查（resource 是身份比较），不走 `(int) $stream`：
        // 后者在 PHP 8 有 deprecated，且 tpc 没验过 resource 转 int。
        foreach (array_merge($read, $write) as $stream) {
            foreach ($this->watchers as $watcher) {
                if ($watcher['stream'] === $stream) {
                    ($watcher['callback'])($stream);

                    break; // 一个流一轮只回调一次
                }
            }
        }
    }
}
