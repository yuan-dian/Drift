<?php
declare(strict_types=1);

namespace App\Showcase\Models;

use Drift\Widget\Text;
use Drift\Widget\Widget;

/**
 * 用户状态单元格：停用 / 正常。
 *
 * 从 `TablePage` 的内联闭包抽出来，是为了能单测 —— 判据 `isDisabled()`
 * 与排序共用同一份，三处各写一遍迟早漂移。
 */
final class UserStatusText
{
    /** @param array<string, mixed> $row */
    public static function of(array $row): Widget
    {
        return Text::make(UserDirectory::isDisabled((int) $row['id']) ? '停用' : '正常')->caption();
    }
}
