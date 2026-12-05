<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\App;

/**
 * int-literal-division 的"该响"夹具。
 *
 * 两处都除不尽 ⇒ PHP 得 float，AOT 得截断的 int：
 *   `16 / 9`  ⇒ PHP 1.7778 / AOT 1（2026-10-24 AspectRatio 真事故的形态）
 *   `-7 / 2`  ⇒ PHP -3.5 / AOT -3（负数向零截断）
 */
final class IntDivisionBad
{
    public function wide(): float
    {
        return 16 / 9;
    }

    public function negative(): float
    {
        return -7 / 2;
    }
}
