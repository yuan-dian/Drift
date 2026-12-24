/**
 * X11 剪贴板（多格式读 / 纯文本写）—— `Drift\Platform\Clipboard` 的 Linux 实现。
 *
 * ## 为什么是 xclip 子进程，而不是桥内自实现 selection owner
 *
 * X11 没有"剪贴板服务"：CLIPBOARD 是住在 **owner 客户端**进程里的 selection，读要异步往返。
 * 自实现有两个陷阱：① 同 connection 同时当 owner 和 requestor ⇒ 同步读等通知时事件泵
 * 停摆，自己作为 owner 收不到 SelectionRequest ⇒ 死锁（成熟框架的解都要求把端口改异步，
 * 波及整条编辑链）；② owner 退出 selection 就没了，要靠 clipboard manager，而 headless 没有。
 *
 * xclip fork 常驻进程当 owner（源退出内容仍在），且 owner 在**独立进程** —— 我们的 X
 * connection 上只有 requestor 一半，同步读不自死锁。端口保持同步。
 *
 * ## 能做什么 / 不能做什么
 *
 * - **读多格式**：`formats()` 问 `TARGETS` 映射为 MIME；`read()` 按格式起一次有界子进程
 *   （`text/plain` 用 `TARGETS` 命中的 UTF-8 类 target，优先 `UTF8_STRING`；`text/html` 用 `text/html`）。
 *   白名单只收 UTF-8 类 target（`STRING` / `TEXT` 是 Latin-1，按 UTF-8 读中文乱码）。
 * - **写只有 `text/plain`**：xclip 一次只当一个 target 的 owner（多格式要自当 selection
 *   owner，与上面"独立进程"的取舍冲突）；写入数组里没有 `text/plain` 就写不进。
 *
 * ## 三条硬纪律（都来自实测 / Chromium 事故）
 *
 * - **显式 `-t <target>`**：xclip 未指定 target 时默认按 STRING(Latin-1) 回答，
 *   中文会变问号（WSL Xvfb 实测）。读按 TARGETS 命中项、写固定 `UTF8_STRING`，两端都显式指定。
 * - **读必须有界超时 + kill**：Chromium crbug 571343363 —— owner 不回 SelectionNotify
 *   （退出 / 格式不匹配 / INCR 卡住）时，一次 paste 永久 hang 并堵死串行请求队列。
 *   这里每次读都带 deadline，到点 kill 子进程并回收。
 * - **子进程必须 waitpid 回收**：否则每次 Ctrl+V 留一个僵尸，长跑进程会被僵尸填满。
 *
 * 失败语义：读不到 / 超时 / 无 owner / xclip 缺失 ⇒ 空串；写失败（xclip 缺失 / DISPLAY 不对 /
 * 超时）⇒ `write()` 返回 `false`（`Clipboard` 契约：空串不是错误）。
 *
 * 本文件不 include phpx：只认 std::string 与 POSIX，UTF-8 直通；php 类型换算在 ABI 层。
 */
#ifndef DRIFT_X11_CLIPBOARD_H
#define DRIFT_X11_CLIPBOARD_H

#include <string>
#include <utility>
#include <vector>

namespace drift {
namespace x11 {

/** 读纯文本（TARGETS 命中的 UTF-8 类 target，优先 `UTF8_STRING`）；空 / 失败 / 无 owner / 超时 ⇒ 空串（不抛） */
std::string clipboardReadText();

/** 写纯文本（覆盖现有内容）；xclip 缺失 / DISPLAY 不对 / 超时 ⇒ false（不抛） */
bool clipboardWriteText(const std::string &text);

/** 当前可用格式的 MIME 列表（`text/plain`、`text/html` 已归一化） */
std::vector<std::string> clipboardFormats();

/** 读指定格式（MIME）；无该格式 / 失败 ⇒ 空串 */
std::string clipboardReadFormat(const std::string &format);

/**
 * 一次写多格式；X11 只支持 `text/plain`（其余忽略）。
 * 返回是否写进了至少一种。
 *
 * @param std::vector<std::pair<std::string, std::string>> $formats MIME => 字节
 */
bool clipboardWriteFormats(const std::vector<std::pair<std::string, std::string>> &formats);

}   // namespace x11
}   // namespace drift

#endif   // DRIFT_X11_CLIPBOARD_H
