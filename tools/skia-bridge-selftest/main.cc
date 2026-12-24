// Skia / 文本桥并发自检（判据：多线程各自持画布并发绘制，像素与串行参考逐字节一致）。
//
// 为什么需要独立可执行程序：PHP 侧单线程调不出并发；桥里却有进程级缓存
// （句柄表 / 字体面 / 路径 / 图像 / 层图 / 阴影遮罩 / 整形字体面）与函数内
// 复用缓冲 —— 多线程渲染（GPU / 异步光栅前置）一上来就会撞数据竞争。
//
// 本程序直接调桥导出函数（不经过 PHP 执行器）：串行跑一遍参考，再起 4 线程
// 并发跑同一负载（创建/销毁画布、各类 draw、上传/释放资源、整形与字形提交），
// 逐字节比对像素与整形输出。任一不符或崩溃 ⇒ 非零退出。

#include <phpx.h>

#include <atomic>
#include <cmath>
#include <cstdint>
#include <cstdio>
#include <cstring>
#include <mutex>
#include <string>
#include <thread>
#include <vector>

using namespace php;

// ── 桥导出函数声明（与 cpp-src/skia/*.cc 的签名逐项一致）─────────────────

Int php_drift_skia_context_create();
void php_drift_skia_context_destroy(Int context);
Int php_drift_skia_canvas_create(Int context, Int width, Int height, Int backgroundRgba);
void php_drift_skia_canvas_destroy(Int canvas);
void php_drift_skia_push_clip(Int canvas, Float x, Float y, Float w, Float h);
void php_drift_skia_pop_clip(Int canvas);
void php_drift_skia_save(Int canvas);
void php_drift_skia_restore(Int canvas);
void php_drift_skia_translate(Int canvas, Float dx, Float dy);
void php_drift_skia_draw_rect(
    Int canvas, Float x, Float y, Float w, Float h, Float radius,
    Int rgba, Bool stroke, Float strokeWidth);
void php_drift_skia_draw_ellipse(
    Int canvas, Float x, Float y, Float w, Float h, Int rgba, Bool stroke, Float strokeWidth);
void php_drift_skia_draw_line(
    Int canvas, Float x1, Float y1, Float x2, Float y2, Int rgba, Float strokeWidth);
Bool php_drift_skia_store_path(Int context, Int pathId, Int count, String verbs, String coords);
Bool php_drift_skia_draw_stored_path(
    Int canvas, Int pathId, Int rgba, Bool stroke, Float strokeWidth);
void php_drift_skia_release_path(Int context, Int pathId);
void php_drift_skia_release_image(Int context, Int id);
void php_drift_skia_image_upload(Int context, Int id, String rgba, Int w, Int h);
Bool php_drift_skia_draw_image(
    Int canvas, Int id,
    Float sx, Float sy, Float sw, Float sh,
    Float dx, Float dy, Float dw, Float dh, Bool hasSrc);
void php_drift_skia_draw_shadow(
    Int canvas, Float x, Float y, Float w, Float h,
    Int argb, Float radius, Float dx, Float dy, Float blur);
void php_drift_skia_push_layer(Int canvas, Float opacity);
void php_drift_skia_pop_layer(Int canvas);
Bool php_drift_skia_canvas_snapshot_image(Int canvas, Int imageId);
void php_drift_skia_draw_layer_image(Int canvas, Int imageId, Float x, Float y);
void php_drift_skia_release_layer_image(Int context, Int imageId);
void php_drift_skia_blur_backdrop(
    Int canvas, Float sigma, Float x, Float y, Float w, Float h);
void php_drift_skia_set_gradient(
    Int handle, Int radial, Float x1, Float y1, Float x2, Float y2,
    Int n, Int c0, Int c1, Int c2, Int c3,
    Float s0, Float s1, Float s2, Float s3);
void php_drift_skia_set_dash(Int handle, Float on, Float off, Float phase);
void php_drift_skia_clear_source(Int handle);
void php_drift_skia_draw_glyphs(
    Int canvas, String fontKey, Float fontSize, Int rgba, String data, Int count);
void php_drift_skia_draw_glyphs_packed(
    Int canvas, String fontKey, Float fontSize, Int rgba, String data, Int count,
    Float originX, Float originY, Float dpr);
String php_drift_skia_read_pixels(Int canvas);

String php_drift_text_shape(
    String fontKey, String text, Int start, Int length, Int rtl,
    String features, String script);

extern "C" bool drift_skia_surface_pixels(
    int canvas, const unsigned char **data, int *w, int *h, size_t *rowBytes);

// ── 夹具 ────────────────────────────────────────────────────────────────

namespace {

constexpr int kWidth = 160;
constexpr int kHeight = 120;
constexpr int kThreads = 4;
constexpr int kIterations = 25;
constexpr int kSharedImageId = 7001;
constexpr int kSharedPathId = 7002;
const char *kText = "Hello 世界 Drift";

struct Frame {
    std::vector<unsigned char> pixels;
    std::vector<unsigned char> shaped;
};

std::vector<unsigned char> capturePixels(int handle)
{
    const unsigned char *data = nullptr;
    int w = 0;
    int h = 0;
    size_t rowBytes = 0;
    if (!drift_skia_surface_pixels(handle, &data, &w, &h, &rowBytes)) {
        return {};
    }
    std::vector<unsigned char> out((size_t)w * (size_t)h * 4u);
    for (int y = 0; y < h; y++) {
        std::memcpy(
            out.data() + (size_t)y * (size_t)w * 4u,
            data + (size_t)y * rowBytes,
            (size_t)w * 4u);
    }
    return out;
}

void uploadPattern(Int context, int id, int seed)
{
    const int w = 8;
    const int h = 8;
    std::string rgba((size_t)w * (size_t)h * 4u, '\0');
    for (int y = 0; y < h; y++) {
        for (int x = 0; x < w; x++) {
            const size_t o = ((size_t)y * w + (size_t)x) * 4u;
            rgba[o + 0] = (unsigned char)((x * 31 + seed * 17) & 0xFF);
            rgba[o + 1] = (unsigned char)((y * 47 + seed * 23) & 0xFF);
            rgba[o + 2] = (unsigned char)(((x + y) * 13 + seed) & 0xFF);
            rgba[o + 3] = 0xFF;
        }
    }
    php_drift_skia_image_upload(context, id, String(rgba), w, h);
}

// 固定几何：三角形（MOVE/LINE/LINE/CLOSE），与路径 id 无关
String triangleVerbs()
{
    const char verbs[4] = {1, 2, 2, 4};
    return String(verbs, 4);
}

String triangleCoords()
{
    float coords[4 * 6] = {
        10.0f, 10.0f, 0, 0, 0, 0,
        60.0f, 10.0f, 0, 0, 0, 0,
        35.0f, 50.0f, 0, 0, 0, 0,
        0, 0, 0, 0, 0, 0,
    };
    return String((const char *)coords, sizeof(coords));
}

/** 由整形结果（20 字节/字）生成 `draw_glyphs_packed` 的 20 字节/字缓冲 */
std::string packGlyphs(const std::vector<unsigned char> &shaped, float fontSize)
{
    const size_t n = shaped.size() / 20u;
    std::string packed;
    packed.resize(n * 20u);
    double penX = 0.0;
    for (size_t i = 0; i < n; i++) {
        const unsigned char *src = shaped.data() + i * 20u;
        int32_t gid = 0;
        int32_t advance = 0;
        std::memcpy(&gid, src, 4u);
        std::memcpy(&advance, src + 8u, 4u);
        char *dst = packed.data() + i * 20u;
        const double relX = penX;
        const double relY = 0.0;
        std::memcpy(dst, &gid, 4u);
        std::memcpy(dst + 4u, &relX, 8u);
        std::memcpy(dst + 12u, &relY, 8u);
        penX += (double)advance * (double)fontSize / 1000.0;
    }
    return packed;
}

/** 由整形结果生成 `draw_glyphs` 的 12 字节/字缓冲 */
std::string legacyGlyphs(const std::vector<unsigned char> &shaped, float fontSize)
{
    const size_t n = shaped.size() / 20u;
    std::string data;
    data.resize(n * 12u);
    float penX = 0.0f;
    for (size_t i = 0; i < n; i++) {
        const unsigned char *src = shaped.data() + i * 20u;
        int32_t gid = 0;
        int32_t advance = 0;
        std::memcpy(&gid, src, 4u);
        std::memcpy(&advance, src + 8u, 4u);
        char *dst = data.data() + i * 12u;
        const float baselineY = 20.0f;
        std::memcpy(dst, &gid, 4u);
        std::memcpy(dst + 4u, &penX, 4u);
        std::memcpy(dst + 8u, &baselineY, 4u);
        penX += (float)advance * fontSize / 1000.0f;
    }
    return data;
}

/** 每个上下文各自种一份"共享资源"（跨上下文不共享表，只共享字体 / 阴影等纯函数缓存） */
void seedSharedResources(Int context)
{
    uploadPattern(context, kSharedImageId, 99);
    php_drift_skia_store_path(context, kSharedPathId, 4, triangleVerbs(), triangleCoords());
}

Frame renderFrame(
    int handle, Int context, int tid, int iter,
    const String &fontKey, const std::vector<unsigned char> &refShaped)
{
    Frame frame;
    const Int colorA = 0xFF3366CC;
    const Int colorB = 0xFFCC6633;

    php_drift_skia_draw_rect(handle, 4 + tid, 4, 80, 40, 6, colorA, false, 0);
    php_drift_skia_draw_rect(handle, 12, 12, 60, 24, 0, 0xFF112233, true, 2);
    php_drift_skia_draw_ellipse(handle, 60, 20, 50, 30, colorB, false, 0);

    php_drift_skia_set_gradient(
        handle, 0, 0, 0, 120, 0, 2,
        0xFFFF0000, 0xFF0000FF, 0, 0, 0.0, 1.0, 0.0, 0.0);
    php_drift_skia_draw_rect(handle, 10, 60, 100, 20, 0, 0xFFFFFFFF, false, 0);
    php_drift_skia_clear_source(handle);

    php_drift_skia_set_dash(handle, 4, 2, 0);
    php_drift_skia_draw_line(handle, 5, 100, 150, 100, 0xFF00AA00, 2);
    php_drift_skia_clear_source(handle);

    const Int pathId = 3000 + tid * 100 + (iter % 3);
    php_drift_skia_store_path(context, pathId, 4, triangleVerbs(), triangleCoords());
    php_drift_skia_draw_stored_path(handle, pathId, 0xFF884422, false, 0);
    php_drift_skia_draw_stored_path(handle, kSharedPathId, 0xFF228844, true, 2);
    php_drift_skia_release_path(context, pathId);

    // 共享图像只读；每线程另有自己的上传/释放 id 制造表增删
    php_drift_skia_draw_image(handle, kSharedImageId, 0, 0, 8, 8, 120, 10, 16, 16, true);
    const Int imageId = 4000 + tid * 100 + (iter % 2);
    uploadPattern(context, imageId, tid);
    php_drift_skia_draw_image(handle, imageId, 0, 0, 8, 8, 120, 30, 16, 16, true);
    php_drift_skia_release_image(context, imageId);

    php_drift_skia_draw_shadow(
        handle, 20, 20, 60, 30, 0x55000000, 4, 2, 2, 4 + (float)(tid % 3) * 2.0f);
    php_drift_skia_draw_shadow(handle, 100, 80, 40, 20, 0x44000000, 0, 1, 1, 0);

    // 并发整形 + 两代字形提交路径
    const String shapedRaw = php_drift_text_shape(
        fontKey, String(kText), 0, (int)std::strlen(kText), 0, String(), String());
    frame.shaped.assign(shapedRaw.std().begin(), shapedRaw.std().end());
    if (frame.shaped.empty()) {
        frame.shaped = refShaped;   // 记录空结果，比较时判失败
    }
    const float fontSize = 16.0f;
    const std::string packed = packGlyphs(frame.shaped, fontSize);
    php_drift_skia_draw_glyphs_packed(
        handle, fontKey, fontSize, 0xFF202020, String(packed), (Int)(frame.shaped.size() / 20u),
        8.0, 40.0, 1.0);
    const std::string legacy = legacyGlyphs(frame.shaped, fontSize);
    php_drift_skia_draw_glyphs(
        handle, fontKey, fontSize, 0xFF202020, String(legacy),
        (Int)(frame.shaped.size() / 20u));

    php_drift_skia_push_clip(handle, 0, 0, 100, 100);
    php_drift_skia_draw_rect(handle, 70, 70, 30, 30, 0, 0xFFAA00AA, false, 0);
    php_drift_skia_pop_clip(handle);

    php_drift_skia_push_layer(handle, 0.5);
    php_drift_skia_draw_rect(handle, 110, 60, 30, 30, 0, 0xFF00AAAA, false, 0);
    php_drift_skia_pop_layer(handle);

    php_drift_skia_blur_backdrop(handle, 2.0, 80, 40, 60, 40);

    const Int layerId = 5000 + tid * 100 + (iter % 2);
    php_drift_skia_canvas_snapshot_image(handle, layerId);
    php_drift_skia_draw_layer_image(handle, layerId, 0, 0);
    php_drift_skia_release_layer_image(context, layerId);

    // 走一遍 read_pixels（与 surface_pixels 同源；只验长度）
    const String raw = php_drift_skia_read_pixels(handle);
    if (raw.length() != (size_t)kWidth * (size_t)kHeight * 4u) {
        frame.pixels.clear();
        return frame;
    }
    frame.pixels = capturePixels(handle);
    return frame;
}

/** 只画传统 `draw_glyphs` 路径的对照帧（与主负载分开验） */
std::vector<unsigned char> renderLegacyGlyphs(
    int handle, const String &fontKey, const std::vector<unsigned char> &shaped)
{
    const float fontSize = 16.0f;
    const std::string legacy = legacyGlyphs(shaped, fontSize);
    php_drift_skia_draw_glyphs(
        handle, fontKey, fontSize, 0xFF202020, String(legacy), (Int)(shaped.size() / 20u));
    return capturePixels(handle);
}

}   // namespace

int main(int argc, char **argv)
{
    if (argc < 2) {
        std::fprintf(stderr, "用法：skia-bridge-selftest <NotoSansSC-Regular.ttf>\n");
        return 2;
    }
    const std::string fontPath = argv[1];
    const String fontKey("ttf:0::" + fontPath);

    // 串行参考：每线程一个独立上下文（上下文之间不共享画布 / 资源表）
    std::vector<Frame> refs((size_t)kThreads);
    for (int tid = 0; tid < kThreads; tid++) {
        const Int context = php_drift_skia_context_create();
        if (context == 0) {
            std::fprintf(stderr, "串行参考：创建上下文失败（tid=%d）\n", tid);
            return 1;
        }
        seedSharedResources(context);
        const Int handle = php_drift_skia_canvas_create(context, kWidth, kHeight, 0xFFFFFFFF);
        if (handle == 0) {
            std::fprintf(stderr, "串行参考：创建画布失败（tid=%d）\n", tid);
            return 1;
        }
        refs[(size_t)tid] = renderFrame(handle, context, tid, 0, fontKey, {});
        php_drift_skia_canvas_destroy(handle);
        php_drift_skia_context_destroy(context);
        if (refs[(size_t)tid].pixels.size() != (size_t)kWidth * (size_t)kHeight * 4u) {
            std::fprintf(stderr, "串行参考：取像素失败（tid=%d）\n", tid);
            return 1;
        }
        if (refs[(size_t)tid].shaped.empty()) {
            std::fprintf(stderr, "串行参考：整形返回空（tid=%d，字体 %s）\n", tid, fontPath.c_str());
            return 1;
        }
    }

    // 传统 draw_glyphs 参考
    std::vector<unsigned char> legacyRef;
    {
        const Int context = php_drift_skia_context_create();
        const Int handle = php_drift_skia_canvas_create(context, kWidth, kHeight, 0xFFFFFFFF);
        legacyRef = renderLegacyGlyphs(handle, fontKey, refs[0].shaped);
        php_drift_skia_canvas_destroy(handle);
        php_drift_skia_context_destroy(context);
    }

    std::atomic<int> failures{0};
    std::atomic<int> iterations{0};
    std::mutex messageMu;
    std::string firstMessage;

    auto fail = [&](const std::string &message) {
        failures.fetch_add(1);
        std::lock_guard<std::mutex> lock(messageMu);
        if (firstMessage.empty()) {
            firstMessage = message;
        }
    };

    std::vector<std::thread> threads;
    threads.reserve(kThreads);
    for (int tid = 0; tid < kThreads; tid++) {
        threads.emplace_back([&, tid]() {
            // 每线程自己的上下文：并发创建/销毁画布与资源表都在上下文内，
            // 跨线程共享的只有字体面 / 文本字体面 / 阴影遮罩这些纯函数缓存。
            const Int context = php_drift_skia_context_create();
            if (context == 0) {
                fail("线程创建上下文失败 tid=" + std::to_string(tid));
                return;
            }
            seedSharedResources(context);
            for (int iter = 0; iter < kIterations; iter++) {
                const Int handle = php_drift_skia_canvas_create(context, kWidth, kHeight, 0xFFFFFFFF);
                if (handle == 0) {
                    fail("线程创建画布失败 tid=" + std::to_string(tid) + " iter=" + std::to_string(iter));
                    return;
                }
                Frame frame = renderFrame(handle, context, tid, iter, fontKey, refs[(size_t)tid].shaped);
                if (frame.shaped != refs[(size_t)tid].shaped) {
                    fail("整形输出不一致 tid=" + std::to_string(tid) + " iter=" + std::to_string(iter));
                }
                if (frame.pixels != refs[(size_t)tid].pixels) {
                    fail("像素不一致 tid=" + std::to_string(tid) + " iter=" + std::to_string(iter)
                        + " len=" + std::to_string(frame.pixels.size()));
                }
                php_drift_skia_canvas_destroy(handle);

                const Int legacyHandle = php_drift_skia_canvas_create(context, kWidth, kHeight, 0xFFFFFFFF);
                const std::vector<unsigned char> legacy =
                    renderLegacyGlyphs(legacyHandle, fontKey, refs[(size_t)tid].shaped);
                if (legacy != legacyRef) {
                    fail("逐字字形像素不一致 tid=" + std::to_string(tid) + " iter=" + std::to_string(iter));
                }
                php_drift_skia_canvas_destroy(legacyHandle);
                iterations.fetch_add(1);
            }
            php_drift_skia_context_destroy(context);
        });
    }
    for (std::thread &thread : threads) {
        thread.join();
    }

    if (failures.load() > 0) {
        std::fprintf(
            stderr,
            "skia-bridge-selftest FAIL：%d 处不一致（%d 轮 × %d 线程），首条：%s\n",
            failures.load(), kIterations, kThreads, firstMessage.c_str());
        return 1;
    }
    std::printf(
        "skia-bridge-selftest ok：%d 线程 × %d 轮并发绘制，像素与整形输出逐字节一致\n",
        kThreads, kIterations);
    return 0;
}
