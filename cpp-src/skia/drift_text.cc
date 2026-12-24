/**
 * Drift 的文本整形桥（A49 的语义层 · HarfBuzz 的最小封装）。
 *
 * 与 PHP 的边界见 `cpp-src/skia/drift_text.stub.php`。本文件**只做两件事**：
 *   ① 按 `fontKey`（`ttf:<faceIndex>:<轴坐标>:<路径>`）打开并缓存 `hb_face_t` / `hb_font_t`；
 *   ② 对一段 UTF-8 字节区间跑 `hb_shape`（方向、script、OpenType 特性、可变轴坐标），
 *      把字形号、cluster、步进与偏移按固定二进制回给 PHP。
 *
 * ★ **不做字体发现、不做回退分段、不做断行**：字体面、run 与 script 分段由 Drift 文本系统
 *   （`DeterministicShaper` + `FontLocator`）决定；本桥只做同一面内的 GSUB/GPOS。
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
#include <mutex>
#include <string>
#include <unordered_map>
#include <vector>

using namespace php;

namespace {

// ────────────────────────────────────────────────────── HarfBuzz 最小声明 ──

extern "C" {

typedef uint32_t hb_codepoint_t;
typedef int32_t hb_position_t;
typedef uint32_t hb_mask_t;
typedef uint32_t hb_tag_t;
typedef uint32_t hb_script_t;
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

typedef struct hb_variation_t {
    hb_tag_t tag;
    float value;
} hb_variation_t;

typedef struct hb_feature_t {
    hb_tag_t tag;
    uint32_t value;
    unsigned int start;
    unsigned int end;
} hb_feature_t;

hb_blob_t *hb_blob_create_from_file_or_fail(const char *file_name);
unsigned int hb_blob_get_length(hb_blob_t *blob);
void hb_blob_destroy(hb_blob_t *blob);
hb_face_t *hb_face_create(hb_blob_t *blob, unsigned int index);
void hb_face_destroy(hb_face_t *face);
unsigned int hb_face_get_upem(hb_face_t *face);
hb_font_t *hb_font_create(hb_face_t *face);
void hb_font_destroy(hb_font_t *font);
void hb_ot_font_set_funcs(hb_font_t *font);
void hb_font_set_scale(hb_font_t *font, int x_scale, int y_scale);
void hb_font_set_variations(
    hb_font_t *font,
    const hb_variation_t *variations,
    unsigned int variations_length
);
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
void hb_buffer_set_script(hb_buffer_t *buffer, hb_script_t script);
void hb_buffer_guess_segment_properties(hb_buffer_t *buffer);
unsigned int hb_buffer_get_length(hb_buffer_t *buffer);
hb_glyph_info_t *hb_buffer_get_glyph_infos(hb_buffer_t *buffer, unsigned int *length);
hb_glyph_position_t *hb_buffer_get_glyph_positions(hb_buffer_t *buffer, unsigned int *length);
void hb_shape(
    hb_font_t *font,
    hb_buffer_t *buffer,
    const hb_feature_t *features,
    unsigned int num_features
);

}   // extern "C"

/** `HB_DIRECTION_LTR` / `HB_DIRECTION_RTL`（hb-common.h 固定为 4 / 5） */
const hb_direction_t DIRECTION_LTR = 4;
const hb_direction_t DIRECTION_RTL = 5;

uint32_t tagOf(const char *s) {
    return ((uint32_t)(unsigned char)s[0] << 24)
        | ((uint32_t)(unsigned char)s[1] << 16)
        | ((uint32_t)(unsigned char)s[2] << 8)
        | (uint32_t)(unsigned char)s[3];
}

/** `ttf:<faceIndex>:<轴坐标>:<路径>`；无前缀格式的旧键 `ttf:<路径>` 按 index=0 / 无轴兼容 */
struct TextFaceKey {
    std::string path;
    int index = 0;
    std::vector<hb_variation_t> variations;
};

TextFaceKey parseTextFaceKey(const std::string &key) {
    TextFaceKey out;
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
            hb_variation_t variation;
            variation.tag = tagOf(part.c_str());
            variation.value = (float)std::atof(part.c_str() + 5);
            out.variations.push_back(variation);
        }
        if (comma == std::string::npos) {
            break;
        }
        pos = comma + 1;
    }
    return out;
}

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
    size_t bytes = 0;
    uint64_t lastUse = 0;
};

// 整形入口的互斥锁：`g_textFaces` 的查/插/逐出与 `hb_font_t` 的使用都在锁内
// （`slotForKey` 只从 `php_drift_text_shape` 调用；单次整形 ~1µs，粗锁足够）。
std::mutex g_textMutex;

// 字体面跨窗口共享（进程级），按字体文件字节预算 + 条数上限做 LRU：
// 一个 `hb_face_t` 持有整份字体文件，系统字体与可变轴实例不能无限累积。
// 调用方持 `g_textMutex`；`hb_font_t` 不做跨线程共享。
std::unordered_map<std::string, TextFaceSlot> g_textFaces;
size_t g_textFaceBytes = 0;
uint64_t g_textFaceTick = 0;
const size_t kTextFaceBytesMax = 64u * 1024u * 1024u;
const size_t kTextFaceEntriesMax = 32u;

static void destroyTextFaceSlot(TextFaceSlot &slot) {
    if (slot.font != nullptr) {
        hb_font_destroy(slot.font);
        slot.font = nullptr;
    }
    if (slot.face != nullptr) {
        hb_face_destroy(slot.face);
        slot.face = nullptr;
    }
}

static void evictTextFaces(size_t incoming) {
    while (!g_textFaces.empty()
           && (g_textFaceBytes + incoming > kTextFaceBytesMax
               || g_textFaces.size() >= kTextFaceEntriesMax)) {
        std::unordered_map<std::string, TextFaceSlot>::iterator victim = g_textFaces.end();
        for (std::unordered_map<std::string, TextFaceSlot>::iterator it = g_textFaces.begin();
             it != g_textFaces.end(); ++it) {
            if (victim == g_textFaces.end() || it->second.lastUse < victim->second.lastUse) {
                victim = it;
            }
        }
        if (victim == g_textFaces.end()) {
            break;
        }
        g_textFaceBytes -= victim->second.bytes;
        destroyTextFaceSlot(victim->second);
        g_textFaces.erase(victim);
    }
}

static TextFaceSlot *insertSlot(const std::string &key, TextFaceSlot slot) {
    evictTextFaces(slot.bytes);
    slot.lastUse = ++g_textFaceTick;
    g_textFaceBytes += slot.bytes;
    std::unordered_map<std::string, TextFaceSlot>::iterator it =
        g_textFaces.emplace(key, slot).first;
    return &it->second;
}

TextFaceSlot *slotForKey(const std::string &key) {
    std::unordered_map<std::string, TextFaceSlot>::iterator found = g_textFaces.find(key);
    if (found != g_textFaces.end()) {
        found->second.lastUse = ++g_textFaceTick;
        return &found->second;
    }

    TextFaceSlot slot;
    slot.tried = true;

    const TextFaceKey parsed = parseTextFaceKey(key);
    if (parsed.path.empty()) {
        fprintf(stderr, "drift_text_shape: 无法解析 fontKey=%s —— 退回逐码点\n", key.c_str());
        return insertSlot(key, slot);
    }
    const char *path = parsed.path.c_str();
    hb_blob_t *blob = hb_blob_create_from_file_or_fail(path);
    if (blob == nullptr) {
        fprintf(stderr, "drift_text_shape: 打不开字体 %s —— 退回逐码点\n", path);
        return insertSlot(key, slot);
    }
    const size_t blobBytes = (size_t)hb_blob_get_length(blob);
    hb_face_t *face = hb_face_create(blob, (unsigned int)parsed.index);
    if (face == nullptr) {
        hb_blob_destroy(blob);
        fprintf(stderr, "drift_text_shape: 建不出 hb_face %s —— 退回逐码点\n", path);
        return insertSlot(key, slot);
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
        return insertSlot(key, slot);
    }
    hb_ot_font_set_funcs(font);
    hb_font_set_scale(font, (int)upem, (int)upem);
    if (!parsed.variations.empty()) {
        hb_font_set_variations(
            font,
            parsed.variations.data(),
            (unsigned int)parsed.variations.size()
        );
    }

    // face 持有 blob 引用 ⇒ 本地这份可以放掉；slot 只留 face / font。
    hb_blob_destroy(blob);
    slot.bytes = blobBytes;
    slot.face = face;
    slot.font = font;
    slot.upem = upem;
    return insertSlot(key, slot);
}

}   // namespace

String php_drift_text_shape(
    String fontKey,
    String text,
    Int start,
    Int length,
    Int rtl,
    String features,
    String script
) {
    std::lock_guard<std::mutex> lock(g_textMutex);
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
    const std::string scriptTag(script.data(), script.length());
    if (scriptTag.size() >= 4u) {
        hb_buffer_set_script(buffer, (hb_script_t)tagOf(scriptTag.c_str()));
    }
    hb_buffer_guess_segment_properties(buffer);

    std::vector<hb_feature_t> featureList;
    const std::string featureText(features.data(), features.length());
    size_t featurePos = 0;
    while (featurePos < featureText.size()) {
        const size_t comma = featureText.find(',', featurePos);
        const std::string part = featureText.substr(
            featurePos,
            comma == std::string::npos ? std::string::npos : comma - featurePos
        );
        if (part.size() >= 6u && part[4] == '=') {
            hb_feature_t feature;
            feature.tag = tagOf(part.c_str());
            feature.value = part[5] == '1' ? 1u : 0u;
            feature.start = 0u;
            feature.end = 0xFFFFFFFFu;
            featureList.push_back(feature);
        }
        if (comma == std::string::npos) {
            break;
        }
        featurePos = comma + 1;
    }
    hb_shape(
        slot->font,
        buffer,
        featureList.empty() ? nullptr : featureList.data(),
        (unsigned int)featureList.size()
    );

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
