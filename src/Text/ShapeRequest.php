<?php
declare(strict_types=1);

namespace Drift\Text;

use Drift\Geometry\TextDirection;

/**
 * 一次整形请求：面 + 字节区间 + 方向 + OpenType 特性 + script。
 *
 * ★ 把参数收成值对象：再加轴（language / 变体 / 回退策略）时只动这一处，
 *   端口实现与桥签名不跟着长参数表。
 * ★ `variations` 不在请求里：轴坐标已是面身份的一部分（`fontKey` 自带）。
 *
 * @api
 */
final readonly class ShapeRequest
{
    /**
     * @param array<string, bool> $features OpenType 特性开关（如 `['tnum' => true, 'liga' => false]`）
     * @param string|null $script ISO 15924 四字母 script 标签（如 `'Latn'`）；`null` = 由端口推断
     */
    public function __construct(
        public string $fontKey,
        public string $text,
        public int $start,
        public int $length,
        public TextDirection $direction,
        public array $features = [],
        public ?string $script = null,
    ) {
    }
}
