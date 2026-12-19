/**
 * Drift 的文本整形桥（A49 的语义层 · HarfBuzz 的最小封装）。
 *
 * 与 PHP 的边界见 `cpp-src/skia/drift_text.stub.php`。本文件**只做两件事**：
 *   ① 按 `fontKey`（`ttf:<路径>`）打开并缓存 `hb_face_t` / `hb_font_t`；
 *   ② 对一段 UTF-8 字节区间跑 `hb_shape`，把字形号、cluster、步进与偏移按固定
 *      二进制回给 PHP。
 *
 * ★ **不做字体发现、不做回退分段、不做断行**：字体面与 run 由 Drift 文本系统
 *   （`DeterministicShaper` + `FontLocator`）决定；本桥只做同一面内的 GSUB/GPOS
 *   （kerning、ligature、mark 定位），并且强制 LTR（bidi 尚未做）。
 * ★ **HarfBuzz 符号静态并入 `skia.lib`**（`skia_use_harfbuzz = true`），deps 不
 *   打包独立 `harfbuzz.lib` 与 `hb*.h` ⇒ 这里手写用到的公开 API 声明（C ABI，
 *   结构体布局多年稳定）。新增用到的 hb API 必须同时补声明并核对上游头。
 * ★ 度量一律回**字体单位**（`hb_font_set_scale(upem, upem)`）：缩放与 DPR 归 PHP
 *   文本系统，桥与字号无关。
 */

#include <phpx.h>

#include <cstdint>
#include <cstdio>
#include <cstdlib>
#include <cstring>
#include <string>
#include <unordered_map>

using namespace php;

namespace {

// ────────────────────────────────────────────────────── HarfBuzz 最小声明 ──

extern "C" {

typedef uint32_t hb_codepoint_t;
typedef int32_t hb_position_t;
typedef uint32_t hb_mask_t;
typedef uint32_t hb_tag_t;
typedef int hb_direction_t;
typedef struct hb_blob_t hb_blob_t;
typedef struct hb_face_t hb_face_t;
typedef struct hb_font_t hb_font_t;
typedef struct hb_buffer_t hb_buffer_t;

typedef union {
    uint32_t u32;
    int32_t i32;
    uint16_t u16[2];
    int16_t i16[2];
    uint8_t u8[4];
    int8_t i8[4];
} hb_var_int_t;

typedef struct {
    hb_codepoint_t codepoint;
    hb_mask_t mask;
    uint32_t cluster;
    hb_var_int_t var1;
    hb_var_int_t var2;
} hb_glyph_info_t;

typedef struct {
    hb_position_t x_advance;
    hb_position_t y_advance;
    hb_position_t x_offset;
    hb_position_t y_offset;
    hb_var_int_t var;
} hb_glyph_position_t;

hb_blob_t *hb_blob_create_from_file_or_fail(const char *file_name);
void hb_blob_destroy(hb_blob_t *blob);
hb_face_t *hb_face_create(hb_blob_t *blob, unsigned int index);
void hb_face_destroy(hb_face_t *face);
unsigned int hb_face_get_upem(hb_face_t *face);
hb_font_t *hb_font_create(hb_face_t *face);
void hb_font_destroy(hb_font_t *font);
void hb_ot_font_set_funcs(hb_font_t *font);
void hb_font_set_scale(hb_font_t *font, int x_scale, int y_scale);
hb_buffer_t *hb_buffer_create(void);
void hb_buffer_destroy(hb_buffer_t *buffer);
void hb_buffer_add_utf8(
    hb_buffer_t *buffer,
    const char *text,
    int text_length,
    unsigned int item_offset,
    int item_length
);
void hb_buffer_set_direction(hb_buffer_t *buffer, hb_direction_t direction);
void hb_buffer_guess_segment_properties(hb_buffer_t *buffer);
unsigned int hb_buffer_get_length(hb_buffer_t *buffer);
hb_glyph_info_t *hb_buffer_get_glyph_infos(hb_buffer_t *buffer, unsigned int *length);
hb_glyph_position_t *hb_buffer_get_glyph_positions(hb_buffer_t *buffer, unsigned int *length);
void hb_shape(
    hb_font_t *font,
    hb_buffer_t *buffer,
    const void *features,
    unsigned int num_features
);

}   // extern "C"

/** `HB_DIRECTION_LTR` / `HB_DIRECTION_RTL`（hb-common.h 固定为 4 / 5） */
const hb_direction_t DIRECTION_LTR = 4;
const hb_direction_t DIRECTION_RTL = 5;

/** 每个输出字形 20 字节：`[gid u32][cluster u32][advance i32][offsetX i32][offsetY i32]` */
const size_t GLYPH_STRIDE = 20u;

/** 启动期诊断开关：`DRIFT_TEXT_SHAPE_TRACE=1` 时每次整形写一行 stderr（只认 "1"）。 */
bool traceEnabled() {
    static const char *value = std::getenv("DRIFT_TEXT_SHAPE_TRACE");
    return value != NULL && std::strcmp(value, "1") == 0;
}

/** 打开失败的字体面也缓存：同一坏键不会每帧重试打开 + 刷 stderr。 */
struct TextFaceSlot {
    bool tried = false;
    hb_face_t *face = nullptr;
    hb_font_t *font = nullptr;
    unsigned int upem = 1000;
};

// ★ 进程生命周期不释放（与 `g_typefaces` 同）：静态析构顺序不可控，而字体缓存
//   是常驻资源。整形在 UI 线程单线程调用，`hb_font_t` 不做跨线程共享。
std::unordered_map<std::string, TextFaceSlot> g_textFaces;

TextFaceSlot *slotForKey(const std::string &key) {
    std::unordered_map<std::string, TextFaceSlot>::iterator found = g_textFaces.find(key);
    if (found != g_textFaces.end()) {
        return &found->second;
    }

    TextFaceSlot &slot = g_textFaces[key];
    slot.tried = true;

    if (key.size() <= 4u || key.compare(0, 4u, "ttf:") != 0) {
        fprintf(stderr, "drift_text_shape: 无法解析 fontKey=%s —— 退回逐码点\n", key.c_str());
        return &slot;
    }

    const char *path = key.c_str() + 4;
    hb_blob_t *blob = hb_blob_create_from_file_or_fail(path);
    if (blob == nullptr) {
        fprintf(stderr, "drift_text_shape: 打不开字体 %s —— 退回逐码点\n", path);
        return &slot;
    }
    hb_face_t *face = hb_face_create(blob, 0);
    if (face == nullptr) {
        hb_blob_destroy(blob);
        fprintf(stderr, "drift_text_shape: 建不出 hb_face %s —— 退回逐码点\n", path);
        return &slot;
    }
    unsigned int upem = hb_face_get_upem(face);
    if (upem == 0u) {
        upem = 1000u;
    }
    hb_font_t *font = hb_font_create(face);
    if (font == nullptr) {
        hb_face_destroy(face);
        hb_blob_destroy(blob);
        fprintf(stderr, "drift_text_shape: 建不出 hb_font %s —— 退回逐码点\n", path);
        return &slot;
    }
    hb_ot_font_set_funcs(font);
    hb_font_set_scale(font, (int)upem, (int)upem);

    // face 持有 blob 引用 ⇒ 本地这份可以放掉；slot 只留 face / font。
    hb_blob_destroy(blob);
    slot.face = face;
    slot.font = font;
    slot.upem = upem;
    return &slot;
}

}   // namespace

String php_drift_text_shape(String fontKey, String text, Int start, Int length, Int rtl) {
    const int offset = (int)start;
    const int count = (int)length;
    if (count <= 0 || offset < 0 || (size_t)(offset + count) > (size_t)text.length()) {
        return String();
    }

    const std::string key(fontKey.data(), fontKey.length());
    TextFaceSlot *slot = slotForKey(key);
    if (slot->font == nullptr) {
        return String();   // slotForKey 已写一次 stderr
    }

    hb_buffer_t *buffer = hb_buffer_create();
    if (buffer == nullptr) {
        return String();
    }
    hb_buffer_add_utf8(buffer, text.data(), (int)text.length(), (unsigned int)offset, count);
    hb_buffer_set_direction(buffer, (int)rtl != 0 ? DIRECTION_RTL : DIRECTION_LTR);
    hb_buffer_guess_segment_properties(buffer);
    hb_shape(slot->font, buffer, nullptr, 0);

    unsigned int glyphCount = 0;
    hb_glyph_info_t *infos = hb_buffer_get_glyph_infos(buffer, &glyphCount);
    hb_glyph_position_t *positions = hb_buffer_get_glyph_positions(buffer, &glyphCount);
    if (infos == nullptr || positions == nullptr || glyphCount == 0u) {
        hb_buffer_destroy(buffer);
        return String();
    }

    std::string out((size_t)glyphCount * GLYPH_STRIDE, '\0');
    char *p = out.data();
    for (unsigned int i = 0; i < glyphCount; i++) {
        const uint32_t gid = (uint32_t)infos[i].codepoint;
        const uint32_t cluster = (uint32_t)infos[i].cluster;
        const int32_t advance = (int32_t)positions[i].x_advance;
        const int32_t offsetX = (int32_t)positions[i].x_offset;
        const int32_t offsetY = (int32_t)positions[i].y_offset;
        memcpy(p, &gid, 4u);
        memcpy(p + 4u, &cluster, 4u);
        memcpy(p + 8u, &advance, 4u);
        memcpy(p + 12u, &offsetX, 4u);
        memcpy(p + 16u, &offsetY, 4u);
        p += GLYPH_STRIDE;
    }
    hb_buffer_destroy(buffer);
    if (traceEnabled()) {
        fprintf(
            stderr,
            "drift_text_shape: key=%s start=%d len=%d glyphs=%u upem=%u\n",
            key.c_str(),
            offset,
            count,
            glyphCount,
            slot->upem
        );
    }
    return String(out);
}
