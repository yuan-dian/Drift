#pragma once

namespace drift {
namespace win32 {

/**
 * 安装**进程级**崩溃捕获（`SetUnhandledExceptionFilter`）。
 *
 * ## 为什么必须有
 *
 * 真机 `watermark.exe` 任务完成后静默消失，只留一条 `php8ts.dll+0x24b30 / 0xc0000005`
 * 事件日志（对象析构路径，没有栈）。崩溃路径此前零判据 —— 没栈就无法判断谁在释放什么。
 *
 * ## 写什么、写到哪
 *
 * `%APPDATA%\Drift\crash-latest.log`（固定名，每次崩溃覆盖 —— 要找最近一次不必
 * 翻目录）+ 同内容的 `crash-<pid>-<tick>.log`（保留现场）。内容：
 *
 * 格式：`exception=... addr=<模块+RVA>` / `access=... target=...` / `thread=...` /
 * `stack:`（逐帧 `模块+RVA`）。
 *
 * 末尾另附 `cwd/.drift/blackbox-*.json` 原文（每应用一份，PHP 侧原子替换）。
 * 原生日志给"崩在哪"，sidecar 给"崩之前最近 30 帧发生了什么"；两者不互相解析。
 *
 * 全部地址是 **模块名 + RVA** —— 这样即使 ASLR 换了基址、即使换台机器，RVA 仍然可比。
 *
 * ## 红线（过滤器里不能做的事）
 *
 * - **不碰 CRT 堆**：不用 `std::string` / `new` / `malloc`（崩的时候堆可能已经坏了，
 *   再分配可能二次崩、把现场盖掉）。缓冲全是栈上定长数组 + `WriteFile`。
 * - **不重入**：`InterlockedExchange` 守卫；过滤器自己再崩时直接放行给系统。
 * - **不做符号解析**：`dbghelp` 会加载 pdb、分配内存，本机连 cdb 都没有。
 *   RVA + `dumpbin /disasm` 足够定位，见 `docs/guides/debugging.md` §15.4。
 * - **不改进程行为**：返回 `EXCEPTION_EXECUTE_HANDLER`（照常终止），只是**多留一份证据**。
 *   不尝试"继续执行" —— 堆已坏的情况下继续跑只会让下一个崩溃点漂移。
 */
void installCrashHandler();

}  // namespace win32
}  // namespace drift
