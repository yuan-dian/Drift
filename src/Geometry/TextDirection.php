<?php
declare(strict_types=1);

namespace Drift\Geometry;

/**
 * 书写 / 阅读方向（段落基础方向）—— 几何层类型，文本与布局共用。
 *
 * @api
 */
enum TextDirection: string
{
    case Ltr = 'ltr';
    case Rtl = 'rtl';

    public function isRtl(): bool
    {
        return $this === self::Rtl;
    }

    /** 基础嵌入级别（UAX #9：LTR = 0，RTL = 1） */
    public function baseLevel(): int
    {
        return $this === self::Rtl ? 1 : 0;
    }

    /** 相反方向 */
    public function opposite(): self
    {
        return $this === self::Rtl ? self::Ltr : self::Rtl;
    }
}
