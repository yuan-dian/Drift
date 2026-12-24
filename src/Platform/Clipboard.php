<?php
declare(strict_types=1);

namespace Drift\Platform;

/**
 * 剪贴板（壳服务，§5.1 纪律 2）。
 *
 * ★ **独立端口而不是主接口的方法**：跨平台语义差异大（格式 / 所有权 / 延迟渲染），
 *   塞进 `Platform` 会让每个实现都长出一批抛异常的桩。独立端口让"不支持"在
 *   **类型层面**表达清楚（`Platform::clipboard()` 返回 `null`）。
 *
 * ★ **形状是格式协商**，不是"纯文本三件套"：一次可写多格式、按 MIME 名读、
 *   `formats()` 列出当前可用。纯文本只是 `text/plain` 这一种格式 ——
 *   `Environment::clipboardText()` / `setClipboardText()` 是门面上的便捷投影。
 *
 * ★ **格式名跨平台统一**（MIME 小写）：`text/plain` 与 `text/html`。
 *   Win32 映射 `CF_UNICODETEXT` 与 `RegisterClipboardFormat("HTML Format")`
 *   （CF_HTML header + 片段）；macOS 映射 `NSPasteboardTypeString` 与
 *   `NSPasteboardTypeHTML`；X11 读经 `TARGETS` 枚举并按 target 读、写只有
 *   `text/plain`（xclip 一次只服务一个 target，其它格式写入被忽略）。
 *
 * ★ **空串不是错误**：读不到 / 没有该格式 ⇒ 空串（用 `has()` 区分"没有"与
 *   "空内容"）；`write()` 至少写进一种才 `true`（全不支持 / 平台拒绝 ⇒ `false`）。
 *
 * @api platform
 */
interface Clipboard
{
    /** UTF-8 纯文本（三端通用） */
    public const string TEXT = 'text/plain';

    /** HTML 片段（UTF-8；Win32 写入时包 CF_HTML header、读取时剥头取片段） */
    public const string HTML = 'text/html';

    /**
     * 当前可用的格式（MIME 名，小写）。
     *
     * @return list<string>
     */
    public function formats(): array;

    /** 该格式是否存在（大小写不敏感） */
    public function has(string $format): bool;

    /** 读该格式的原始字节；没有 / 读失败 ⇒ 空串（`has()` 先判可区分空内容） */
    public function read(string $format): string;

    /**
     * 一次写入多格式（`MIME => 原始字节`，UTF-8 文本按 UTF-8 传）。
     *
     * ★ 平台不支持的格式忽略；至少写进一种 ⇒ `true`。
     * ★ 先清空旧剪贴板（一次复制覆盖先前内容，同系统语义）。
     *
     * @param array<string, string> $formats
     */
    public function write(array $formats): bool;
}
