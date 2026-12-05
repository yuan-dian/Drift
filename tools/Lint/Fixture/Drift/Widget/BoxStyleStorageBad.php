<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\Widget;

use Drift\Rendering\BoxStyle;

/**
 * 产盒控件声明了 BoxStyle 字段 —— `box-style-storage` 该响。
 * 用可空类型：旧 smoke 判据的反射字符串比对恰好漏这一种。
 * ★ `$style` 故意进 `createRenderObject`：box-field-alignment 见它被读就放行，
 *   这条仍该报 —— 判的是第二份存储，不是字段可达性。
 */
final class BoxStyleStorageBad
{
    private ?BoxStyle $style = null;

    public function createRenderObject(): object
    {
        return new RenderProbeBox(value: $this->style === null ? 0.0 : 1.0);
    }
}
