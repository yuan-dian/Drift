/**
 * IO 线程池唤醒通道 —— macOS 自管道实现（core/io_pool 的 WakeFn 钩子）。
 *
 * ★ 与 Linux 同一条不变量：worker 往写端写 1 字节，UI 线程醒来 drain 后吐
 *   `type=wake`。没有忙轮询，也不丢唤醒（管道满 = 已有未消费唤醒，丢一次无妨）。
 * ★ macOS 多一步：`nextEventMatchingMask` 阻塞在 CFRunLoop 上，管道可读**不会**
 *   自己叫醒它 ⇒ worker 写完还要 `CFRunLoopWakeUp(main)`，让等待提前返回。
 * ★ 本文件零依赖 core/io_pool、零 AppKit：只有 pipe + CFRunLoop 两件事。
 */

#ifndef DRIFT_MACOS_IO_WAKE_H
#define DRIFT_MACOS_IO_WAKE_H

namespace drift {
namespace macos {

/** 建自管道并置非阻塞。幂等。`false` = pipe/fcntl 失败（池不该起）。 */
bool startIoPipe();

/** 读端 fd；`-1` = 未启动。 */
int ioWakeReadFd();

/** worker 侧：写 1 字节并叫醒主 RunLoop。 */
void ioWakeNotify();

/** UI 侧：读空管道，返回本次是否读到过字节。 */
bool ioWakeDrain();

/** 关管道（幂等）。必须在 io::stop() join 完 worker 之后调。 */
void stopIoPipe();

}   // namespace macos
}   // namespace drift

#endif   // DRIFT_MACOS_IO_WAKE_H
