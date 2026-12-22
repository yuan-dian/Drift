/**
 * IO 线程池的**唤醒通道（Win32 实现）** —— `core/io_pool` 的 `WakeFn` 钩子。
 *
 * ★★ "叫醒 UI 线程"必然是平台的（Win32 `PostMessageW` / macOS `dispatch_async(main)` /
 *   Linux `g_idle_add`）⇒ **这一半按平台各写一份，池体一行不改**。
 *
 * ★ 用消息不用 `SetEvent` + 等待句柄：本仓消息泵是 `GetMessageW(NULL, …)`，一个消息专用窗
 *   就够；`SetEvent` 那套要给 `MsgWaitForMultipleObjects` 加句柄、还要在泵里合流两种唤醒。
 *
 * ★ 优先级：**真事件 > 唤醒**。唤醒只是个闹钟（无载荷），活在后端自己的完成队列里。
 */

#ifndef DRIFT_WIN32_IO_WAKE_H
#define DRIFT_WIN32_IO_WAKE_H

namespace drift {
namespace win32 {

/**
 * 建消息专用窗 + 装唤醒钩子。**必须在 `io::start()` 之前调**。
 *
 * @return `false` = 建窗失败（此时池不该起：起了也永远叫不醒 UI）
 */
bool startIoWake();

/**
 * 取走"被叫醒过"这个标记（一次消费）。
 *
 * ★★ 调用点必须在 `GetMessageW` **之前**（`php_drift_win_pump()` 的开头）：
 *   标记可能在上一次调用里就被置上了（那一次有真事件排在前面、先返回了真事件）。
 *   只在取消息之后查的话，这条"被叫醒"就永远等不到下一条消息 —— 挂死在
 *   `GetMessageW` 里。
 */
bool consumeWake();

/**
 * UI 线程上直接置唤醒标记（无窗口场景：最后一个窗口 `WM_DESTROY` 后叫醒循环）。
 * ★ 不走 `PostMessageW`：没有窗口时没有可投的 hwnd；调用方就在 UI 线程。
 */
void requestWake();

/** 销毁唤醒窗（幂等）。★ 必须先 `io::stop()` join 完线程再调 */
void stopIoWake();

}   // namespace win32
}   // namespace drift

#endif   // DRIFT_WIN32_IO_WAKE_H
