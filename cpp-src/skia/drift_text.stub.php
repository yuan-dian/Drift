<?php

/**
 * Drift 的文本整形桥接 ABI（HarfBuzz 的最小封装）。
 *
 * ★ 每个函数都是空体：TypePHP 读它拿签名生成 C++ 声明头，实现在
 *   `cpp-src/skia/drift_text.cc`（加 `php_` 前缀）。改一边必须同步另一边 ——
 *   签名不一致是链接期静默失败；判据见 `tools/abi-check.php`。
 * ★ 符号来自 `skia.lib` 里静态并入的 HarfBuzz（deps 不打包独立 `harfbuzz.lib`
 *   与 `hb*.h`），所以本桥与 Skia 桥同目录、同链接清单。
 *
 * 只做同一字体面内的 GSUB/GPOS；字体发现、回退分段、断行归 PHP 文本系统。
 */

/**
 * 对 `$text` 的字节区间 `[$start, $start + $length)` 整形。
 *
 * `$fontKey` 是 `FontFace::fontKey()`（`ttf:<faceIndex>:<轴坐标>:<路径>`，轴坐标如
 * `wght=600,wdth=75`，空 = 默认实例）；返回二进制：每字形 20 字节
 * `[glyphId u32][cluster u32][advance i32][offsetX i32][offsetY i32]`（字体单位）。
 * `cluster` 是相对**整段 `$text`** 的 UTF-8 字节偏移。
 * `$features` 为 `tag=0/1,...`（空串 = 默认特性）；`$script` 为 ISO 15924 四字母标签
 * （空串 = 由 HarfBuzz 推断）。空串 = 无法整形（字体打不开 / 缓冲失败 / 非 `ttf:` 键）
 * ⇒ 调用方退回逐码点确定性度量。
 */
function drift_text_shape(
    string $fontKey,
    string $text,
    int $start,
    int $length,
    int $rtl,
    string $features,
    string $script,
): string {}
