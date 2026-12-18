#pragma once

#include <string>

namespace drift {
namespace win32 {

/**
 * 用 **WIC**（Windows Imaging Component）把一张图片解码成 RGBA。
 *
 * 选 WIC：零体积增量（系统组件）、格式最全（jpg/png/gif/webp/heif/tiff）。
 * 对比：启 `gd` 多一份运行时面；纯 PHP 只认基线 JPEG 且 1080p 要 100~300ms。
 *
 * ★ 输出固定 `GUID_WICPixelFormat32bppRGBA` —— 正好是 `ImageHandle::fromRgba()`
 *   要的形状（**逐像素 RGBA、自上而下、无行填充**），中间不需要任何转换。
 *
 * ## 为什么参数是 `std::wstring` 而不是 `String`
 *
 * 本文件在 `cpp-src/win32/` 下，**不 include phpx**（同 `io_wake.h` 的纪律：
 * `core/` 与 `win32/` 都不认识 PHP 类型）。UTF-8 → UTF-16 的转换留在扩展层
 * （`drift_win32.cc` 的 `toWide()`）。
 *
 * @param path     UTF-16 路径（Windows 原生路径）
 * @param maxWidth 目标宽度上限（像素）；`0` = 原尺寸。`> 0` 且原图更宽时，
 *                 在**解码期**用 WIC 缩放到这个宽度（等比）。
 *                 ★ 这是**内存纪律**：1792×2390 解成 RGBA 是 17MB，而预览只显示 560 宽
 *                 —— 按原尺寸解等于 90% 字节分给永不绘制的像素，多张顶穿 128M。
 *                 成熟框架（Flutter `cacheWidth` / Android `inSampleSize`）都这么做。
 * @param outWidth 解出的宽（像素）
 * @param outHeight 解出的高（像素）
 * @param outRgba  解出的像素（`w * h * 4` 字节）
 *
 * @return 成功 `true`；失败 `false`（文件不存在 / 格式不支持 / 内存不足 / COM 失败）
 */
bool decodeImageToRgba(const std::wstring &path,
                       unsigned int maxWidth,
                       unsigned int &outWidth,
                       unsigned int &outHeight,
                       std::string &outRgba);

}  // namespace win32
}  // namespace drift
