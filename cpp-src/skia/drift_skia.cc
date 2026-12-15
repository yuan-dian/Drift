/**
 * Drift 的 Skia 光栅后端（§7.2 裁决 1 的第三个 `Canvas` 实现）。
 *
 * 与 PHP 的边界见 `cpp-src/drift_skia.stub.php`。本文件**只做三件事**：
 *   ① 建/释放离屏 Skia 画布（`SkBitmap` + `SkCanvas::MakeRasterDirectN32`）；
 *   ② 把 PHP 的绘制命令施加到画布上（矩形 / 圆角 / 描边 / 裁剪 / 平移 / 字形）；
 *   ③ 把画布像素取回成 RGBA 字节，交给平台壳的 present（Win32 / X11 共用这一份桥）。
 *
 * ★ **不建窗、不泵消息、不贴屏**：那三件是 `drift_win32.cc` 的职责。贴屏只有一处
 *   （§7.3 "present 是唯一跨边界的一次"），`WM_PAINT` 重贴缓存的逻辑因此不用重写。
 *
 * ★ **几何一律来自 PHP**：本文件不含任何排版逻辑 —— 段落的行基线、笔位都是
 *   `Paragraph` 算好后传进来的（§7.2 "画布只负责施加，不重算"）。若让 Skia 自己
 *   塑形，步进会换成 HarfBuzz 的度量，与 Drift 的度量对不上 ⇒ 断行/光标/命中全错。
 *   ⇒ 所以字形是**逐个**画的（每个都带 PHP 给的位置），不是"传一段文本让 Skia 排"。
 *
 * ★ **本后端不链 SkParagraph / SkUnicode / ICU**（M1 范围）：不需要 `icudtl.dat`，
 *   也不需要那 5 个注册表符号。真字体重排版（`SkiaTextMetricsProvider`）归 M4。
 *
 * ★ 字体分三层，**命中即停**：
 *   ① 可选包内字体：exe 旁 `fonts/` / `cpp/fonts/`，或 cwd 的 `cpp/fonts` / `fonts`。
 *      这是确定性路径 —— 跨机器像素一致、离线可用，但不是分发前提。
 *   ② 系统字体：Windows `C:\Windows\Fonts`，Linux `/usr/share/fonts` 等。
 *      默认路径；已知文件名直开（不扫整个目录，避免首帧被拖成黑窗），
 *      拉丁面缺字时按码点回退 CJK 面（否则中文全是豆腐块）。
 *   ③ 都找不到时 `drift_skia_font_ready()` 如实回答 false，让 PHP 侧记一条
 *      Diagnostic（否则现象是"矩形全对、字全没了"，看起来像排版 bug）。
 *
 * ★ 探针可用 `DRIFT_DISABLE_BUNDLED_FONTS=1` 屏蔽第 ① 层，单独验系统字体；
 *   `DRIFT_DISABLE_SYSTEM_FONTS=1` 屏蔽第 ② 层，单独验没有字体时的诊断行为。
 *   两个开关都不影响正常启动。
 */

#define NOMINMAX

#include <phpx.h>
#ifdef _WIN32
// ★ 必须在 phpx.h **之后**（与 drift_win32.cc 同序）：phpx.h 拉进来的
//   php_network.h 依赖 winsock2 的 `timeval`，而 windows.h 先到会把旧
//   winsock.h 带进来 ⇒ C2027 未定义类型 timeval（实测）。
#include <windows.h>
#endif

#include <cstdint>
#include <cstdio>
#include <cstdlib>
#include <cstring>
#include <map>
#include <memory>
#include <string>
#include <unordered_map>
#include <vector>
#ifndef _WIN32
#include <unistd.h>
#endif
#if defined(__APPLE__)
// macOS 没有 /proc/self/exe：定位当前可执行文件只能问 dyld。
#include <mach-o/dyld.h>
#endif

#include "include/core/SkBitmap.h"
#include "include/core/SkBlurTypes.h"
#include "include/core/SkCanvas.h"
#include "include/core/SkColor.h"
#include "include/core/SkFont.h"
#include "include/core/SkFontMgr.h"
#include "include/core/SkImage.h"
#include "include/core/SkImageInfo.h"
#include "include/core/SkMaskFilter.h"
#include "include/core/SkPaint.h"
#include "include/core/SkPath.h"
#include "include/core/SkPathBuilder.h"
#include "include/core/SkPixmap.h"
#include "include/core/SkRRect.h"
#include "include/core/SkRect.h"
#include "include/core/SkSurface.h"
#include "include/core/SkTextBlob.h"
#include "include/core/SkTileMode.h"
#include "include/core/SkTypeface.h"
#include "include/effects/SkGradient.h"
#include "include/effects/SkDashPathEffect.h"
#include "include/effects/SkImageFilters.h"
#include "include/ports/SkFontMgr_directory.h"
#include "include/ports/SkFontMgr_empty.h"

using namespace php;

namespace {

// ───────────────────────────────────────────────────────────── 句柄表 ──

/**
 * 一张离屏画布。`bitmap` 必须在 `canvas` 之前构造、之后析构 ——
 * `MakeRasterDirectN32` 是**直接指向** `bitmap` 的像素内存，不持有它。
 */
struct SkiaSlot {
    SkBitmap bitmap;
    std::unique_ptr<SkCanvas> canvas;
    // ★ P3 渐变/虚线：画布级的"当前画笔源"，由 set_gradient/set_dash 写入、
    //   各 draw 函数读取（§7.2 D2 表：渐变/虚线是 paint source 属性，不是新 draw 方法）。
    sk_sp<SkShader> shader;
    sk_sp<SkPathEffect> dash;
};

/** 句柄 → 槽位。句柄从 1 起（0 保留给"无效"），只增不减 ⇒ 不会复用到已释放的槽位 */
std::map<int, SkiaSlot *> g_slots;
int g_nextHandle = 1;

/**
 * 表面复用缓存（`26` §5.4 修法 3）：1 深，按尺寸命中。
 *
 * 稳态下每帧 create/destroy 同一尺寸 ⇒ `allocN32Pixels`（1280x800 时
 * 4 MB）的分配与首次触页全部省掉，只留画布状态复位 + clear 底色。
 * resize 中尺寸连变：每个 miss 帧照常分配，同时把上一个不同尺寸的
 * 缓存释放 —— 不多留内存，也不比现状慢。
 */
SkiaSlot *g_recycleSlot = nullptr;
int g_recycleW = 0;
int g_recycleH = 0;

SkiaSlot *slotFor(Int handle) {
    std::map<int, SkiaSlot *>::iterator it = g_slots.find((int)handle);
    return it == g_slots.end() ? NULL : it->second;
}

SkCanvas *canvasFor(Int handle) {
    SkiaSlot *slot = slotFor(handle);
    return slot == NULL ? NULL : slot->canvas.get();
}

/**
 * P3：把画布当前的 paint source（渐变 shader / 虚线 path effect）施加到一笔上。
 *
 * ★ 必须定义在匿名命名空间**内部**：三个 draw 函数也在这里面，而文件在
 *   `} // namespace` 之后只剩 `php_drift_skia_*` 导出函数（要按 C 名链接）⇒ 放在外面
 *   会变成另一个实体，编译期报 C2129「已声明但未定义」。
 * ★ 虚线只作用于描边（填充挂 path effect 无意义，Skia 下行为未定义）。
 */
static void applyPaintSource(SkiaSlot *slot, SkPaint *paint) {
    if (slot == NULL) {
        return;
    }
    if (slot->shader) {
        paint->setShader(slot->shader);
    }
    if (slot->dash && paint->getStyle() == SkPaint::kStroke_Style) {
        paint->setPathEffect(slot->dash);
    }
}

// ─────────────────────────────────────────────────────────────── 字体 ──

/** 可选的包内字体目录；只在用户显式附带字体包时才会命中。 */
const char *const kBundledFontDirs[] = { "cpp/fonts", "fonts" };

sk_sp<SkFontMgr> g_fontMgr;
sk_sp<SkTypeface> g_faceRegular;
sk_sp<SkTypeface> g_faceBold;
// 系统字体默认常是拉丁面（Segoe UI / DejaVu），中文会画成豆腐块；
// 单独留一条 CJK 回退面，按码点缺字时才用。
sk_sp<SkTypeface> g_faceCjk;
sk_sp<SkTypeface> g_faceCjkBold;
bool g_fontProbed = false;
bool g_fontReady = false;

/** 环境变量开关：只认 "1"，避免拼写差异把探针判据悄悄关掉。 */
bool envDisabled(const char *name) {
    const char *value = std::getenv(name);
    return value != NULL && std::strcmp(value, "1") == 0;
}

/**
 * exe 所在目录（**含尾部路径分隔符**）；取不到时返回空串。
 *
 * ★ Windows 用 `GetModuleFileNameA`（ANSI）而不是 `W`：`SkFontMgr_New_Custom_Directory`
 *   收的是 `const char*`，Windows 侧按 ANSI 代码页解析 ⇒ 两者编码口径一致。
 * ★ Linux 用 `/proc/self/exe`，语义与 Windows 侧一致（定位**当前 ELF**，不是 cwd）。
 */
#ifdef _WIN32
std::string exeDirA() {
    char buf[MAX_PATH * 4];
    DWORD n = GetModuleFileNameA(NULL, buf, (DWORD)sizeof(buf));
    if (n == 0 || n >= (DWORD)sizeof(buf)) {
        return std::string();
    }
    while (n > 0 && buf[n - 1] != '\\' && buf[n - 1] != '/') {
        n--;
    }
    return std::string(buf, (size_t)n);
}
#elif defined(__APPLE__)
std::string exeDirA() {
    // 先问长度再取：`_NSGetExecutablePath` 在缓冲不够时回填所需长度并返回 -1。
    uint32_t size = 0;
    _NSGetExecutablePath(nullptr, &size);
    if (size == 0 || size > 65536U) {
        return std::string();
    }
    std::string buf(size, '\0');
    if (_NSGetExecutablePath(&buf[0], &size) != 0) {
        return std::string();
    }
    // 回填的 size 含结尾 NUL；按第一个 NUL 截断成真正的路径。
    const size_t end = buf.find('\0');
    if (end == std::string::npos) {
        return std::string();
    }
    const size_t slash = buf.rfind('/', end);
    if (slash == std::string::npos) {
        return std::string();
    }
    // 含尾部 '/'，与 Windows 分支的语义一致（调用方直接拼文件名）。
    return buf.substr(0, slash + 1);
}
#else
std::string exeDirA() {
    char buf[4096];
    ssize_t n = readlink("/proc/self/exe", buf, sizeof(buf) - 1);
    if (n <= 0) {
        return std::string();
    }
    buf[n] = '\0';
    while (n > 0 && buf[n - 1] != '/') {
        n--;
    }
    return std::string(buf, (size_t)n);
}
#endif

/** 系统字体目录。用 Custom_Directory FontMgr 读文件，不新增 DirectWrite / fontconfig 链接依赖。 */
void addSystemFontDirs(std::string *out, int *count, int cap) {
#ifdef _WIN32
    char windowsDir[MAX_PATH];
    UINT n = GetSystemWindowsDirectoryA(windowsDir, (UINT)sizeof(windowsDir));
    if (n > 0 && n < sizeof(windowsDir) && *count < cap) {
        std::string dir(windowsDir);
        // GetSystemWindowsDirectoryA 在部分镜像上带尾分隔符；不去就会拼出 C:\\Windows\\Fonts。
        while (!dir.empty() && (dir.back() == '\\' || dir.back() == '/')) {
            dir.pop_back();
        }
        out[(*count)++] = dir + "\\Fonts";
    }
#else
    const char *fixed[] = {
        "/usr/share/fonts", "/usr/local/share/fonts",
        "/usr/share/fonts/truetype", "/usr/share/fonts/truetype/dejavu",
        "/usr/share/fonts/opentype",
#if defined(__APPLE__)
        "/System/Library/Fonts", "/Library/Fonts",
#endif
    };
    for (int i = 0; i < (int)(sizeof(fixed) / sizeof(fixed[0])) && *count < cap; i++) {
        out[(*count)++] = fixed[i];
    }
    const char *home = std::getenv("HOME");
    if (home != NULL && *home != '\0' && *count < cap) {
        out[(*count)++] = std::string(home) + "/.fonts";
        if (*count < cap) {
            out[(*count)++] = std::string(home) + "/.local/share/fonts";
        }
    }
#endif
}

/** 系统字体按 family 匹配；包名随平台不同，逐个试到命中为止。 */
sk_sp<SkTypeface> matchSystemFace(const sk_sp<SkFontMgr> &mgr, bool bold) {
    static const char *const families[] = {
        "sans-serif", "Arial", "Segoe UI", "DejaVu Sans", "Liberation Sans", "Noto Sans"
    };
    const SkFontStyle style = bold ? SkFontStyle::Bold() : SkFontStyle::Normal();
    for (int i = 0; i < (int)(sizeof(families) / sizeof(families[0])); i++) {
        sk_sp<SkTypeface> face = mgr->matchFamilyStyle(families[i], style);
        if (face) {
            return face;
        }
    }
    return nullptr;
}

/**
 * 按已知文件名直接开字体，绕开目录扫描。
 *
 * ★ 空 FontMgr 只负责 `makeFromFile`，不会先扫整个目录 —— 系统字体目录里往往
 *   几百个文件，冷盘上扫描会把首帧推后，用户看到的是"黑窗闪一下才出内容"。
 *   family 匹配在文件都没命中时才走慢路径（`SkFontMgr_New_Custom_Directory`）。
 */
sk_sp<SkTypeface> firstSystemFile(const sk_sp<SkFontMgr> &mgr, const std::string &dir,
                                  const char *const *names, int count) {
    for (int i = 0; i < count; i++) {
        sk_sp<SkTypeface> face = mgr->makeFromFile((dir + "/" + names[i]).c_str());
        if (face) {
            return face;
        }
    }
    return nullptr;
}

/** 跨多个系统目录找一个 CJK 回退面；每个目录都用空 FontMgr，不触发全目录扫描。 */
sk_sp<SkTypeface> firstSystemFileInDirs(const std::string *dirs, int dirCount,
                                        const char *const *names, int nameCount) {
    for (int i = 0; i < dirCount; i++) {
        sk_sp<SkFontMgr> mgr = SkFontMgr_New_Custom_Empty();
        sk_sp<SkTypeface> face = firstSystemFile(mgr, dirs[i], names, nameCount);
        if (face) {
            return face;
        }
    }
    return nullptr;
}

// ── 系统 CJK 回退面的候选文件名 ─────────────────────────────────────────
// ★ 提到 `ensureFont()` **外面**：包内字体命中时也要找这个面（见下）。
//   原来是 `ensureFont()` 里的局部 static，只有"主字体来自系统"那个分支用得到。
#ifdef _WIN32
static const char *const kCjkRegularFiles[] = {
    "msyh.ttc", "simsun.ttc", "simhei.ttf", "Deng.ttf"
};
static const char *const kCjkBoldFiles[] = {
    "msyhbd.ttc", "simhei.ttf", "Dengb.ttf"
};
#elif defined(__APPLE__)
static const char *const kCjkRegularFiles[] = {
    "PingFang.ttc", "STHeiti Light.ttc", "Hiragino Sans GB.ttc"
};
static const char *const kCjkBoldFiles[] = {
    "PingFang.ttc", "STHeiti Medium.ttc", "Hiragino Sans GB.ttc"
};
#else
static const char *const kCjkRegularFiles[] = {
    "NotoSansCJKsc-Regular.otf", "NotoSansCJK-Regular.ttc",
    "wqy-zenhei.ttc", "wqy-microhei.ttc", "DroidSansFallbackFull.ttf"
};
static const char *const kCjkBoldFiles[] = {
    "NotoSansCJKsc-Bold.otf", "NotoSansCJK-Bold.ttc",
    "wqy-zenhei.ttc", "wqy-microhei.ttc", "DroidSansFallbackFull.ttf"
};
#endif

/**
 * 系统 CJK 回退面 —— 与"主字体从哪来"无关，两个分支都要找。
 *
 * ★ 为什么包内字体命中时也要找：包内 Noto Sans SC 若做了**子集化**（只留常用字），
 *   生僻字在主面拿不到 glyph，全靠这个面兜底。**全字库时它是死权重** ——
 *   `drawGlyphs` 逐字先查 `latin`，全字库永不缺字 ⇒ 一次都用不到（零成本）。
 * ★ 用空 FontMgr + 已知文件名直开，不扫整个字体目录（Windows 有几百个字体文件）。
 * ★ `DRIFT_DISABLE_SYSTEM_FONTS` 一样管这里：禁了系统字体就不该有回退面。
 */
void ensureSystemCjkFallback() {
    if (envDisabled("DRIFT_DISABLE_SYSTEM_FONTS")) {
        return;
    }

    std::string dirs[10];
    int count = 0;
    addSystemFontDirs(dirs, &count, 10);

    // 先落局部再赋值：与 `ensureFont()` 里同一条纪律（避免属性直读被推成 Variant）。
    sk_sp<SkTypeface> regular = firstSystemFileInDirs(
        dirs, count, kCjkRegularFiles,
        (int)(sizeof(kCjkRegularFiles) / sizeof(kCjkRegularFiles[0])));
    sk_sp<SkTypeface> bold = firstSystemFileInDirs(
        dirs, count, kCjkBoldFiles,
        (int)(sizeof(kCjkBoldFiles) / sizeof(kCjkBoldFiles[0])));

    g_faceCjk = regular;
    g_faceCjkBold = bold;
}

/**
 * 懒加载字体，**只试一次**。包内字体优先，系统字体兜底；两者都可被探针单独关掉。
 *
 * ★ 包内路径仍按固定文件名精确匹配：它承担确定性渲染，不能让系统字体插队。
 * ★ 系统路径先按已知文件名直接开，再按 family 匹配 —— 后者只作兜底。
 *   `SkFontMgr_New_Custom_Directory` 对不存在的目录不返回 null，判据必须落在
 *   makeFromFile / matchFamilyStyle 的返回值上。
 * ★ **两个分支都会调 `ensureSystemCjkFallback()`**（2026-12-14）：包内字体是全字库时
 *   那个面用不到，但它让"包内换子集"成为纯资源替换 —— 不改这里的任何分支。
 */
void ensureFont() {
    if (g_fontProbed) {
        return;
    }
    g_fontProbed = true;

    std::string bundled[4];
    int bundledCount = 0;
    if (!envDisabled("DRIFT_DISABLE_BUNDLED_FONTS")) {
        const std::string exe = exeDirA();
        if (!exe.empty()) {
            bundled[bundledCount++] = exe + "fonts";
            bundled[bundledCount++] = exe + "cpp/fonts";
        }
        for (int i = 0; i < 2; i++) {
            bundled[bundledCount++] = kBundledFontDirs[i];
        }
        for (int i = 0; i < bundledCount; i++) {
            const std::string &dir = bundled[i];
            sk_sp<SkFontMgr> mgr = SkFontMgr_New_Custom_Directory(dir.c_str());
            if (!mgr) {
                continue;
            }
            sk_sp<SkTypeface> regular = mgr->makeFromFile((dir + "/NotoSansSC-Regular.ttf").c_str());
            if (!regular) {
                continue;
            }
            g_fontMgr = mgr;
            g_faceRegular = regular;
            g_faceBold = mgr->makeFromFile((dir + "/NotoSansSC-Bold.ttf").c_str());
            // ★ 包内字体命中**也**要找系统 CJK 面。
            //   全字库时它是死权重（`drawGlyphs` 逐字先查 `latin`，永不缺字 ⇒ 不切面）；
            //   一旦包内换成**子集**（只留常用字），生僻字就全靠这个面兜底。
            //   ★ 顺序在这里无所谓：面选择发生在 `drawGlyphs`，与本函数的加载顺序无关。
            ensureSystemCjkFallback();
            g_fontReady = true;
            return;
        }
    }

    if (envDisabled("DRIFT_DISABLE_SYSTEM_FONTS")) {
        return;
    }
    std::string systemDirs[10];
    int systemCount = 0;
    addSystemFontDirs(systemDirs, &systemCount, 10);
#ifdef _WIN32
    static const char *const regularFiles[] = {
        "segoeui.ttf", "arial.ttf", "calibri.ttf", "tahoma.ttf", "msyh.ttc"
    };
    static const char *const boldFiles[] = {
        "segoeuib.ttf", "arialbd.ttf", "calibrib.ttf", "tahomabd.ttf", "msyhbd.ttc"
    };
#else
    static const char *const regularFiles[] = {
        "DejaVuSans.ttf", "LiberationSans-Regular.ttf", "NotoSans-Regular.ttf",
        "NotoSansCJK-Regular.ttc", "Arial.ttf"
    };
    static const char *const boldFiles[] = {
        "DejaVuSans-Bold.ttf", "LiberationSans-Bold.ttf", "NotoSans-Bold.ttf",
        "NotoSansCJK-Bold.ttc", "Arial_Bold.ttf"
    };
#endif
    for (int i = 0; i < systemCount; i++) {
        // 快路径：空 FontMgr + 已知文件名直开，不扫描整个系统字体目录。
        sk_sp<SkFontMgr> mgr = SkFontMgr_New_Custom_Empty();
        sk_sp<SkTypeface> regular = firstSystemFile(
            mgr, systemDirs[i], regularFiles,
            (int)(sizeof(regularFiles) / sizeof(regularFiles[0])));
        sk_sp<SkTypeface> bold = regular
            ? firstSystemFile(mgr, systemDirs[i], boldFiles,
                              (int)(sizeof(boldFiles) / sizeof(boldFiles[0])))
            : nullptr;

        // 慢路径：已知文件一个都不在，才扫目录按 family 匹配（可能是定制字体目录）。
        if (!regular) {
            mgr = SkFontMgr_New_Custom_Directory(systemDirs[i].c_str());
            if (!mgr) {
                continue;
            }
            regular = matchSystemFace(mgr, false);
            bold = regular ? matchSystemFace(mgr, true) : nullptr;
        }
        if (!regular) {
            continue;
        }
        g_fontMgr = mgr;
        g_faceRegular = regular;
        g_faceBold = bold ? bold : regular;
        // 与包内分支共用同一个探测（见 `ensureSystemCjkFallback` 的 docblock）。
        ensureSystemCjkFallback();
        g_fontReady = true;
        return;
    }
}
/** 码点 → UTF-8（`drawString` 收 UTF-8，不是码点） */
size_t encodeUtf8(uint32_t cp, char out[4]) {
    if (cp < 0x80u) {
        out[0] = (char)cp;
        return 1;
    }
    if (cp < 0x800u) {
        out[0] = (char)(0xC0u | (cp >> 6));
        out[1] = (char)(0x80u | (cp & 0x3Fu));
        return 2;
    }
    if (cp < 0x10000u) {
        out[0] = (char)(0xE0u | (cp >> 12));
        out[1] = (char)(0x80u | ((cp >> 6) & 0x3Fu));
        out[2] = (char)(0x80u | (cp & 0x3Fu));
        return 3;
    }
    out[0] = (char)(0xF0u | (cp >> 18));
    out[1] = (char)(0x80u | ((cp >> 12) & 0x3Fu));
    out[2] = (char)(0x80u | ((cp >> 6) & 0x3Fu));
    out[3] = (char)(0x80u | (cp & 0x3Fu));
    return 4;
}

}   // namespace

// ★★ **C2129（只在这里会踩）**：上面匿名命名空间里的 static helper
//    （如 `applyPaintSource()`，其 docblock 有详细说明）**定义必须留在 NS 内**。
//    本行之后只剩 `php_drift_skia_*` 导出函数 —— 它们要按 **C 名**链接
//    （PHP 扩展 ABI 不认 C++ mangling）⇒ 若把 NS 内 forward-declare 的
//    static helper 的定义放到这里，会变成"另一个实体"，编译期报
//    **C2129「已声明但未定义」**。
//    ⇒ 加 helper 时的判据：**它被 NS 内的 draw 函数调用 ⇒ 定义也住 NS 内**。
//    （`docs/reference/aot-constraints.md` §6 有这三条错误码的速查表。）

// ══════════════════════════════════════════════════════════ 画布生命周期 ══

Int php_drift_skia_canvas_create(Int width, Int height, Int backgroundRgba) {
    int w = (int)width;
    int h = (int)height;
    if (w <= 0 || h <= 0) {
        return (Int)0;   // 0 尺寸窗口（最小化）不是错误，只是没有可画的东西
    }
    // 字体在**建画布时**探测，不等首笔 drawGlyph：系统字体目录扫描在冷盘/托管
    // runner 上可能慢过首帧 ⇒ 首帧先把空白贴出去，探针抓到的就是白窗。
    ensureFont();

    SkiaSlot *slot = nullptr;
    // ★★ 不透明位由**底色 alpha** 决定（不新增参数）：`a == 255` ⇒ 这扇窗本来就全不
    //   透明，`isOpaque = true` 让位图元数据如实（也少一层 dst alpha 混合的可能）。
    //   底色带 alpha ⇒ `isOpaque = false`。
    // ★ **承重的不是这个 flag，而是 `clear()` 的底色**：`MakeRasterDirectN32` 建的画布
    //   是 `N32Premul`（不是 `N32Opaque`）⇒ 混合与 alpha 写入行为**与 flag 无关**；
    //   底色 `a < 255` 时 `clear()`（= `drawColor(kSrc)`）就把半透明**预乘**写进去了。
    //   翻 flag 是为了**元数据诚实**：位图声明不透明却装着 alpha，将来任何走
    //   `bitmap.isOpaque()` 快路径的读取（`readPixels` 转换、`eraseColor`）都会算错。
    const uint32_t bg = (uint32_t)backgroundRgba;
    const bool opaque = ((bg >> 24) & 0xFFu) == 0xFFu;

    if (g_recycleSlot != nullptr && g_recycleW == w && g_recycleH == h
        && g_recycleSlot->bitmap.isOpaque() == opaque) {
        // ★ 复用条件必须带 `isOpaque` 一致：flag 是分配时定的，复用错就是元数据撒谎。
        // ★ 命中复用缓存：bitmap 与 canvas 都活着，只把画布状态复位成"新画布"：
        //   restoreToCount(1) 兜住上一帧可能漏出的 save/clip（正常应已平衡）；
        //   resetMatrix 把 CTM 还原成创建时的单位矩阵（光栅 direct 的初态）。
        slot = g_recycleSlot;
        g_recycleSlot = nullptr;
        slot->canvas->restoreToCount(1);
        slot->canvas->resetMatrix();
    } else {
        slot = new SkiaSlot();
        slot->bitmap.allocN32Pixels(w, h, opaque);
        if (slot->bitmap.getPixels() == NULL) {
            delete slot;
            return (Int)0;
        }

        slot->canvas = SkCanvas::MakeRasterDirectN32(
            w,
            h,
            (SkPMColor *)slot->bitmap.getPixels(),
            slot->bitmap.rowBytes()
        );
        if (!slot->canvas) {
            delete slot;
            return (Int)0;
        }
    }

    // 必须清底色：bitmap 初值不确定，不清的话窗口会是黑的/花的，而布局与绘制全对
    // ⇒ 现象像"渲染没跑"（`RasterCanvas` 在 PHP 侧踩过同款，见 Win32RasterSurface）。
    // ★★ 底色带 alpha 时，**这一行就是逐像素透明的唯一来源**：`clear()` 等价于
    //   `drawColor(color, kSrc)` ⇒ 直接把半透明（预乘后的）值写进去，不与任何东西
    //   混合。应用没画到的像素就保留这个 alpha，壳走 `UpdateLayeredWindow` 时生效。
    slot->canvas->clear((SkColor)(uint32_t)backgroundRgba);

    int handle = g_nextHandle++;
    g_slots[handle] = slot;
    return (Int)handle;
}

void php_drift_skia_canvas_destroy(Int canvas) {
    std::map<int, SkiaSlot *>::iterator it = g_slots.find((int)canvas);
    if (it == g_slots.end()) {
        return;   // 对 0 与未知句柄幂等
    }
    // ★ 不进 delete，进复用缓存：下一帧同尺寸 create 直接取走（`26` §5.4 修法 3）。
    //   缓存只留 1 个 —— 已有不同尺寸的占用就先释放它。
    if (g_recycleSlot != nullptr) {
        delete g_recycleSlot;
    }
    g_recycleSlot = it->second;
    g_recycleW = it->second->bitmap.width();
    g_recycleH = it->second->bitmap.height();
    g_slots.erase(it);
}

// ══════════════════════════════════════════════════════════════ 裁剪 ══

/**
 * ★ `pushClip` = `save()` + `clipRect()`，`popClip` = `restore()`。
 *
 *   这不是"多用了一次 save" —— Skia 的裁剪**是 save 状态的一部分**，不先 save
 *   就没法撤销。而 PHP 侧的调用约定是 `pushClip → save → translate → … →
 *   restore → popClip`（`RenderTextField::paint`），两侧配对后栈深正好平衡。
 *
 * ★ 裁剪**不做抗锯齿**（`doAntiAlias = false`）：溢出裁剪要的是"画不出去"，
 *   软边会让"边界上一个像素的半透明残留"出现在溢出检测的截图里。
 */
void php_drift_skia_push_clip(Int canvas, Float x, Float y, Float w, Float h) {
    SkCanvas *c = canvasFor(canvas);
    if (c == NULL) {
        return;
    }
    c->save();
    c->clipRect(SkRect::MakeXYWH((SkScalar)x, (SkScalar)y, (SkScalar)w, (SkScalar)h), false);
}

void php_drift_skia_pop_clip(Int canvas) {
    SkCanvas *c = canvasFor(canvas);
    if (c != NULL) {
        c->restore();
    }
}

// ════════════════════════════════════════════════════════════ 变换（A1c）══
//
// ★ 为什么这里需要 save/restore/concat（推翻"变换全在 PHP 侧"的老裁决）：
//   见 `drift_skia.stub.php` 的对应段落 —— 一句话，**文字的变换只能靠 CTM**，
//   `draw_paragraph` 只收 (x, y)，字号与字形位图在 C++ 侧决定。

void php_drift_skia_save(Int canvas) {
    SkCanvas *c = canvasFor(canvas);
    if (c != NULL) {
        c->save();
    }
}

void php_drift_skia_restore(Int canvas) {
    SkCanvas *c = canvasFor(canvas);
    if (c != NULL) {
        c->restore();
    }
}

void php_drift_skia_translate(Int canvas, Float dx, Float dy) {
    SkCanvas *c = canvasFor(canvas);
    if (c != NULL) {
        c->translate((SkScalar)dx, (SkScalar)dy);
    }
}

// ★ 形参不叫 a/b/c/d：`c` 会与局部的 SkCanvas* 撞名（C2129 那类"重定义"很难看懂）。
// ★ `setAll` 的行优先参数序是 [scaleX skewX transX / skewY scaleY transY / persp]，
//   与本项目的 `x' = a·x + c·y + tx` 对应关系是 skewX=c、skewY=b —— 写反了画出来是
//   "转反了"，而数值上每个分量都"看起来对"。
void php_drift_skia_concat(
    Int canvas,
    Float ma,
    Float mb,
    Float mc,
    Float md,
    Float mtx,
    Float mty
) {
    SkCanvas *cv = canvasFor(canvas);
    if (cv == NULL) {
        return;
    }
    SkMatrix m;
    m.setAll(
        (SkScalar)ma,
        (SkScalar)mc,
        (SkScalar)mtx,
        (SkScalar)mb,
        (SkScalar)md,
        (SkScalar)mty,
        0,
        0,
        SK_Scalar1
    );
    cv->concat(m);
}

// ════════════════════════════════════════════════════════════════ 绘制 ══

void php_drift_skia_draw_rect(
    Int canvas,
    Float x,
    Float y,
    Float w,
    Float h,
    Float radius,
    Int rgba,
    Bool stroke,
    Float strokeWidth
) {
    SkiaSlot *slot = slotFor(canvas);
    SkCanvas *c = slot == NULL ? NULL : slot->canvas.get();
    if (c == NULL || w <= 0.0 || h <= 0.0) {
        return;
    }

    SkPaint paint;
    paint.setAntiAlias(true);
    // `Color::toArgb()` 的 0xAARRGGBB 就是 SkColor 的布局，直接喂
    paint.setColor((SkColor)(uint32_t)rgba);
    if ((bool)stroke) {
        paint.setStyle(SkPaint::kStroke_Style);
        paint.setStrokeWidth((SkScalar)strokeWidth);
    } else {
        paint.setStyle(SkPaint::kFill_Style);
    }
    // ★ P3：渐变/虚线是 paint source，画布级当前源由 set_gradient/set_dash 写入
    applyPaintSource(slot, &paint);

    const SkRect rect = SkRect::MakeXYWH((SkScalar)x, (SkScalar)y, (SkScalar)w, (SkScalar)h);
    if (radius > 0.0) {
        c->drawRRect(SkRRect::MakeRectXY(rect, (SkScalar)radius, (SkScalar)radius), paint);
    } else {
        c->drawRect(rect, paint);
    }
}

void php_drift_skia_draw_ellipse(
    Int canvas,
    Float x,
    Float y,
    Float w,
    Float h,
    Int rgba,
    Bool stroke,
    Float strokeWidth
) {
    SkiaSlot *slot = slotFor(canvas);
    SkCanvas *c = slot == NULL ? NULL : slot->canvas.get();
    if (c == NULL || w <= 0.0 || h <= 0.0) {
        return;
    }

    SkPaint paint;
    paint.setAntiAlias(true);
    // `Color::toArgb()` 的 0xAARRGGBB 就是 SkColor 的布局，直接喂
    paint.setColor((SkColor)(uint32_t)rgba);
    if ((bool)stroke) {
        paint.setStyle(SkPaint::kStroke_Style);
        paint.setStrokeWidth((SkScalar)strokeWidth);
    } else {
        paint.setStyle(SkPaint::kFill_Style);
    }
    applyPaintSource(slot, &paint);

    c->drawOval(SkRect::MakeXYWH((SkScalar)x, (SkScalar)y, (SkScalar)w, (SkScalar)h), paint);
}

void php_drift_skia_draw_line(
    Int canvas,
    Float x1,
    Float y1,
    Float x2,
    Float y2,
    Int rgba,
    Float strokeWidth
) {
    SkiaSlot *slot = slotFor(canvas);
    SkCanvas *c = slot == NULL ? NULL : slot->canvas.get();
    if (c == NULL) {
        return;
    }

    SkPaint paint;
    paint.setAntiAlias(true);
    paint.setColor((SkColor)(uint32_t)rgba);
    // 线段只支持描边（Paint::Fill 在 PHP 侧已响亮失败）；宽度口径与
    // draw_rect 的 strokeWidth 一致：逻辑像素，不乘 dpr。
    paint.setStyle(SkPaint::kStroke_Style);
    paint.setStrokeWidth((SkScalar)strokeWidth);
    applyPaintSource(slot, &paint);

    c->drawLine((SkScalar)x1, (SkScalar)y1, (SkScalar)x2, (SkScalar)y2, paint);
}

// ── P4：Optional / Extended 复合 op（drawPath / drawImage / drawShadow / pushLayer / pushClipPath）──

/**
 * 从 PHP 打包的字节流重建一条 SkPath。
 *
 * ★ 打包格式（PHP 侧 `SkiaCanvas::packPath` 约定）：`verbs` 每命令 1 字节
 *   （MOVE=1 / LINE=2 / QUAD=3 / CLOSE=4 / CUBIC=5），`coords` 每命令 6 个
 *   little-endian IEEE754 float（x1,y1,x2,y2,x3,y3，24 字节；短命令空槽为 0）
 *   —— 与 x64 原生 float 同字节序，memcpy 即可。不引数组参数进 ABI
 *   （本桥 ABI 只认标量 + string，见 stub 头）。
 * ★ 本仓 Skia 剥掉了 `SkPath` 的构造方法，路径必须用 `SkPathBuilder` 拼，再
 *   `detach()` 成 `SkPath`（Skia 新版的硬约束，不是我们加的）。
 */
static SkPath buildSkPath(const char *verbs, const char *coords, int count) {
    SkPathBuilder builder;
    for (int i = 0; i < count; i++) {
        unsigned char verb = (unsigned char)verbs[i];
        float f[6];
        memcpy(f, coords + (size_t)i * 24u, 24u);
        switch (verb) {
            case 1: builder.moveTo((SkScalar)f[0], (SkScalar)f[1]); break;
            case 2: builder.lineTo((SkScalar)f[0], (SkScalar)f[1]); break;
            case 3: builder.quadTo((SkScalar)f[0], (SkScalar)f[1], (SkScalar)f[2], (SkScalar)f[3]); break;
            case 4: builder.close(); break;
            case 5: builder.cubicTo((SkScalar)f[0], (SkScalar)f[1], (SkScalar)f[2], (SkScalar)f[3], (SkScalar)f[4], (SkScalar)f[5]); break;
            default: break;
        }
    }
    return builder.detach();
}

/**
 * P4 · 矢量路径填充 / 描边。坐标已是设备像素（PHP 侧按 toDevice 同变换）；
 * 渐变 / 虚线走画布级 source（与 draw_rect 同纪律）。
 */
Int php_drift_skia_draw_path(
    Int canvas,
    Int count,
    String verbs,
    String coords,
    Int rgba,
    Bool stroke,
    Float strokeWidth
) {
    SkiaSlot *slot = slotFor(canvas);
    SkCanvas *c = slot == NULL ? NULL : slot->canvas.get();
    if (c == NULL || (int)count <= 0) {
        return 0;
    }

    SkPath path = buildSkPath(verbs.data(), coords.data(), (int)count);
    // 诊断：pts<=0 说明 C++ 没从字节流重建出几何（PHP 侧已验证字节流正确），
    // 那问题在 buildSkPath 内部。点数正常却无墨则是 paint / 变换问题。
    const int pts = path.countPoints();

    SkPaint paint;
    paint.setAntiAlias(true);
    paint.setColor((SkColor)(uint32_t)rgba);
    if ((bool)stroke) {
        paint.setStyle(SkPaint::kStroke_Style);
        paint.setStrokeWidth((SkScalar)strokeWidth);
    } else {
        paint.setStyle(SkPaint::kFill_Style);
    }
    applyPaintSource(slot, &paint);

    c->drawPath(path, paint);
    return pts;
}

/**
 * P4 · 图像。像素只在上传时过桥一次，之后按身份画（见下）。
 */
// ── 图像身份缓存 ───────────────────────────────────────────────────────────
// 同一 `ImageHandle` 在滚动列表里每帧被画一次：旧路径每次 `RasterFromPixmapCopy`
// （整幅拷贝 + unpremul→premul 转换）+ 4MB 字节串过桥。像素不可变 ⇒ 按 id 缓存
// `SkImage`，命中时只传几何。
//
// ★ 上限按字节（64MB）与条数（64）双封顶：大图与小图标混用，单看条数会爆内存。
// ★ 淘汰按最近使用：跨帧重新命中的图不该被本帧新图挤掉。
struct CachedImage {
    sk_sp<SkImage> image;
    size_t bytes;
    uint64_t lastUse;
};

// `static` ⇒ 内部链接：不进全局符号表，语义等同放匿名命名空间。
static std::unordered_map<int, CachedImage> g_images;
static size_t g_imageBytes = 0;
static uint64_t g_imageTick = 0;
const size_t kImageBytesMax = 64u * 1024u * 1024u;
const size_t kImageEntriesMax = 64u;

static void evictImages(size_t incoming, int keepId) {
    while (!g_images.empty()
           && (g_imageBytes + incoming > kImageBytesMax
               || g_images.size() >= kImageEntriesMax)) {
        std::unordered_map<int, CachedImage>::iterator victim = g_images.end();
        for (std::unordered_map<int, CachedImage>::iterator it = g_images.begin();
             it != g_images.end(); ++it) {
            if (it->first == keepId) {
                continue;
            }
            if (victim == g_images.end() || it->second.lastUse < victim->second.lastUse) {
                victim = it;
            }
        }
        if (victim == g_images.end()) {
            return;   // 只剩刚要保留的那一条
        }
        g_imageBytes -= victim->second.bytes;
        g_images.erase(victim);
    }
}

void php_drift_skia_image_upload(Int id, String rgba, Int w, Int h) {
    const int iw = (int)w;
    const int ih = (int)h;
    if (iw <= 0 || ih <= 0) {
        return;
    }
    const size_t need = (size_t)iw * (size_t)ih * 4u;
    if ((size_t)rgba.length() < need) {
        return;   // 像素数不足 ⇒ 整幅错位（与 ImageHandle 构造期校验同判据）
    }

    std::unordered_map<int, CachedImage>::iterator found = g_images.find((int)id);
    if (found != g_images.end()) {
        found->second.lastUse = ++g_imageTick;
        return;
    }

    SkImageInfo info = SkImageInfo::Make(iw, ih, kRGBA_8888_SkColorType, kUnpremul_SkAlphaType);
    SkPixmap pixmap(info, rgba.data(), (size_t)iw * 4u);
    sk_sp<SkImage> img = SkImages::RasterFromPixmapCopy(pixmap);
    if (!img) {
        return;
    }

    evictImages(need, (int)id);
    CachedImage entry;
    entry.image = img;
    entry.bytes = need;
    entry.lastUse = ++g_imageTick;
    g_images[(int)id] = entry;
    g_imageBytes += need;
}

Bool php_drift_skia_draw_image(
    Int canvas,
    Int id,
    Float sx, Float sy, Float sw, Float sh,
    Float dx, Float dy, Float dw, Float dh,
    Bool hasSrc
) {
    SkCanvas *c = canvasFor(canvas);
    if (c == NULL) {
        return (Bool)false;
    }
    std::unordered_map<int, CachedImage>::iterator found = g_images.find((int)id);
    if (found == g_images.end()) {
        return (Bool)false;   // 未上传：调用方 upload 后重试
    }
    found->second.lastUse = ++g_imageTick;

    SkRect dst = SkRect::MakeXYWH((SkScalar)dx, (SkScalar)dy, (SkScalar)dw, (SkScalar)dh);
    if ((bool)hasSrc) {
        SkRect src = SkRect::MakeXYWH((SkScalar)sx, (SkScalar)sy, (SkScalar)sw, (SkScalar)sh);
        c->drawImageRect(found->second.image.get(), src, dst, SkSamplingOptions(), nullptr,
                         SkCanvas::kFast_SrcRectConstraint);
    } else {
        c->drawImageRect(found->second.image.get(), dst, SkSamplingOptions(), nullptr);
    }
    return (Bool)true;
}

// ── 软阴影遮罩缓存 ─────────────────────────────────────────────────────────
// 真机量到：8 次 drawShadow/帧 合计 1.56ms，占 paint 段 33%（`dev/bench` M4 的
// `op:shadow`）。每次调用都 `MakeBlur` + `drawPath` ⇒ **对同一张卡片每帧重做一次
// 完整高斯模糊**。模糊结果只是 `(w, h, radius, sigma, color)` 的函数，与帧无关。
//
// ★ 缓存的是**已着色**的 premul 图像，不是 alpha 遮罩：图像给像素、画笔不参与
//   混合 ⇒ 不依赖 alpha-only 图像的取色语义。视觉等价，模糊尾巴取整最多差 1/255。
// ★ 只缓存 blur > 0 的：硬边阴影是一次矩形填充，查缓存反而更贵。
// ★ 上限按**字节**算不按条数：卡片尺寸差得远，按条数会在大卡片上爆内存；淘汰按
//   最近使用（LRU），循环工作集大于容量时 FIFO 会每帧全部 miss。
struct ShadowMaskKey {
    int32_t w;
    int32_t h;
    uint32_t radiusBits;
    uint32_t sigmaBits;
    uint32_t color;

    bool operator==(const ShadowMaskKey &other) const {
        return w == other.w && h == other.h
            && radiusBits == other.radiusBits
            && sigmaBits == other.sigmaBits
            && color == other.color;
    }
};

struct ShadowMask {
    ShadowMaskKey key;
    sk_sp<SkImage> image;
    uint64_t lastUsed;
};

// 渲染在主线程；这个缓存不跨线程共享（改多线程渲染时要加锁或按线程分表）。
std::vector<ShadowMask> g_shadowMasks;
size_t g_shadowMaskBytes = 0;
uint64_t g_shadowClock = 0;
const size_t kShadowMaskBytesMax = 16u * 1024u * 1024u;

/**
 * 键用位模式而不是 `%.3f` 字符串：float 量化会碰撞、每帧一次 snprintf 也白花。
 * Skia 的 SkScalar 是 float；若哪天改成 double，这里会先被 static_assert 拦下。
 */
static ShadowMaskKey shadowMaskKey(int iw, int ih, SkScalar radius, SkScalar sigma, SkColor color) {
    static_assert(sizeof(SkScalar) == sizeof(uint32_t), "SkScalar 不是 32 位浮点");
    ShadowMaskKey key;
    key.w = iw;
    key.h = ih;
    std::memcpy(&key.radiusBits, &radius, sizeof key.radiusBits);
    std::memcpy(&key.sigmaBits, &sigma, sizeof key.sigmaBits);
    key.color = (uint32_t)color;
    return key;
}

static size_t shadowMaskBytes(const sk_sp<SkImage> &image) {
    return (size_t)image->width() * (size_t)image->height() * 4u;
}

/** 超预算或超条数时逐出**最久未用**的一条：循环工作集大于容量时 FIFO 会每帧全 miss */
static void evictShadowMasks(size_t incoming) {
    while (!g_shadowMasks.empty()
           && (g_shadowMaskBytes + incoming > kShadowMaskBytesMax || g_shadowMasks.size() >= 32u)) {
        size_t victim = 0;
        for (size_t i = 1; i < g_shadowMasks.size(); i++) {
            if (g_shadowMasks[i].lastUsed < g_shadowMasks[victim].lastUsed) {
                victim = i;
            }
        }
        g_shadowMaskBytes -= shadowMaskBytes(g_shadowMasks[victim].image);
        g_shadowMasks.erase(
            g_shadowMasks.begin() + static_cast<std::vector<ShadowMask>::difference_type>(victim)
        );
    }
}

/** 把「圆角矩形 + 高斯模糊 + 着色」烘成一张 `(iw+2·pad) × (ih+2·pad)` 的 premul 图 */
static sk_sp<SkImage> buildShadowMask(
    int iw, int ih, SkScalar radius, SkScalar sigma, int pad, SkColor color
) {
    SkImageInfo info = SkImageInfo::MakeN32Premul(iw + pad * 2, ih + pad * 2);
    sk_sp<SkSurface> surface = SkSurfaces::Raster(info);
    if (surface == nullptr) {
        return nullptr;
    }
    SkCanvas *sc = surface->getCanvas();
    sc->clear(SK_ColorTRANSPARENT);

    SkPaint paint;
    paint.setAntiAlias(true);
    paint.setColor(color);
    paint.setMaskFilter(SkMaskFilter::MakeBlur(kNormal_SkBlurStyle, sigma));

    SkRect r = SkRect::MakeXYWH((SkScalar)pad, (SkScalar)pad, (SkScalar)iw, (SkScalar)ih);
    if (radius > 0.0f) {
        sc->drawRRect(SkRRect::MakeRectXY(r, radius, radius), paint);
    } else {
        sc->drawRect(r, paint);
    }
    return surface->makeImageSnapshot();
}

/**
 * 不缓存的画法：`MakeBlur` + `drawPath`，每帧重做一次完整高斯模糊。
 * 两条用途：① 探针 A/B（同一份二进制，避开机器状态漂移）；② 缓存建不出来时的退化。
 */
static void drawShadowDirect(
    SkCanvas *c, SkScalar x, SkScalar y, SkScalar w, SkScalar h,
    SkColor color, SkScalar radius, SkScalar dx, SkScalar dy, SkScalar sigma
) {
    SkRect r = SkRect::MakeXYWH(x + dx, y + dy, w, h);
    SkPathBuilder builder;
    if (radius > 0.0f) {
        builder.addRRect(SkRRect::MakeRectXY(r, radius, radius));
    } else {
        builder.addRect(r);
    }
    SkPath path = builder.detach();

    SkPaint paint;
    paint.setAntiAlias(true);
    paint.setColor(color);
    paint.setMaskFilter(SkMaskFilter::MakeBlur(kNormal_SkBlurStyle, sigma));
    c->drawPath(path, paint);
}

/** 探针开关：`DRIFT_NO_SHADOW_CACHE=1` ⇒ 退回不缓存的画法（量前后对照用） */
static bool shadowCacheOff() {
    static int cached = -1;
    if (cached < 0) {
        const char *v = getenv("DRIFT_NO_SHADOW_CACHE");
        cached = (v != NULL && v[0] == '1') ? 1 : 0;
    }
    return cached == 1;
}

/**
 * P4 · 阴影（投影形状的几何 + 偏移 + 模糊 + 浓度）。
 *
 * ★ 实现：在被投影位置画一个带模糊 mask filter 的圆角矩形，填充阴影色 ——
 *   Skia 没有独立的"画阴影"原语，模糊的实心形状就是软阴影。blur=0 ⇒ 关掉
 *   mask filter（硬边阴影，等价于偏移的不透明矩形）。
 * ★ 坐标已是设备像素（PHP 侧按 toDevice 同变换把 rect 转设备）。
 * ★ 软阴影走**遮罩缓存**（见上）：模糊结果只取决于 `(w, h, radius, blur, color)`，
 *   而 UI 里的卡片每帧都是同一张 —— 不缓存就是每帧对同一形状重做一次高斯模糊。
 */
void php_drift_skia_draw_shadow(
    Int canvas,
    Float x, Float y, Float w, Float h,
    Int argb, Float radius, Float dx, Float dy, Float blur
) {
    SkiaSlot *slot = slotFor(canvas);
    SkCanvas *c = slot == NULL ? NULL : slot->canvas.get();
    if (c == NULL || w <= 0.0 || h <= 0.0) {
        return;
    }

    const SkColor color = (SkColor)(uint32_t)argb;

    // 硬边：一次圆角矩形填充，比"查缓存 + 采样一张图"还便宜 ⇒ 不进缓存
    if (blur <= 0.0) {
        SkPaint flat;
        flat.setAntiAlias(true);
        flat.setColor(color);
        SkRect fr = SkRect::MakeXYWH((SkScalar)(x + dx), (SkScalar)(y + dy), (SkScalar)w, (SkScalar)h);
        if (radius > 0.0) {
            c->drawRRect(SkRRect::MakeRectXY(fr, (SkScalar)radius, (SkScalar)radius), flat);
        } else {
            c->drawRect(fr, flat);
        }
        return;
    }

    const float sigma = (SkScalar)(blur * 0.5f);

    if (shadowCacheOff()) {
        drawShadowDirect(c, (SkScalar)x, (SkScalar)y, (SkScalar)w, (SkScalar)h,
                         color, (SkScalar)radius, (SkScalar)dx, (SkScalar)dy, (SkScalar)sigma);
        return;
    }

    // 模糊外扩 ≈ 3σ = 1.5·blur；留 4σ + 3 保证尾巴不被缓存边界裁掉（裁掉的是可见的硬边）
    const int pad = (int)((SkScalar)blur * 2.0f) + 3;
    const int iw = (int)((SkScalar)w + 0.5f);
    const int ih = (int)((SkScalar)h + 0.5f);
    if (iw <= 0 || ih <= 0) {
        return;
    }

    const ShadowMaskKey key = shadowMaskKey(iw, ih, (SkScalar)radius, sigma, color);

    // 单张就超过总预算 ⇒ 干脆不缓存：否则每次插入都把缓存清空（抖动），
    //   还不如每帧直接画一次 —— 反正这一张也放不下第二张。
    const size_t bytes = (size_t)(iw + pad * 2) * (size_t)(ih + pad * 2) * 4u;
    if (bytes > kShadowMaskBytesMax) {
        drawShadowDirect(c, (SkScalar)x, (SkScalar)y, (SkScalar)w, (SkScalar)h,
                         color, (SkScalar)radius, (SkScalar)dx, (SkScalar)dy, (SkScalar)sigma);
        return;
    }

    sk_sp<SkImage> mask;
    for (size_t i = 0; i < g_shadowMasks.size(); i++) {
        if (g_shadowMasks[i].key == key) {
            mask = g_shadowMasks[i].image;
            g_shadowMasks[i].lastUsed = ++g_shadowClock;
            break;
        }
    }
    if (mask == nullptr) {
        mask = buildShadowMask(iw, ih, (SkScalar)radius, sigma, pad, color);
        if (mask == nullptr) {
            // 建不出离屏表面（内存/尺寸极端）⇒ 这一帧按老路画，不丢阴影
            drawShadowDirect(c, (SkScalar)x, (SkScalar)y, (SkScalar)w, (SkScalar)h,
                             color, (SkScalar)radius, (SkScalar)dx, (SkScalar)dy, (SkScalar)sigma);
            return;
        }
        evictShadowMasks(bytes);
        ShadowMask entry;
        entry.key = key;
        entry.image = mask;
        entry.lastUsed = ++g_shadowClock;
        g_shadowMasks.push_back(entry);
        g_shadowMaskBytes += bytes;
    }

    // 图像给像素、画笔不参与混合（像素里已经是 premul 的阴影色）。
    // blit 位置可能是小数；默认 nearest 会让滚动/动画里的阴影边缘跳像素，必须线性采样。
    const SkSamplingOptions sampling(SkFilterMode::kLinear, SkMipmapMode::kNone);
    c->drawImage(
        mask,
        (SkScalar)(x + dx) - (SkScalar)pad,
        (SkScalar)(y + dy) - (SkScalar)pad,
        sampling,
        nullptr
    );
}

/**
 * P4 · 压入合成层（整体不透明度 0..1）。Skia 的 `saveLayerAlpha` 把层内累积结果
 *   按 alpha 合成到下层；与 `popLayer()`（canvas->restore()）配对。
 * ★ 层是绘制栈的第三条语义（save/restore 管变换、pushClip/popClip 管裁剪之外），
 *   不污染那两条栈（W8 的 saveDepth/clipDepth 不覆盖层深，由调用方配对）。
 */
void php_drift_skia_push_layer(Int canvas, Float opacity) {
    SkCanvas *c = canvasFor(canvas);
    if (c == NULL) {
        return;
    }
    U8CPU alpha = (U8CPU)((SkScalar)opacity * 255.0f);
    if (alpha > 255) {
        alpha = 255;
    }
    c->saveLayerAlpha(nullptr, alpha);
}

void php_drift_skia_pop_layer(Int canvas) {
    SkCanvas *c = canvasFor(canvas);
    if (c != NULL) {
        c->restore();
    }
}

/**
 * 模糊**背景**（毛玻璃底），范围 `(x,y,w,h)` 设备像素；之后画的都是清晰的。
 *
 * ## 配方：`saveLayer(kInitWithPrevious)` + 立刻 `restore()`
 *
 * `kInitWithPrevious_SaveLayerFlag` 让新层的**初始内容 = 当前画布内容**（即背景），
 * 而 `paint` 上的图像滤镜在层合成回画布时作用于层内容 ⇒ 画布上得到"模糊后的
 * 背景"。**层里除了背景什么都没画过**，所以"子内容不会被一起模糊"这条由结构
 * 保证，不依赖滤镜到底是"入层时"还是"出层时"生效 —— 后者正是 Skia 语义里
 * 最容易记反的一处，不去赌它。
 *
 * ## 边缘为什么用 `kClamp` 而不是放大层的 bounds
 *
 * 模糊在矩形边缘要取样"矩形外"的像素。默认的 `kDecal` 把界外当透明 ⇒ 结果是
 * 一圈**往透明褪的暗边**（sigma 越大越明显）。
 *
 * 先写的第一版靠"把层 bounds 放大 3σ"绕开它，**那是错的**：`saveLayer` 的种子
 * 内容来自当前画布，而当前裁剪（调用方为了收口压的那层）会把种子一起裁到可见
 * 矩形 ⇒ 放大出来的那一圈是空的，褪色暗边原样还在。想在层里"去掉裁剪"是做不到的
 * （Skia 的 `clipRect` 只做求交，没有"临时取消"）。
 *
 * 正解是换平铺模式：`kClamp` 让界外取样**钳到边缘像素**（Flutter 的
 * `ImageFilter.blur` 默认也是 clamp）⇒ 层 bounds 就等于可见矩形，既没有褪色
 * 暗边、又天然满足"矩形外一个像素都不动"，还省掉一次 save/clip。
 *
 * ★ `sigma <= 0` / 矩形退化 ⇒ 直接返回：模糊半径 0 就是不模糊（同
 *   `drawShadow` 的 `blur == 0` 走硬边捷径），不是错误。
 */
void php_drift_skia_blur_backdrop(
    Int canvas,
    Float sigma,
    Float x,
    Float y,
    Float w,
    Float h
) {
    SkCanvas *c = canvasFor(canvas);
    const SkScalar s = (SkScalar)sigma;
    const SkScalar rw = (SkScalar)w;
    const SkScalar rh = (SkScalar)h;
    if (c == NULL || s <= 0.0f || rw <= 0.0f || rh <= 0.0f) {
        return;
    }

    const SkRect visible = SkRect::MakeXYWH((SkScalar)x, (SkScalar)y, rw, rh);

    SkPaint paint;
    paint.setImageFilter(SkImageFilters::Blur(s, s, SkTileMode::kClamp, nullptr));

    // 层 bounds = 可见矩形 ⇒ 合成范围也被它夹住，矩形外一个像素都不动。
    c->saveLayer(
        SkCanvas::SaveLayerRec(&visible, &paint, SkCanvas::kInitWithPrevious_SaveLayerFlag)
    );
    c->restore();
}

/**
 * P4 · 压入路径裁剪（与当前裁剪求交，设备像素）。复用 pushClip 的裁剪栈
 *   （不另开第二条栈），弹栈仍用 popClip()（canvas->restore()）。
 */
void php_drift_skia_push_clip_path(
    Int canvas,
    Int count,
    String verbs,
    String coords
) {
    SkCanvas *c = canvasFor(canvas);
    if (c == NULL || (int)count <= 0) {
        return;
    }
    SkPath path = buildSkPath(verbs.data(), coords.data(), (int)count);
    c->save();
    c->clipPath(path, true);
}

/**
 * 建一个渐变 shader 写入画布当前源（线性 / 径向）。坐标已是**设备像素**
 * （PHP 侧按 toDevice 同变换把逻辑端点转设备），与 draw 函数收到的设备坐标一致。
 * 最多 4 个色标；色标表升序、长度与颜色数一致由 PHP 侧 Gradient 构造期保证。
 *
 * ★★ **C2653（2026-10-17 实测，只在本文件这类"手写 Skia 调用"处会踩）**：
 *    旧 API 写 `SkGradientShader::MakeLinearGradient(...)` ⇒ MSVC 报
 *    **C2653「`SkGradientShader`: 不是类或命名空间」** —— 新 Skia 把它从
 *    "一个类 + 静态工厂"改成"`SkShaders` 命名空间下的自由函数"。
 *    径向同理：`SkShaders::RadialGradient`。
 *    ⇒ 判据：**照旧版 Skia 教程/文档写桥，编译期就炸**；而 PHP 侧 smoke 有假桥
 *      （`if (!function_exists)` 兜底）⇒ **T1 全绿，只有 T2 真机构建看得见**。
 *      这也是"改 Skia C++ 桥必须过 T2"的第一条理由。
 * ★ 色标数组必须 `SkColor4f` 且位置**严格递增**（重复位置会被 Skia 整表丢掉）；
 *    PHP 侧 `Gradient` 会把不足 4 槽的补齐成 4 槽 —— 补齐值若重复就是静默丢表。
 */
void php_drift_skia_set_gradient(
    Int handle,
    Int radial,
    Float x1, Float y1, Float x2, Float y2,
    Int n, Int c0, Int c1, Int c2, Int c3,
    Float s0, Float s1, Float s2, Float s3
) {
    SkiaSlot *slot = slotFor(handle);
    if (slot == NULL) {
        return;
    }
    int count = (int)n;
    if (count > 4) {
        count = 4;
    }
    if (count < 2) {
        count = 2;
    }
    SkColor packed[4] = {
        (SkColor)(uint32_t)c0, (SkColor)(uint32_t)c1,
        (SkColor)(uint32_t)c2, (SkColor)(uint32_t)c3,
    };
    float packedStops[4] = { (float)s0, (float)s1, (float)s2, (float)s3 };

    // ★ 只喂前 count 个：位置必须**严格递增**，而 PHP 侧为凑齐 4 槽会把末位重复补齐
    //   （2 色标 ⇒ [0,1,1,1]），重复值交给 Skia 会被当成非法输入丢掉整个位置表。
    SkColor4f colors[4];
    float stops[4];
    for (int i = 0; i < count; i++) {
        colors[i] = SkColor4f::FromColor(packed[i]);
        stops[i] = packedStops[i];
    }

    SkGradient::Colors gradientColors(
        SkSpan<const SkColor4f>(colors, count),
        SkSpan<const float>(stops, count),
        SkTileMode::kClamp
    );
    SkGradient grad(gradientColors, SkGradient::Interpolation{});

    if ((bool)radial) {
        SkPoint center = SkPoint::Make((SkScalar)x1, (SkScalar)y1);
        slot->shader = SkShaders::RadialGradient(center, (float)x2, grad);
    } else {
        SkPoint pts[2] = {
            SkPoint::Make((SkScalar)x1, (SkScalar)y1),
            SkPoint::Make((SkScalar)x2, (SkScalar)y2),
        };
        slot->shader = SkShaders::LinearGradient(pts, grad);
    }
}

/**
 * 建一个虚线 path effect 写入画布当前源（on/off 为逻辑像素，phase 同口径）。
 *
 * ★★ **C2660（2026-10-17 实测）**：旧 API 是**三参**
 *    `SkDashPathEffect::Make(intervals, count, phase)`；新 Skia 改成**两参**
 *    `Make(SkSpan<const SkScalar>, phase)`。照旧写法 ⇒ MSVC **C2660
 *    「函数不接受 3 个参数」**。
 *    ⇒ 判据同 C2653：**T1 全绿（假桥兜底），只有 T2 看得见**。
 * ★ `SkSpan` 要显式带 `const SkScalar` 模板实参 —— 从 C 数组推断会失败。
 * ★ 虚线只作用于描边：`applyPaintSource()` 里判了 `kStroke_Style`，
 *   填充挂 path effect 在 Skia 下行为未定义（不报错，画出来是错的）。
 */
void php_drift_skia_set_dash(Int handle, Float on, Float off, Float phase) {
    SkiaSlot *slot = slotFor(handle);
    if (slot == NULL) {
        return;
    }
    SkScalar intervals[2] = { (SkScalar)on, (SkScalar)off };
    slot->dash = SkDashPathEffect::Make(SkSpan<const SkScalar>(intervals, 2), (SkScalar)phase);
}

/** 清空画布当前源（每笔绘制后调用，避免源泄漏到下一笔）。 */
void php_drift_skia_clear_source(Int handle) {
    SkiaSlot *slot = slotFor(handle);
    if (slot == NULL) {
        return;
    }
    slot->shader = nullptr;
    slot->dash = nullptr;
}

// ── 字形码位 → glyph 缓存 ──────────────────────────────────────────────────
// cmap 是字体的静态表：同一码位在同一 face 上永远得到同一个 glyph id。旧路径每个
// 字形都要问两次 `unicharToGlyph()`（拉丁面 + CJK 面）—— 一屏几千字就是几千次查表
// 加两次跨界内循环。按 face 分桶缓存，稳态只剩一次哈希。
//
// ★ key 用 `SkTypeface*`：face 由全局 `sk_sp` 持有到进程结束，指针稳定。
// ★ 缺字（0）也缓存：缺字是最常见的重复查询。
static std::unordered_map<const SkTypeface *, std::unordered_map<uint32_t, uint16_t>> g_cmap;

static uint16_t cachedGlyphId(SkTypeface *face, uint32_t codepoint) {
    std::unordered_map<const SkTypeface *, std::unordered_map<uint32_t, uint16_t>>::iterator bucket =
        g_cmap.find(face);
    if (bucket == g_cmap.end()) {
        bucket = g_cmap.emplace(face, std::unordered_map<uint32_t, uint16_t>()).first;
    }
    std::unordered_map<uint32_t, uint16_t>::iterator found = bucket->second.find(codepoint);
    if (found != bucket->second.end()) {
        return found->second;
    }
    const uint16_t glyph = (uint16_t)face->unicharToGlyph((SkUnichar)codepoint);
    bucket->second[codepoint] = glyph;
    return glyph;
}

// ── 字形提交：整段 TextBlob ────────────────────────────────────────────────
// 逐字 `drawSimpleText` 每个字就是一次 canvas 调用（内部各建一个单字 glyph run）；
// `SkTextBlob` 一次提交整段，Skia 只建一次 run 表与掩码管理。
// ★ 一个 run 内可能混面（拉丁缺字回退 CJK），而 blob 只认一个 font ⇒ 按 face 分段。
//   段数 ≤ 2，位置是绝对坐标，分段不改变排版。
// ★ 不做 blob 缓存：`Paragraph` 把缓存归 `TextMetricsProvider`（见其 docblock），
//   而 `GlyphRun::withColor()` 会产新对象、`glyphs` 是值数组 ⇒ 没有稳定身份可用。
// ★ `DRIFT_NO_TEXTBLOB=1` 退回逐字：像素等价要用**同一份二进制**对照才说得清。

/** 逐字路径（A/B 对照与 blob 建不出来时的退路） */
static void drawGlyphsPerGlyph(
    SkCanvas *c,
    const char *data,
    int n,
    SkScalar fontSize,
    SkColor color,
    SkTypeface *latin,
    SkTypeface *cjk
) {
    SkFont font(sk_ref_sp(latin), fontSize);
    font.setSubpixel(true);
    font.setEdging(SkFont::Edging::kAntiAlias);

    SkPaint paint;
    paint.setAntiAlias(true);
    paint.setColor(color);

    SkTypeface *current = latin;
    const char *p = data;
    for (int i = 0; i < n; i++) {
        int32_t codepoint;
        float penX;
        float baselineY;
        memcpy(&codepoint, p, 4u);
        memcpy(&penX, p + 4u, 4u);
        memcpy(&baselineY, p + 8u, 4u);
        p += 12u;

        SkTypeface *face = latin;
        if (cachedGlyphId(latin, (uint32_t)codepoint) == 0
            && cjk && cachedGlyphId(cjk, (uint32_t)codepoint) != 0) {
            face = cjk;
        }
        if (face != current) {
            font.setTypeface(sk_ref_sp(face));
            current = face;
        }

        // ★★ 必须用**收长度**的重载：`drawString(const char str[])` 内部走
        //   `strlen(str)` ⇒ `char utf8[4]` 没有终止符时会**读到栈上的未初始化字节**
        //   （画不出东西，且不报错 —— 真机上表现为"窗口全白，其它一切正常"）。
        char utf8[4];
        const size_t length = encodeUtf8((uint32_t)codepoint, utf8);
        c->drawSimpleText(
            utf8,
            length,
            SkTextEncoding::kUTF8,
            (SkScalar)penX,
            (SkScalar)baselineY,
            font,
            paint
        );
    }
}

void php_drift_skia_draw_glyphs(
    Int canvas,
    String family,
    Bool bold,
    Float fontSize,
    Int rgba,
    String data,
    Int count
) {
    SkCanvas *c = canvasFor(canvas);
    const int n = (int)count;
    if (c == NULL || n <= 0 || fontSize <= 0.0) {
        return;
    }

    // `family` 当前未使用（见 stub 的说明）；先问一次，未就绪就**不画** ——
    // 静默画方框比不画更难查。
    ensureFont();
    if (!g_fontReady) {
        return;
    }

    // 缓冲短于 count 就整段不画：画半个 run 比不画更难查；但不能静默 ——
    //   真机字全没而解释器全过，是 AOT 二进制拼接最典型的症状。
    const size_t stride = 12u;
    if (data.length() < (size_t)n * stride) {
        fprintf(
            stderr,
            "drift_skia_draw_glyphs: 缓冲短于 %d×%zu（实际 %zu 字节）—— 整段不画\n",
            n,
            stride,
            (size_t)data.length()
        );
        return;
    }

    // 面选择只在真正回退时切（同 run 内通常零次）：拉丁面缺字才用 CJK 面，
    //   且每字都从拉丁面起判（CJK 面也含拉丁字形）。
    sk_sp<SkTypeface> latin = (bool)bold && g_faceBold ? g_faceBold : g_faceRegular;
    sk_sp<SkTypeface> cjk = (bool)bold && g_faceCjkBold ? g_faceCjkBold : g_faceCjk;

    const SkColor color = (SkColor)(uint32_t)rgba;

    // ★ 只读一次：本函数每个 glyph run **每帧**都进，而 `getenv` 要遍历整个环境块
    //   并加锁（Windows 上是 `_getenv` 的线性查找）。这是"启动时给一个值"的 A/B
    //   开关，不是运行期开关 —— 缓存它不改变任何可观察行为。
    static const bool noTextBlob = envDisabled("DRIFT_NO_TEXTBLOB");
    if (noTextBlob) {
        drawGlyphsPerGlyph(c, data.data(), n, (SkScalar)fontSize, color, latin.get(), cjk.get());
        return;
    }

    // 静态缓冲：一帧内多个 run 顺序处理，复用避免每 run 一次分配。
    static std::vector<SkGlyphID> glyphs;
    static std::vector<SkPoint> points;
    static std::vector<int> segStart;
    static std::vector<SkTypeface *> segFace;
    glyphs.resize((size_t)n);
    points.resize((size_t)n);
    segStart.clear();
    segFace.clear();

    segStart.push_back(0);
    segFace.push_back(latin.get());

    SkTypeface *current = latin.get();
    const char *p = data.data();
    for (int i = 0; i < n; i++) {
        int32_t codepoint;
        float penX;
        float baselineY;
        memcpy(&codepoint, p, 4u);
        memcpy(&penX, p + 4u, 4u);
        memcpy(&baselineY, p + 8u, 4u);
        p += stride;

        SkTypeface *face = latin.get();
        if (cachedGlyphId(latin.get(), (uint32_t)codepoint) == 0
            && cjk && cachedGlyphId(cjk.get(), (uint32_t)codepoint) != 0) {
            face = cjk.get();
        }
        if (face != current) {
            segStart.push_back(i);
            segFace.push_back(face);
            current = face;
        }
        glyphs[(size_t)i] = (SkGlyphID)cachedGlyphId(face, (uint32_t)codepoint);
        points[(size_t)i] = SkPoint::Make((SkScalar)penX, (SkScalar)baselineY);
    }
    segStart.push_back(n);

    SkFont font(latin, (SkScalar)fontSize);
    font.setSubpixel(true);
    font.setEdging(SkFont::Edging::kAntiAlias);

    SkPaint paint;
    paint.setAntiAlias(true);
    paint.setColor(color);

    for (size_t s = 0; s < segFace.size(); s++) {
        const int begin = segStart[s];
        const int end = segStart[s + 1];
        if (end <= begin) {
            continue;
        }
        font.setTypeface(sk_ref_sp(segFace[s]));
        sk_sp<SkTextBlob> blob = SkTextBlob::MakeFromPosGlyphs(
            SkSpan<const SkGlyphID>(glyphs.data() + begin, (size_t)(end - begin)),
            SkSpan<const SkPoint>(points.data() + begin, (size_t)(end - begin)),
            font
        );
        if (blob) {
            c->drawTextBlob(blob.get(), 0, 0, paint);
        } else {
            // 极罕见（内存/尺寸极端）。不静默：画半段字比整段不画更难查。
            fprintf(
                stderr,
                "drift_skia_draw_glyphs: TextBlob 建不出来（%d 字形）—— 这一段不画\n",
                end - begin
            );
        }
    }
}

// ══════════════════════════════════════════════════════════════ 取回像素 ══

String php_drift_skia_read_pixels(Int canvas) {
    SkiaSlot *slot = slotFor(canvas);
    if (slot == NULL) {
        return String();
    }

    const int w = slot->bitmap.width();
    const int h = slot->bitmap.height();
    if (w <= 0 || h <= 0) {
        return String();
    }

    const size_t rowPixels = (size_t)w * 4u;
    std::string out(rowPixels * (size_t)h, '\0');

    const unsigned char *src = (const unsigned char *)slot->bitmap.getPixels();
    const size_t rowBytes = slot->bitmap.rowBytes();

    for (int y = 0; y < h; y++) {
        const unsigned char *row = src + (size_t)y * rowBytes;
        unsigned char *dst = (unsigned char *)out.data() + (size_t)y * rowPixels;
        for (int x = 0; x < w; x++) {
            const size_t i = (size_t)x * 4u;
            // N32 在小端上是 BGRA ⇒ 交换 R/B 得到 RGBA。画布不透明 ⇒ alpha 固定 255
            // （与 `drift_win_present()` 的入参格式逐字一致，PHP 侧不必再换算）。
            dst[i + 0] = row[i + 2];
            dst[i + 1] = row[i + 1];
            dst[i + 2] = row[i + 0];
            dst[i + 3] = 0xFF;
        }
    }

    return String(out);
}

Bool php_drift_skia_font_ready() {
    ensureFont();
    return (Bool)g_fontReady;
}

// ─────────────────────────────────────────── 零拷贝取像素（喂贴屏）──
//
// ★ **不是 PHP ABI 函数**（不进 stub，PHP 侧拿不到）：它只服务
//   `drift_win32.cc` 的 `php_drift_win_present_skia()`。
//   用 `extern "C"` 固定符号名 ⇒ 不为它开公共面，也不会有人从 PHP 绕开 present 路径。
//
// ★ 为什么要有它：旧路径把像素 `read_pixels()` 取回成 PHP 字符串（BGRA→RGBA
//   swizzle + 4MB 跨界），再交给 `php_drift_win_present()` 做一次**反向**的
//   RGBA→BGRA swizzle。而 Skia 的 N32 在小端上本来就是 BGRA、32bpp DIB 也要 BGRA
//   ⇒ 两次交换纯属白做，实测合计占端到端 50%+（`26` §5）。
//
// ★ 返回的指针在**下一次绘制或 destroy 之前**有效。调用方必须在同一帧内用完 ——
//   直贴路径立刻拷进 `g_frame`（WM_PAINT 重贴缓存还要用），符合这个约束。
extern "C" bool drift_skia_surface_pixels(
    int canvas,
    const unsigned char **data,
    int *w,
    int *h,
    size_t *rowBytes)
{
    if (data == NULL || w == NULL || h == NULL || rowBytes == NULL) {
        return false;
    }

    SkiaSlot *slot = slotFor(canvas);
    if (slot == NULL) {
        return false;
    }

    const int bw = slot->bitmap.width();
    const int bh = slot->bitmap.height();
    if (bw <= 0 || bh <= 0) {
        return false;
    }

    const unsigned char *pixels = (const unsigned char *)slot->bitmap.getPixels();
    if (pixels == NULL) {
        return false;
    }

    *data = pixels;
    *w = bw;
    *h = bh;
    *rowBytes = slot->bitmap.rowBytes();
    return true;
}
