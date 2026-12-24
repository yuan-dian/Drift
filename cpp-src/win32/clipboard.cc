// 剪贴板多格式读写。`user32.lib` 在 `build/base.yml` 的 link-libs 里。
//  Win32 映射：text/plain ↔ CF_UNICODETEXT；text/html ↔ "HTML Format"（CF_HTML）。
#include "string_conv.h"

#include <phpx.h>
#include <windows.h>
#include <cctype>
#include <cstdio>
#include <cstring>
#include <cwchar>
#include <string>

using namespace php;   // `String` / `Bool` 是 php::* —— ABI 入口 TU 必须自带

// 剪贴板（§5.1 壳服务）：多格式读写，格式名为跨平台 MIME（text/plain / text/html）。
// 选择态与 Ctrl+C/V/X 的翻译住 PHP 侧。
// ★ ABI 函数必须全局作用域：插进函数体 ⇒ C2601，而 PHP 侧 smoke 的
//   `function_exists` 假实现一点都看不出来（2026-10-21 实测）。

/**
 * 打开剪贴板（带重试）。
 *
 * ★ 为什么必须重试：`OpenClipboard` 在**别的进程**正握着剪贴板时返回 FALSE
 *   （ERROR_ACCESS_DENIED）—— 这是 Windows 的既定行为、不是错误路径。不重试的
 *   后果是"用户刚在别的程序里复制过，这边的 Ctrl+V 就随机失效"，且**不报错**
 *   （G2 反模式：把平台时序噪声当永久失败）。
 */
static bool openClipboardWithRetry(int attempts) {
    for (int i = 0; i < attempts; i++) {
        if (OpenClipboard(NULL)) {
            return true;
        }
        Sleep(2);
    }
    return false;
}

/** 注册的 "HTML Format" 剪贴板格式 id（进程内只注册一次） */
static UINT htmlFormatId() {
    static UINT cached = 0;
    if (cached == 0) {
        cached = RegisterClipboardFormatW(L"HTML Format");
    }
    return cached;
}

/** MIME 名小写归一化（协议大小写不敏感） */
static std::string lowerMime(const std::string &format) {
    std::string out(format);
    for (char &c : out) {
        c = (char)std::tolower((unsigned char)c);
    }
    return out;
}

/**
 * 片段 ⇒ CF_HTML（头 + 完整文档）。
 *
 * ★ HTML Format 规范：偏移是**从剪贴板数据开头算起的字节数**（含头），固定 10 位
 *   十进制；`StartFragment/EndFragment` 指向片段内容本身（不含注释标记）。
 * ★ 调用方给的是片段（不含 `<html>`）时包成完整文档；给的是完整文档时原样用。
 */
static std::string buildCfHtml(const std::string &html) {
    static const std::string kPrefix = "<html>\r\n<body>\r\n<!--StartFragment-->";
    static const std::string kSuffix = "<!--EndFragment-->\r\n</body>\r\n</html>";
    static const std::string kStartMark = "<!--StartFragment-->";
    static const std::string kEndMark = "<!--EndFragment-->";

    std::string body;
    size_t fragmentStart = 0;
    size_t fragmentEnd = 0;
    // ★ 完整文档要同时有 `<html` 与 `<body`/`</html>`：片段里出现字面 `<html`
    //   （未转义的示例代码 / `<html5`）不算文档，否则会被当成正文起点。
    const std::string lower = lowerMime(html);
    const bool fullDoc = lower.find("<html") != std::string::npos
        && (lower.find("<body") != std::string::npos || lower.find("</html>") != std::string::npos);
    if (fullDoc) {
        body = html;
        fragmentStart = 0;
        fragmentEnd = body.size();
        const size_t s = body.find(kStartMark);
        const size_t e = body.find(kEndMark);
        if (s != std::string::npos && e != std::string::npos && e > s) {
            fragmentStart = s + kStartMark.size();
            fragmentEnd = e;
        } else {
            // 没有片段标记：片段从 `<body...>` 开标签之后起（不是 `<html>` 起）
            const size_t bodyTag = lower.find("<body");
            if (bodyTag != std::string::npos) {
                const size_t close = body.find('>', bodyTag);
                if (close != std::string::npos) {
                    fragmentStart = close + 1;
                }
            }
        }
    } else {
        body = kPrefix + html + kSuffix;
        fragmentStart = kPrefix.size();
        fragmentEnd = fragmentStart + html.size();
    }

    char header[256];
    // 先用 0 算头长（字段定宽 10 位 ⇒ 头长不随数值变化），再填真实偏移。
    const int headerLen = std::snprintf(
        header,
        sizeof header,
        "Version:0.9\r\nStartHTML:%010llu\r\nEndHTML:%010llu\r\nStartFragment:%010llu\r\nEndFragment:%010llu\r\n",
        (unsigned long long)0,
        (unsigned long long)0,
        (unsigned long long)0,
        (unsigned long long)0);
    if (headerLen <= 0) {
        return body;
    }
    const size_t base = (size_t)headerLen;
    const int filled = std::snprintf(
        header,
        sizeof header,
        "Version:0.9\r\nStartHTML:%010llu\r\nEndHTML:%010llu\r\nStartFragment:%010llu\r\nEndFragment:%010llu\r\n",
        (unsigned long long)base,
        (unsigned long long)(base + body.size()),
        (unsigned long long)(base + fragmentStart),
        (unsigned long long)(base + fragmentEnd));
    if (filled <= 0) {
        return body;
    }

    std::string out;
    out.reserve(base + body.size());
    out.append(header, (size_t)filled);
    out += body;
    return out;
}

/** 读 CF_HTML 头里的一个十进制偏移；没有 / 非数字 ⇒ -1 */
static long long cfHtmlOffset(const std::string &data, const char *key) {
    const size_t pos = data.find(key);
    if (pos == std::string::npos) {
        return -1;
    }
    size_t i = pos + std::strlen(key);
    while (i < data.size() && (data[i] == ' ' || data[i] == '\t')) {
        ++i;
    }
    long long value = 0;
    bool any = false;
    while (i < data.size() && data[i] >= '0' && data[i] <= '9') {
        if (value > 100000000LL) {
            return -1;
        }
        value = value * 10 + (data[i] - '0');
        ++i;
        any = true;
    }
    return any ? value : -1;
}

/**
 * CF_HTML ⇒ 片段：剥头取 StartFragment..EndFragment；头缺失 / 越界时退化到
 * `<html>` 起全文（宽容外部写入的非严格实现）。
 */
static std::string extractCfHtmlFragment(const std::string &data) {
    size_t bodyStart = data.find("<html");
    if (bodyStart == std::string::npos) {
        bodyStart = data.find("<HTML");
    }
    if (data.compare(0, 8, "Version:") == 0) {
        const long long start = cfHtmlOffset(data, "StartFragment:");
        const long long end = cfHtmlOffset(data, "EndFragment:");
        if (start >= 0 && end > start && (size_t)end <= data.size()
            && (bodyStart == std::string::npos || (size_t)start >= bodyStart)) {
            return data.substr((size_t)start, (size_t)(end - start));
        }
        if (bodyStart != std::string::npos) {
            return data.substr(bodyStart);
        }
    }
    return data;
}

/** 读指定格式（MIME，小写）；无该格式 / 打不开 ⇒ 空串（端口契约：空串不是错误） */
String php_drift_win_clipboard_read_format(String format) {
    const std::string fmt = lowerMime(std::string(format.data(), format.length()));
    if (!openClipboardWithRetry(8)) {
        return String("");
    }

    std::string out;
    if (fmt == "text/plain") {
        if (IsClipboardFormatAvailable(CF_UNICODETEXT)) {
            HANDLE handle = GetClipboardData(CF_UNICODETEXT);
            if (handle != NULL) {
                const wchar_t *text = (const wchar_t *)GlobalLock(handle);
                if (text != NULL) {
                    // CF_UNICODETEXT 保证 NUL 结尾 ⇒ 可以按 wcslen 取长
                    out = toUtf8(text, (int)wcslen(text));
                    GlobalUnlock(handle);
                }
            }
        }
    } else if (fmt == "text/html") {
        const UINT cf = htmlFormatId();
        if (cf != 0 && IsClipboardFormatAvailable(cf)) {
            HANDLE handle = GetClipboardData(cf);
            if (handle != NULL) {
                const SIZE_T size = GlobalSize(handle);
                const char *raw = (const char *)GlobalLock(handle);
                if (raw != NULL) {
                    // CF_HTML 是 NUL 结尾的字节块，GlobalSize 可能含结尾 NUL 与分配对齐的
                    // 多余字节 ⇒ 截到第一个 NUL（否则退化分支会把 \0/垃圾带进片段）。
                    std::string data(raw, size);
                    const size_t nul = data.find('\0');
                    if (nul != std::string::npos) {
                        data.resize(nul);
                    }
                    GlobalUnlock(handle);
                    out = extractCfHtmlFragment(data);
                }
            }
        }
    }

    CloseClipboard();
    return String(out.data(), out.size());
}

/** 剪贴板上可用的格式（MIME；顺序即软优先级：纯文本在前） */
Array php_drift_win_clipboard_formats() {
    Array out;
    if (!openClipboardWithRetry(8)) {
        return out;
    }

    zend_ulong index = 0;
    if (IsClipboardFormatAvailable(CF_UNICODETEXT)) {
        out.set((zend_ulong)index++, String("text/plain"));
    }
    const UINT cf = htmlFormatId();
    if (cf != 0 && IsClipboardFormatAvailable(cf)) {
        out.set((zend_ulong)index++, String("text/html"));
    }
    CloseClipboard();
    return out;
}

/**
 * 一次写多格式（MIME => 字节）；不支持的忽略，至少写进一种才 true。
 *
 * ★ 先 `EmptyClipboard()` 再连续 `SetClipboardData()`：前者清空旧格式并交出所有权，
 *   一次复制覆盖先前内容（系统语义）。某个格式失败只自己 `GlobalFree`（系统没接手
 *   的块还是我们的），不影响已写进的成功项。
 */
Bool php_drift_win_clipboard_write_formats(Array formats) {
    std::string text;
    std::string html;
    bool hasText = false;
    bool hasHtml = false;

    for (const auto &entry : formats) {
        String key = entry.key;
        String value = entry.value;
        const std::string mime = lowerMime(std::string(key.data(), key.length()));
        const std::string body(value.data(), value.length());
        if (mime == "text/plain") {
            text = body;
            hasText = true;
        } else if (mime == "text/html") {
            html = body;
            hasHtml = true;
        }
    }

    if (!hasText && !hasHtml) {
        return Bool(false);
    }
    if (!openClipboardWithRetry(8)) {
        return Bool(false);
    }
    if (!EmptyClipboard()) {
        CloseClipboard();
        return Bool(false);
    }

    bool wrote = false;
    if (hasText) {
        std::wstring wide = toWide(String(text));
        const SIZE_T bytes = (SIZE_T)(wide.size() + 1) * sizeof(wchar_t);
        HANDLE handle = GlobalAlloc(GMEM_MOVEABLE, bytes);
        if (handle != NULL) {
            void *locked = GlobalLock(handle);
            if (locked != NULL) {
                memcpy(locked, wide.c_str(), bytes);
                GlobalUnlock(handle);
                if (SetClipboardData(CF_UNICODETEXT, handle) != NULL) {
                    wrote = true;
                } else {
                    GlobalFree(handle);
                }
            } else {
                GlobalFree(handle);
            }
        }
    }
    if (hasHtml) {
        const UINT cf = htmlFormatId();
        if (cf != 0) {
            const std::string cfhtml = buildCfHtml(html);
            const SIZE_T bytes = (SIZE_T)cfhtml.size() + 1;
            HANDLE handle = GlobalAlloc(GMEM_MOVEABLE, bytes);
            if (handle != NULL) {
                void *locked = GlobalLock(handle);
                if (locked != NULL) {
                    memcpy(locked, cfhtml.c_str(), bytes);
                    GlobalUnlock(handle);
                    if (SetClipboardData(cf, handle) != NULL) {
                        wrote = true;
                    } else {
                        GlobalFree(handle);
                    }
                } else {
                    GlobalFree(handle);
                }
            }
        }
    }

    CloseClipboard();
    return Bool(wrote);
}
