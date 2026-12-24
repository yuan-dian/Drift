/**
 * Drift 的 Skia 光栅后端（A49 的像素层 · `skia-cpu` profile）。
 *
 * 与 PHP 的边界见 `cpp-src/skia/drift_skia.stub.php`。本文件**只做三件事**：
 *   ① 建/释放离屏 Skia 画布（`SkBitmap` + `SkCanvas::MakeRasterDirectN32`）；
 *   ② 把 PHP 的绘制命令施加到画布上（矩形 / 圆角 / 描边 / 裁剪 / 平移 / 字形）；
 *   ③ 把画布像素取回成 RGBA 字节，交给平台壳的 present（Win32 / X11 / macOS 共用这一份桥）。
 *
 * ★ **不建窗、不泵消息、不贴屏**：那三件是平台壳的职责。贴屏只有一处（A49 的
 *   呈现层），`WM_PAINT` 重贴缓存的逻辑因此不用重写。
 *
 * ★ **文本身份来自 PHP**（A50）：`draw_glyphs` 收 `fontKey`（`ttf:<faceIndex>:<轴坐标>:<路径>`）与每字
 *   `glyphId` + 位置 —— 本文件只按路径打开字体文件、缓存 `SkTypeface`、把给定字形
 *   提交给 Skia。**不做字体发现、不做回退、不做码位→字形映射**：字体文件归
 *   `FontLocator`，选面与字形号归 Drift 文本系统。
 *
 * ★ **几何一律来自 PHP**：本文件不含任何排版逻辑 —— 段落的行基线、笔位都是
 *   `Paragraph` 算好后传进来的。若让 Skia 自己塑形，步进会换成 HarfBuzz 的度量，
 *   与 Drift 的度量对不上 ⇒ 断行/光标/命中全错。
 *
 * ★ **本后端不链 SkParagraph / SkUnicode / ICU**（M1 范围）：不需要 `icudtl.dat`，
 *   也不需要那 5 个注册表符号。
 */

#define NOMINMAX

#include <phpx.h>

#include <cmath>
#include <cstdint>
#include <cstdio>
#include <cstdlib>
#include <cstring>
#include <map>
#include <memory>
#include <mutex>
#include <shared_mutex>
#include <string>
#include <unordered_map>
#include <vector>

#include "include/core/SkBitmap.h"
#include "include/core/SkBlurTypes.h"
#include "include/core/SkCanvas.h"
#include "include/core/SkColor.h"
#include "include/core/SkFont.h"
#include "include/core/SkFontArguments.h"
#include "include/core/SkFontMgr.h"
#include "include/core/SkStream.h"
#include "include/core/SkImage.h"
#include "include/core/SkImageInfo.h"
#include "include/core/SkMaskFilter.h"
#include "include/core/SkPaint.h"
#include "include/core/SkPath.h"
#include "include/core/SkPathBuilder.h"
#include "include/core/SkPixmap.h"
#include "include/core/SkRRect.h"
#include "include/core/SkRect.h"
#include "include/core/SkRegion.h"
#include "include/core/SkSurface.h"
#include "include/core/SkTextBlob.h"
#include "include/core/SkTileMode.h"
#include "include/core/SkTypeface.h"
#include "include/effects/SkGradient.h"
#include "include/effects/SkDashPathEffect.h"
#include "include/effects/SkImageFilters.h"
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

/**
 * 一个渲染上下文（每窗口 / 每个 `CanvasSurface` 一份）：画布槽位表、复用槽与
 * 路径 / 图像 / 层图资源表都归它，互不共享；锁也是每上下文一把。字体面与阴影
 * 遮罩是纯函数缓存，跨上下文共享、各自一把锁（见下）。
 */
struct SkiaContext {
    std::mutex mutex;
    /** 本上下文的画布句柄 → 槽位（句柄是进程级单调号，不复用） */
    std::map<int, SkiaSlot *> slots;
    /**
     * 表面复用缓存（`26` §5.4 修法 3）：1 深，按尺寸命中。
     *
     * 稳态下每帧 create/destroy 同一尺寸 ⇒ `allocN32Pixels`（1280x800 时
     * 4 MB）的分配与首次触页全部省掉，只留画布状态复位 + clear 底色。
     * resize 中尺寸连变：每个 miss 帧照常分配，同时把上一个不同尺寸的
     * 缓存释放 —— 不多留内存，也不比现状慢。
     */
    SkiaSlot *recycleSlot = nullptr;
    int recycleW = 0;
    int recycleH = 0;
    std::unordered_map<int, SkPath> paths;
    std::unordered_map<int, sk_sp<SkImage>> images;
    std::unordered_map<int, sk_sp<SkImage>> layerImages;
};

/** 画布句柄 → (所属上下文, 槽位)。句柄进程内单调、不复用 ⇒ 过期句柄查不到、不会误命中。 */
struct CanvasEntry {
    SkiaContext *ctx;
    SkiaSlot *slot;
};

/**
 * 锁序（全文件唯一，加锁一律按此顺序，禁止反向）：
 *   g_canvasTableMutex → g_contextTableMutex → SkiaContext::mutex
 *   → g_typefaceMutex / g_shadowMutex
 *
 * - 画布表读锁在**整个画布调用期间**持有：既防槽位被 destroy 释放，也防上下文
 *   被销毁；不同上下文的绘制只在这把读锁上短暂同行，真正的状态互斥是各自的
 *   `SkiaContext::mutex`。
 * - `context_destroy` 取画布表**写锁**：等在途画布调用全部退出后才拆上下文。
 */
std::shared_mutex g_canvasTableMutex;
std::unordered_map<int, CanvasEntry> g_canvases;
int g_nextCanvasHandle = 1;

std::shared_mutex g_contextTableMutex;
std::map<int, SkiaContext *> g_contexts;
int g_nextContextHandle = 1;

/**
 * 一次画布访问的锁作用域：画布表读锁 + 所属上下文互斥锁。
 * 句柄未知 / 已销毁时 `slot == nullptr`，两个锁都未持有。
 */
struct CanvasAccess {
    std::shared_lock<std::shared_mutex> tableLock;
    std::unique_lock<std::mutex> ctxLock;
    SkiaContext *ctx = nullptr;
    SkiaSlot *slot = nullptr;

    explicit operator bool() const { return slot != nullptr; }
};

static CanvasAccess acquireCanvas(Int handle) {
    CanvasAccess out;
    out.tableLock = std::shared_lock<std::shared_mutex>(g_canvasTableMutex);
    std::unordered_map<int, CanvasEntry>::iterator it = g_canvases.find((int)handle);
    if (it == g_canvases.end()) {
        out.tableLock.unlock();
        return out;
    }
    out.ctx = it->second.ctx;
    out.slot = it->second.slot;
    out.ctxLock = std::unique_lock<std::mutex>(out.ctx->mutex);
    return out;
}

/** 资源类入口（只给上下文句柄）：上下文表读锁 + 上下文互斥锁。 */
struct ContextAccess {
    std::shared_lock<std::shared_mutex> tableLock;
    std::unique_lock<std::mutex> ctxLock;
    SkiaContext *ctx = nullptr;

    explicit operator bool() const { return ctx != nullptr; }
};

static ContextAccess acquireContext(Int handle) {
    ContextAccess out;
    out.tableLock = std::shared_lock<std::shared_mutex>(g_contextTableMutex);
    std::map<int, SkiaContext *>::iterator it = g_contexts.find((int)handle);
    if (it == g_contexts.end()) {
        out.tableLock.unlock();
        return out;
    }
    out.ctx = it->second;
    out.ctxLock = std::unique_lock<std::mutex>(out.ctx->mutex);
    return out;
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

/** 环境变量开关：只认 "1"，避免拼写差异把探针判据悄悄关掉。 */
bool envDisabled(const char *name) {
    const char *value = std::getenv(name);
    return value != NULL && std::strcmp(value, "1") == 0;
}

// 文本系统给的字体面键：`ttf:<faceIndex>:<轴坐标>:<路径>` → 打开的 `SkTypeface`。
// ★ 本桥不做字体发现 / 回退 / 码位→字形映射（A50）：文件由 PHP 的 `FontLocator`
//   定位，选面、集合下标、轴坐标与字形号由文本系统给出；这里只负责按路径打开并缓存。
// ★ 打开失败也缓存（空 `sk_sp`）：同一坏键不会每帧重试打开 + 刷 stderr。
// ★ 字体面跨上下文共享（进程级），按最近使用封顶：动态可变字体轴不应无限累积。
//   自己的锁（锁序里排在上下文锁之后），不与窗口状态混用。
struct TypefaceSlot {
    sk_sp<SkTypeface> face;
    uint64_t lastUse = 0;
};
static std::mutex g_typefaceMutex;
static std::unordered_map<std::string, TypefaceSlot> g_typefaces;
static uint64_t g_typefaceTick = 0;
const size_t kTypefaceEntriesMax = 64u;

static uint32_t skiaTagOf(const char *s) {
    return ((uint32_t)(unsigned char)s[0] << 24)
        | ((uint32_t)(unsigned char)s[1] << 16)
        | ((uint32_t)(unsigned char)s[2] << 8)
        | (uint32_t)(unsigned char)s[3];
}

struct SkiaFaceKey {
    std::string path;
    int index = 0;
    std::vector<std::pair<uint32_t, float>> variations;
};

static SkiaFaceKey parseSkiaFaceKey(const std::string &key) {
    SkiaFaceKey out;
    if (key.size() <= 4u || key.compare(0, 4u, "ttf:") != 0) {
        return out;
    }
    const std::string rest = key.substr(4);
    const size_t first = rest.find(':');
    bool canonical = first != std::string::npos && first > 0;
    for (size_t i = 0; canonical && i < first; i++) {
        if (rest[i] < '0' || rest[i] > '9') {
            canonical = false;
        }
    }
    const size_t second = canonical ? rest.find(':', first + 1) : std::string::npos;
    if (!canonical || second == std::string::npos) {
        out.path = rest;
        return out;
    }
    out.index = std::atoi(rest.substr(0, first).c_str());
    const std::string axes = rest.substr(first + 1, second - first - 1);
    out.path = rest.substr(second + 1);
    size_t pos = 0;
    while (pos < axes.size()) {
        const size_t comma = axes.find(',', pos);
        const std::string part = axes.substr(
            pos,
            comma == std::string::npos ? std::string::npos : comma - pos
        );
        if (part.size() > 5u && part[4] == '=') {
            out.variations.push_back(
                std::make_pair(skiaTagOf(part.c_str()), (float)std::atof(part.c_str() + 5))
            );
        }
        if (comma == std::string::npos) {
            break;
        }
        pos = comma + 1;
    }
    return out;
}

static sk_sp<SkTypeface> typefaceForKey(const std::string &key) {
    std::lock_guard<std::mutex> lock(g_typefaceMutex);
    std::unordered_map<std::string, TypefaceSlot>::iterator found = g_typefaces.find(key);
    if (found != g_typefaces.end()) {
        found->second.lastUse = ++g_typefaceTick;
        return found->second.face;
    }

    sk_sp<SkTypeface> face;
    const SkiaFaceKey parsed = parseSkiaFaceKey(key);
    if (!parsed.path.empty()) {
        sk_sp<SkFontMgr> mgr = SkFontMgr_New_Custom_Empty();
        if (parsed.variations.empty()) {
            face = mgr->makeFromFile(parsed.path.c_str(), parsed.index);
        } else {
            std::unique_ptr<SkStreamAsset> stream = SkStream::MakeFromFile(parsed.path.c_str());
            if (stream) {
                std::vector<SkFontArguments::VariationPosition::Coordinate> coords;
                for (size_t i = 0; i < parsed.variations.size(); i++) {
                    SkFontArguments::VariationPosition::Coordinate coord;
                    coord.axis = parsed.variations[i].first;
                    coord.value = parsed.variations[i].second;
                    coords.push_back(coord);
                }
                SkFontArguments args;
                args.setCollectionIndex(parsed.index);
                SkFontArguments::VariationPosition position;
                position.coordinates = coords.empty() ? nullptr : coords.data();
                position.coordinateCount = (int)coords.size();
                args.setVariationDesignPosition(position);
                face = mgr->makeFromStream(std::move(stream), args);
            }
        }
    }
    if (!face) {
        fprintf(
            stderr,
            "drift_skia_draw_glyphs: 无法解析 fontKey=%s —— 该段不绘制\n",
            key.c_str()
        );
    }
    if (g_typefaces.size() >= kTypefaceEntriesMax) {
        std::unordered_map<std::string, TypefaceSlot>::iterator victim = g_typefaces.end();
        for (std::unordered_map<std::string, TypefaceSlot>::iterator it = g_typefaces.begin();
             it != g_typefaces.end(); ++it) {
            if (victim == g_typefaces.end() || it->second.lastUse < victim->second.lastUse) {
                victim = it;
            }
        }
        if (victim != g_typefaces.end()) {
            g_typefaces.erase(victim);
        }
    }
    TypefaceSlot slot;
    slot.face = face;
    slot.lastUse = ++g_typefaceTick;
    g_typefaces[key] = slot;
    return face;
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

// ══════════════════════════════════════════════════════════ 上下文生命周期 ══

Int php_drift_skia_context_create() {
    SkiaContext *ctx = new SkiaContext();
    std::unique_lock<std::shared_mutex> table(g_contextTableMutex);
    const int handle = g_nextContextHandle++;
    g_contexts[handle] = ctx;
    return (Int)handle;
}

void php_drift_skia_context_destroy(Int context) {
    // 先取画布表写锁：等在途画布调用（持读锁）全部退出，再拆上下文
    std::unique_lock<std::shared_mutex> canvasTable(g_canvasTableMutex);
    SkiaContext *ctx = nullptr;
    {
        std::unique_lock<std::shared_mutex> contextTable(g_contextTableMutex);
        std::map<int, SkiaContext *>::iterator found = g_contexts.find((int)context);
        if (found == g_contexts.end()) {
            return;   // 对 0 / 未知 / 已销毁句柄幂等
        }
        ctx = found->second;
        g_contexts.erase(found);
    }
    // 摘掉该上下文的全部画布表项：过期画布句柄之后查不到（不会误命中别的上下文）
    for (std::unordered_map<int, CanvasEntry>::iterator it = g_canvases.begin();
         it != g_canvases.end();) {
        if (it->second.ctx == ctx) {
            it = g_canvases.erase(it);
        } else {
            ++it;
        }
    }
    {
        // ★ 锁作用域必须在 `delete ctx` 之前结束：`lock_guard` 析构会 unlock 那块已释放的 mutex。
        //   （此时画布表写锁与上下文表写锁都已把在途调用挡在门外，这把锁只作兜底。）
        std::lock_guard<std::mutex> ctxLock(ctx->mutex);
        for (std::map<int, SkiaSlot *>::iterator it = ctx->slots.begin(); it != ctx->slots.end(); ++it) {
            delete it->second;
        }
        ctx->slots.clear();
        if (ctx->recycleSlot != nullptr) {
            delete ctx->recycleSlot;
            ctx->recycleSlot = nullptr;
        }
    }
    delete ctx;
}

// ══════════════════════════════════════════════════════════ 画布生命周期 ══

Int php_drift_skia_canvas_create(Int context, Int width, Int height, Int backgroundRgba) {
    int w = (int)width;
    int h = (int)height;
    if (w <= 0 || h <= 0) {
        return (Int)0;   // 0 尺寸窗口（最小化）不是错误，只是没有可画的东西
    }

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

    // ── 阶段 ①（只持上下文表读锁 + 本上下文锁）：命中本上下文的复用槽就取走 ──
    //   ★ 分配与清底（1280x800 时 4 MB）挪到锁外：画布表写锁只在插入表项那一小段持有，
    //     别的窗口建/画画布不再被本窗口的 4 MB 分配挡住（锁序不变：
    //     画布表 → 上下文表 → 上下文锁）。
    //   ★ 只持上下文表读锁即可挡住 `context_destroy`（它先取画布表写锁、再取上下文表写锁）：
    //     在锁外期间上下文可能被销毁，阶段 ③ 会重查并在查不到时丢掉刚建的槽。
    SkiaSlot *slot = nullptr;
    {
        std::shared_lock<std::shared_mutex> contextTable(g_contextTableMutex);
        std::map<int, SkiaContext *>::iterator found = g_contexts.find((int)context);
        if (found == g_contexts.end()) {
            return (Int)0;
        }
        SkiaContext *ctx = found->second;
        std::lock_guard<std::mutex> ctxLock(ctx->mutex);
        if (ctx->recycleSlot != nullptr && ctx->recycleW == w && ctx->recycleH == h
            && ctx->recycleSlot->bitmap.isOpaque() == opaque) {
            // ★ 复用条件必须带 `isOpaque` 一致：flag 是分配时定的，复用错就是元数据撒谎。
            slot = ctx->recycleSlot;
            ctx->recycleSlot = nullptr;
        }
    }

    // ── 阶段 ②（不持任何锁）：复用命中只复位画布状态；未命中才分配并建光栅画布 ──
    if (slot != nullptr) {
        // ★ 命中复用缓存：bitmap 与 canvas 都活着，只把画布状态复位成"新画布"：
        //   restoreToCount(1) 兜住上一帧可能漏出的 save/clip（正常应已平衡）；
        //   resetMatrix 把 CTM 还原成创建时的单位矩阵（光栅 direct 的初态）。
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

    // ── 阶段 ③（画布表写锁只在插入表项这一小段持有）：重查上下文再挂表 ──
    std::unique_lock<std::shared_mutex> canvasTable(g_canvasTableMutex);
    std::shared_lock<std::shared_mutex> contextTable(g_contextTableMutex);
    std::map<int, SkiaContext *>::iterator found = g_contexts.find((int)context);
    if (found == g_contexts.end()) {
        delete slot;   // 阶段 ② 期间上下文被销毁 ⇒ 这张画布没有归属，丢掉
        return (Int)0;
    }
    SkiaContext *ctx = found->second;
    std::lock_guard<std::mutex> ctxLock(ctx->mutex);
    int handle = g_nextCanvasHandle++;
    ctx->slots[handle] = slot;
    g_canvases[handle] = CanvasEntry{ctx, slot};
    return (Int)handle;
}

void php_drift_skia_canvas_destroy(Int canvas) {
    // 锁序：画布表写锁（移除表项）→ 上下文锁
    std::unique_lock<std::shared_mutex> canvasTable(g_canvasTableMutex);
    std::unordered_map<int, CanvasEntry>::iterator it = g_canvases.find((int)canvas);
    if (it == g_canvases.end()) {
        return;   // 对 0 与未知句柄幂等
    }
    SkiaContext *ctx = it->second.ctx;
    SkiaSlot *slot = it->second.slot;
    std::lock_guard<std::mutex> ctxLock(ctx->mutex);
    ctx->slots.erase((int)canvas);
    g_canvases.erase(it);
    // ★ 不进 delete，进本上下文的复用缓存：下一帧同尺寸 create 直接取走（`26` §5.4 修法 3）。
    //   缓存只留 1 个 —— 已有不同尺寸的占用就先释放它。
    if (ctx->recycleSlot != nullptr) {
        delete ctx->recycleSlot;
    }
    ctx->recycleSlot = slot;
    ctx->recycleW = slot->bitmap.width();
    ctx->recycleH = slot->bitmap.height();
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
    CanvasAccess access = acquireCanvas(canvas);
    SkCanvas *c = access ? access.slot->canvas.get() : NULL;
    if (c == NULL) {
        return;
    }
    c->save();
    c->clipRect(SkRect::MakeXYWH((SkScalar)x, (SkScalar)y, (SkScalar)w, (SkScalar)h), false);
}

void php_drift_skia_pop_clip(Int canvas) {
    CanvasAccess access = acquireCanvas(canvas);
    SkCanvas *c = access ? access.slot->canvas.get() : NULL;
    if (c != NULL) {
        c->restore();
    }
}

/** 读 little-endian uint32（桥字节流约定：PHP `pack('V4', ...)`） */
static uint32_t readU32Le(const unsigned char *p) {
    return (uint32_t)p[0]
        | ((uint32_t)p[1] << 8)
        | ((uint32_t)p[2] << 16)
        | ((uint32_t)p[3] << 24);
}

/**
 * 压入矩形并集裁剪（物理像素，与当前裁剪求交，`SkRegion` 设备坐标）。
 * 与 `pop_clip()` 配对；`count = 0` ⇒ 空区域（裁光）。
 */
void php_drift_skia_push_clip_region(Int canvas, Int count, String rects) {
    CanvasAccess access = acquireCanvas(canvas);
    SkCanvas *c = access ? access.slot->canvas.get() : NULL;
    if (c == NULL) {
        return;
    }
    const int n = (int)count;
    const unsigned char *p = (const unsigned char *)rects.data();
    SkRegion region;
    if (n > 0 && (int)rects.length() >= n * 16) {
        for (int i = 0; i < n; i++) {
            const unsigned char *r = p + (size_t)i * 16u;
            const int x0 = (int)readU32Le(r);
            const int y0 = (int)readU32Le(r + 4u);
            const int x1 = (int)readU32Le(r + 8u);
            const int y1 = (int)readU32Le(r + 12u);
            if (x1 > x0 && y1 > y0) {
                region.op(SkIRect::MakeLTRB(x0, y0, x1, y1), SkRegion::kUnion_Op);
            }
        }
    }
    c->save();
    c->clipRegion(region, SkClipOp::kIntersect);
}

// ════════════════════════════════════════════════════════════ 变换（A1c）══
//
// ★ 为什么这里需要 save/restore/concat（推翻"变换全在 PHP 侧"的老裁决）：
//   见 `drift_skia.stub.php` 的对应段落 —— 一句话，**文字的变换只能靠 CTM**，
//   `draw_paragraph` 只收 (x, y)，字号与字形位图在 C++ 侧决定。

void php_drift_skia_save(Int canvas) {
    CanvasAccess access = acquireCanvas(canvas);
    SkCanvas *c = access ? access.slot->canvas.get() : NULL;
    if (c != NULL) {
        c->save();
    }
}

void php_drift_skia_restore(Int canvas) {
    CanvasAccess access = acquireCanvas(canvas);
    SkCanvas *c = access ? access.slot->canvas.get() : NULL;
    if (c != NULL) {
        c->restore();
    }
}

void php_drift_skia_translate(Int canvas, Float dx, Float dy) {
    CanvasAccess access = acquireCanvas(canvas);
    SkCanvas *c = access ? access.slot->canvas.get() : NULL;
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
    CanvasAccess access = acquireCanvas(canvas);
    SkCanvas *cv = access ? access.slot->canvas.get() : NULL;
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
    CanvasAccess access = acquireCanvas(canvas);
    SkiaSlot *slot = access.slot;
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
    CanvasAccess access = acquireCanvas(canvas);
    SkiaSlot *slot = access.slot;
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
    CanvasAccess access = acquireCanvas(canvas);
    SkiaSlot *slot = access.slot;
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
    CanvasAccess access = acquireCanvas(canvas);
    SkiaSlot *slot = access.slot;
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

// 设备资源表持有路径句柄：建一次 `SkPath`，之后按 id 直接画（渐变 / 虚线源由画布级
// source 传入，按笔生效）。释放由 PHP 表逐出 / 设备释放驱动。表归上下文。
Bool php_drift_skia_store_path(Int context, Int pathId, Int count, String verbs, String coords) {
    ContextAccess access = acquireContext(context);
    if (!access) {
        return (Bool)false;
    }
    if ((int)count <= 0) {
        return (Bool)false;
    }
    if ((int)verbs.length() < (int)count || (int)coords.length() < (int)count * 24) {
        return (Bool)false;
    }
    SkPath path = buildSkPath(verbs.data(), coords.data(), (int)count);
    if (path.countPoints() <= 0) {
        return (Bool)false;
    }
    access.ctx->paths[(int)pathId] = path;
    return (Bool)true;
}

Bool php_drift_skia_draw_stored_path(
    Int canvas,
    Int pathId,
    Int rgba,
    Bool stroke,
    Float strokeWidth
) {
    CanvasAccess access = acquireCanvas(canvas);
    SkiaSlot *slot = access.slot;
    SkCanvas *c = slot == NULL ? NULL : slot->canvas.get();
    if (c == NULL) {
        return (Bool)false;
    }
    std::unordered_map<int, SkPath>::iterator found = access.ctx->paths.find((int)pathId);
    if (found == access.ctx->paths.end()) {
        return (Bool)false;
    }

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
    c->drawPath(found->second, paint);
    return (Bool)true;
}

void php_drift_skia_release_path(Int context, Int pathId) {
    ContextAccess access = acquireContext(context);
    if (!access) {
        return;
    }
    access.ctx->paths.erase((int)pathId);
}

/**
 * P4 · 图像。像素只在上传时过桥一次，之后按身份画（见下）。
 */
// ── 图像身份缓存 ───────────────────────────────────────────────────────────
// 同一 `ImageHandle` 跨帧被画：上传一次 `SkImage`，命中只传几何。
// 预算、LRU 与释放由 PHP 设备资源表统一管理（`ImageResource`）；桥只按 id 存取。
// 表归上下文（每窗口各自上传、各自释放）。

void php_drift_skia_release_image(Int context, Int id) {
    ContextAccess access = acquireContext(context);
    if (!access) {
        return;
    }
    access.ctx->images.erase((int)id);
}

void php_drift_skia_image_upload(Int context, Int id, String rgba, Int w, Int h) {
    ContextAccess access = acquireContext(context);
    if (!access) {
        return;
    }
    const int iw = (int)w;
    const int ih = (int)h;
    if (iw <= 0 || ih <= 0) {
        return;
    }
    const size_t need = (size_t)iw * (size_t)ih * 4u;
    if ((size_t)rgba.length() < need) {
        return;   // 像素数不足 ⇒ 整幅错位（与 ImageHandle 构造期校验同判据）
    }
    if (access.ctx->images.find((int)id) != access.ctx->images.end()) {
        return;
    }

    SkImageInfo info = SkImageInfo::Make(iw, ih, kRGBA_8888_SkColorType, kUnpremul_SkAlphaType);
    SkPixmap pixmap(info, rgba.data(), (size_t)iw * 4u);
    sk_sp<SkImage> img = SkImages::RasterFromPixmapCopy(pixmap);
    if (!img) {
        return;
    }
    access.ctx->images[(int)id] = img;
}

Bool php_drift_skia_draw_image(
    Int canvas,
    Int id,
    Float sx, Float sy, Float sw, Float sh,
    Float dx, Float dy, Float dw, Float dh,
    Bool hasSrc
) {
    CanvasAccess access = acquireCanvas(canvas);
    SkCanvas *c = access ? access.slot->canvas.get() : NULL;
    if (c == NULL) {
        return (Bool)false;
    }
    std::unordered_map<int, sk_sp<SkImage>>::iterator found = access.ctx->images.find((int)id);
    if (found == access.ctx->images.end() || !found->second) {
        return (Bool)false;   // 未上传：调用方 upload 后重试
    }

    SkRect dst = SkRect::MakeXYWH((SkScalar)dx, (SkScalar)dy, (SkScalar)dw, (SkScalar)dh);
    if ((bool)hasSrc) {
        SkRect src = SkRect::MakeXYWH((SkScalar)sx, (SkScalar)sy, (SkScalar)sw, (SkScalar)sh);
        c->drawImageRect(found->second.get(), src, dst, SkSamplingOptions(), nullptr,
                         SkCanvas::kFast_SrcRectConstraint);
    } else {
        c->drawImageRect(found->second.get(), dst, SkSamplingOptions(), nullptr);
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

// 阴影遮罩是 (w, h, radius, sigma, color) 的纯函数缓存，跨上下文共享；自己的锁。
std::mutex g_shadowMutex;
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
    // 函数内静态的初始化自 C++11 起线程安全（只算一次、之后只读），不再手写 lazy。
    static const bool off = [] {
        const char *v = std::getenv("DRIFT_NO_SHADOW_CACHE");
        return v != NULL && v[0] == '1';
    }();
    return off;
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
    CanvasAccess access = acquireCanvas(canvas);
    SkiaSlot *slot = access.slot;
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
    {
        std::lock_guard<std::mutex> shadowLock(g_shadowMutex);
        for (size_t i = 0; i < g_shadowMasks.size(); i++) {
            if (g_shadowMasks[i].key == key) {
                mask = g_shadowMasks[i].image;
                g_shadowMasks[i].lastUsed = ++g_shadowClock;
                break;
            }
        }
    }
    if (mask == nullptr) {
        // 锁外建（离屏表面分配 + 高斯模糊较慢，不该挡别的窗口画阴影），建完回锁内去重插入：
        // 并发两线程同时 miss 同一形状 ⇒ 只留先插入的那张，后到的直接复用它（不重复占预算）。
        sk_sp<SkImage> built = buildShadowMask(iw, ih, (SkScalar)radius, sigma, pad, color);
        if (built == nullptr) {
            // 建不出离屏表面（内存/尺寸极端）⇒ 这一帧按老路画，不丢阴影
            drawShadowDirect(c, (SkScalar)x, (SkScalar)y, (SkScalar)w, (SkScalar)h,
                             color, (SkScalar)radius, (SkScalar)dx, (SkScalar)dy, (SkScalar)sigma);
            return;
        }
        std::lock_guard<std::mutex> shadowLock(g_shadowMutex);
        bool found = false;
        for (size_t i = 0; i < g_shadowMasks.size(); i++) {
            if (g_shadowMasks[i].key == key) {
                mask = g_shadowMasks[i].image;
                g_shadowMasks[i].lastUsed = ++g_shadowClock;
                found = true;
                break;
            }
        }
        if (!found) {
            evictShadowMasks(bytes);
            ShadowMask entry;
            entry.key = key;
            entry.image = built;
            entry.lastUsed = ++g_shadowClock;
            g_shadowMasks.push_back(entry);
            g_shadowMaskBytes += bytes;
            mask = built;
        }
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
    CanvasAccess access = acquireCanvas(canvas);
    SkCanvas *c = access ? access.slot->canvas.get() : NULL;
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
    CanvasAccess access = acquireCanvas(canvas);
    SkCanvas *c = access ? access.slot->canvas.get() : NULL;
    if (c != NULL) {
        c->restore();
    }
}

// ── 层光栅缓存：离屏快照（保留 alpha）────────────────────────────────────
// ★ 不走 `read_pixels`：那条路把 alpha 钉成 0xFF（贴屏口径）。层位图要保留透明，
//   所以在桥侧把位图拷成 `SkImage`，按 id 登记；`draw_layer_image` 按设备像素
//   1:1 合成（最近邻，位置是整数设备像素），`release_layer_image` 在缓存淘汰时
//   释放。id 与预算由 PHP 的 `RasterCache` 管，本桥只按号存取。表归上下文。

Bool php_drift_skia_canvas_snapshot_image(Int canvas, Int imageId) {
    CanvasAccess access = acquireCanvas(canvas);
    if (!access) {
        return false;
    }
    SkiaSlot *slot = access.slot;
    SkPixmap pm;
    if (!slot->bitmap.peekPixels(&pm)) {
        return false;
    }
    sk_sp<SkImage> img = SkImages::RasterFromPixmapCopy(pm);
    if (!img) {
        return false;
    }
    access.ctx->layerImages[(int)imageId] = img;
    return true;
}

void php_drift_skia_draw_layer_image(Int canvas, Int imageId, Float x, Float y) {
    CanvasAccess access = acquireCanvas(canvas);
    SkCanvas *c = access ? access.slot->canvas.get() : NULL;
    if (c == NULL) {
        return;
    }
    std::unordered_map<int, sk_sp<SkImage>>::iterator it = access.ctx->layerImages.find((int)imageId);
    if (it == access.ctx->layerImages.end() || !it->second) {
        return;
    }
    SkSamplingOptions sampling(SkFilterMode::kNearest);
    c->drawImage(it->second.get(), (SkScalar)x, (SkScalar)y, sampling, nullptr);
}

void php_drift_skia_release_layer_image(Int context, Int imageId) {
    ContextAccess access = acquireContext(context);
    if (!access) {
        return;
    }
    access.ctx->layerImages.erase((int)imageId);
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
 * 不能用"放大层 bounds 3σ"绕开：`saveLayer` 种子来自当前画布，当前裁剪会把种子一起
 * 裁到可见矩形 ⇒ 放大那圈是空的，暗边还在；Skia 的 clipRect 只求交，无法临时取消。
 * 正解是 `kClamp`：界外取样钳到边缘像素（Flutter `ImageFilter.blur` 默认也是 clamp）⇒
 * 层 bounds 等于可见矩形，无暗边、矩形外一个像素不动，还省一次 save/clip。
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
    CanvasAccess access = acquireCanvas(canvas);
    SkCanvas *c = access ? access.slot->canvas.get() : NULL;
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
    CanvasAccess access = acquireCanvas(canvas);
    SkCanvas *c = access ? access.slot->canvas.get() : NULL;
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
 * ★★ **C2653（只在手写 Skia 调用处踩）**：旧 API `SkGradientShader::MakeLinearGradient(...)`
 *    在新 Skia 下报 **C2653「不是类或命名空间」** —— 它已改成 `SkShaders` 命名空间下的
 *    自由函数（径向 `SkShaders::RadialGradient`）。照旧教程写桥编译期就炸，但 PHP smoke
 *    有假桥兜底 ⇒ **T1 全绿，只有 T2 真机构建看得见**（改 Skia 桥必须过 T2）。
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
    CanvasAccess access = acquireCanvas(handle);
    SkiaSlot *slot = access.slot;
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
    CanvasAccess access = acquireCanvas(handle);
    SkiaSlot *slot = access.slot;
    if (slot == NULL) {
        return;
    }
    SkScalar intervals[2] = { (SkScalar)on, (SkScalar)off };
    slot->dash = SkDashPathEffect::Make(SkSpan<const SkScalar>(intervals, 2), (SkScalar)phase);
}

/** 清空画布当前源（每笔绘制后调用，避免源泄漏到下一笔）。 */
void php_drift_skia_clear_source(Int handle) {
    CanvasAccess access = acquireCanvas(handle);
    SkiaSlot *slot = access.slot;
    if (slot == NULL) {
        return;
    }
    slot->shader = nullptr;
    slot->dash = nullptr;
}

/** 把矩形区域替换为底色（kSrc：替换而非混合，与 clear() 同语义）。 */
void php_drift_skia_clear_rect(Int canvas, Float x, Float y, Float w, Float h, Int rgba) {
    CanvasAccess access = acquireCanvas(canvas);
    SkCanvas *c = access ? access.slot->canvas.get() : NULL;
    if (c == NULL || w <= 0.0f || h <= 0.0f) {
        return;
    }
    c->save();
    c->clipRect(SkRect::MakeXYWH((SkScalar)x, (SkScalar)y, (SkScalar)w, (SkScalar)h), false);
    c->drawColor((SkColor)(uint32_t)rgba, SkBlendMode::kSrc);
    c->restore();
}

// ── 字形提交：整段 TextBlob ────────────────────────────────────────────────
// 一个 run 只有一个字体面（回退分段在文本系统完成）⇒ 一次 `MakeFromPosGlyphs`
// 提交整段，Skia 只建一次 run 表与掩码管理。
// ★ 不做 blob 缓存：`Paragraph` 把缓存归 `TextMetricsProvider`（见其 docblock），
//   而 `GlyphRun::withColor()` 会产新对象、`glyphs` 是值数组 ⇒ 没有稳定身份可用。
// ★ `DRIFT_NO_TEXTBLOB=1` 退回逐字 `drawGlyphs`：像素等价要用**同一份二进制**对照。

/** 逐字路径（A/B 对照与 blob 建不出来时的退路） */
static void drawGlyphsPerGlyph(
    SkCanvas *c,
    const char *data,
    int n,
    SkScalar fontSize,
    SkColor color,
    SkTypeface *face
) {
    SkFont font(sk_ref_sp(face), fontSize);
    font.setSubpixel(true);
    font.setEdging(SkFont::Edging::kAntiAlias);

    SkPaint paint;
    paint.setAntiAlias(true);
    paint.setColor(color);

    const char *p = data;
    for (int i = 0; i < n; i++) {
        int32_t glyphId;
        float penX;
        float baselineY;
        memcpy(&glyphId, p, 4u);
        memcpy(&penX, p + 4u, 4u);
        memcpy(&baselineY, p + 8u, 4u);
        p += 12u;
        if (glyphId == 0) {
            continue;   // 缺字不画 .notdef 方框
        }
        SkGlyphID glyph = (SkGlyphID)(uint32_t)glyphId;
        SkPoint point = SkPoint::Make((SkScalar)penX, (SkScalar)baselineY);
        c->drawGlyphs(
            SkSpan<const SkGlyphID>(&glyph, 1),
            SkSpan<const SkPoint>(&point, 1),
            SkPoint::Make(0, 0),
            font,
            paint
        );
    }
}

void php_drift_skia_draw_glyphs(
    Int canvas,
    String fontKey,
    Float fontSize,
    Int rgba,
    String data,
    Int count
) {
    CanvasAccess access = acquireCanvas(canvas);
    SkCanvas *c = access ? access.slot->canvas.get() : NULL;
    const int n = (int)count;
    if (c == NULL || n <= 0 || fontSize <= 0.0) {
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

    const std::string key(fontKey.data(), fontKey.length());
    sk_sp<SkTypeface> face = typefaceForKey(key);
    if (!face) {
        return;   // typefaceForKey 已写一次 stderr
    }

    const SkColor color = (SkColor)(uint32_t)rgba;

    // ★ 只读一次：本函数每个 glyph run **每帧**都进，而 `getenv` 要遍历整个环境块
    //   并加锁（Windows 上是 `_getenv` 的线性查找）。这是"启动时给一个值"的 A/B
    //   开关，不是运行期开关 —— 缓存它不改变任何可观察行为。
    static const bool noTextBlob = envDisabled("DRIFT_NO_TEXTBLOB");
    if (noTextBlob) {
        drawGlyphsPerGlyph(c, data.data(), n, (SkScalar)fontSize, color, face.get());
        return;
    }

    // 静态缓冲：一帧内多个 run 顺序处理，复用避免每 run 一次分配。
    // 每线程一份复用缓冲：并发绘制时互不踩踏，也不占全局状态。
    thread_local std::vector<SkGlyphID> glyphs;
    thread_local std::vector<SkPoint> points;
    glyphs.clear();
    points.clear();

    const char *p = data.data();
    for (int i = 0; i < n; i++) {
        int32_t glyphId;
        float penX;
        float baselineY;
        memcpy(&glyphId, p, 4u);
        memcpy(&penX, p + 4u, 4u);
        memcpy(&baselineY, p + 8u, 4u);
        p += stride;
        if (glyphId == 0) {
            continue;   // 缺字不画 .notdef 方框
        }
        glyphs.push_back((SkGlyphID)(uint32_t)glyphId);
        points.push_back(SkPoint::Make((SkScalar)penX, (SkScalar)baselineY));
    }
    if (glyphs.empty()) {
        return;
    }

    SkFont font(face, (SkScalar)fontSize);
    font.setSubpixel(true);
    font.setEdging(SkFont::Edging::kAntiAlias);

    SkPaint paint;
    paint.setAntiAlias(true);
    paint.setColor(color);

    sk_sp<SkTextBlob> blob = SkTextBlob::MakeFromPosGlyphs(
        SkSpan<const SkGlyphID>(glyphs.data(), glyphs.size()),
        SkSpan<const SkPoint>(points.data(), points.size()),
        font
    );
    if (blob) {
        c->drawTextBlob(blob.get(), 0, 0, paint);
    } else {
        // 极罕见（内存/尺寸极端）。不静默：画半段字比整段不画更难查。
        fprintf(
            stderr,
            "drift_skia_draw_glyphs: TextBlob 建不出来（%d 字形）—— 这一段不画\n",
            (int)glyphs.size()
        );
    }
}

// 预打包 run：20 字节/字（int32 字形号 + double 相对 x + double 相对 y）。
// 坐标是相对段落原点的逻辑坐标 ⇒ 这里一次施加 `(origin + rel) × dpr` 再取整，
// 与 PHP 侧旧 `round(deviceX(pen + offset))` 同式（origin 参与取整，不先取整再平移）。
void php_drift_skia_draw_glyphs_packed(
    Int canvas,
    String fontKey,
    Float fontSize,
    Int rgba,
    String data,
    Int count,
    Float originX,
    Float originY,
    Float dpr
) {
    CanvasAccess access = acquireCanvas(canvas);
    SkCanvas *c = access ? access.slot->canvas.get() : NULL;
    const int n = (int)count;
    if (c == NULL || n <= 0 || fontSize <= 0.0 || dpr <= 0.0) {
        return;
    }

    const size_t stride = 20u;
    if (data.length() < (size_t)n * stride) {
        fprintf(
            stderr,
            "drift_skia_draw_glyphs_packed: 缓冲短于 %d×%zu（实际 %zu 字节）—— 整段不画\n",
            n,
            stride,
            (size_t)data.length()
        );
        return;
    }

    const std::string key(fontKey.data(), fontKey.length());
    sk_sp<SkTypeface> face = typefaceForKey(key);
    if (!face) {
        return;
    }

    const SkColor color = (SkColor)(uint32_t)rgba;
    const double ox = (double)originX;
    const double oy = (double)originY;
    const double d = (double)dpr;

    // 每线程一份复用缓冲：并发绘制时互不踩踏，也不占全局状态。
    thread_local std::vector<SkGlyphID> glyphs;
    thread_local std::vector<SkPoint> points;
    glyphs.clear();
    points.clear();

    const char *p = data.data();
    for (int i = 0; i < n; i++) {
        int32_t glyphId;
        double relX;
        double relY;
        memcpy(&glyphId, p, 4u);
        memcpy(&relX, p + 4u, 8u);
        memcpy(&relY, p + 12u, 8u);
        p += stride;
        if (glyphId == 0) {
            continue;
        }
        glyphs.push_back((SkGlyphID)(uint32_t)glyphId);
        points.push_back(SkPoint::Make(
            (SkScalar)std::round((ox + relX) * d),
            (SkScalar)std::round((oy + relY) * d)
        ));
    }
    if (glyphs.empty()) {
        return;
    }

    SkFont font(face, (SkScalar)fontSize);
    font.setSubpixel(true);
    font.setEdging(SkFont::Edging::kAntiAlias);

    SkPaint paint;
    paint.setAntiAlias(true);
    paint.setColor(color);

    // 与 `draw_glyphs` 同口径的 A/B 开关：`DRIFT_NO_TEXTBLOB=1` 退回逐字
    static const bool noTextBlob = envDisabled("DRIFT_NO_TEXTBLOB");
    if (noTextBlob) {
        for (size_t i = 0; i < glyphs.size(); i++) {
            c->drawGlyphs(
                SkSpan<const SkGlyphID>(&glyphs[i], 1),
                SkSpan<const SkPoint>(&points[i], 1),
                SkPoint::Make(0, 0),
                font,
                paint
            );
        }
        return;
    }

    sk_sp<SkTextBlob> blob = SkTextBlob::MakeFromPosGlyphs(
        SkSpan<const SkGlyphID>(glyphs.data(), glyphs.size()),
        SkSpan<const SkPoint>(points.data(), points.size()),
        font
    );
    if (blob) {
        c->drawTextBlob(blob.get(), 0, 0, paint);
    } else {
        fprintf(
            stderr,
            "drift_skia_draw_glyphs_packed: TextBlob 建不出来（%d 字形）—— 这一段不画\n",
            (int)glyphs.size()
        );
    }
}

// ══════════════════════════════════════════════════════════════ 取回像素 ══

String php_drift_skia_read_pixels(Int canvas) {
    CanvasAccess access = acquireCanvas(canvas);
    SkiaSlot *slot = access.slot;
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
// ★ 锁只保护到这里为止（取指针 + 尺寸）：返回后画布表读锁与上下文锁都已释放，
//   若别的线程对同一画布绘制/销毁，指针内容会变。当前唯一调用方是 UI 线程的
//   present（与绘制同线程串行）⇒ 安全；将来若出现并发绘制线程，需在此处锁内
//   拷贝或改成调用方持画布级锁。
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

    CanvasAccess access = acquireCanvas((Int)canvas);
    if (!access) {
        return false;
    }
    SkiaSlot *slot = access.slot;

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
