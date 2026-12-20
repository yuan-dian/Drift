<?php
declare(strict_types=1);

/**
 * 文本整形桥的**解释器替身**（smoke 与 PHPUnit 共用一份）。
 *
 * ★ 真桥只存在于 AOT 构建里；解释器面调用落到这里，调用参数进
 *   `$GLOBALS['DRIFT_SMOKE_TEXT_SHAPE_CALLS']`。
 * ★ 默认返回空串（= 无法整形 ⇒ 调用方退回逐码点）；夹具用
 *   `$GLOBALS['DRIFT_SMOKE_TEXT_SHAPE_RESULT']` 指定返回的二进制，或
 *   `$GLOBALS['DRIFT_SMOKE_TEXT_SHAPE_FAIL'] = true` 强制失败。
 * ★ 签名与 `cpp-src/skia/drift_text.stub.php` 逐字一致（`tools/abi-check.php` 守）。
 */
if (!function_exists('drift_text_shape')) {
    function drift_text_shape(string $fontKey, string $text, int $start, int $length, int $rtl = 0, string $features = '', string $script = ''): string
    {
        $GLOBALS['DRIFT_SMOKE_TEXT_SHAPE_CALLS'][] = [$fontKey, $text, $start, $length, $rtl, $features, $script];
        if (!empty($GLOBALS['DRIFT_SMOKE_TEXT_SHAPE_FAIL'])) {
            return '';
        }
        $result = $GLOBALS['DRIFT_SMOKE_TEXT_SHAPE_RESULT'] ?? '';
        return is_string($result) ? $result : '';
    }
}
