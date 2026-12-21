<?php
declare(strict_types=1);

namespace Drift\Input;

/**
 * 一条 IME 事件的相位。
 *
 * `Preedit` 是未提交的组字串（显示在编辑框内、带下划线，**不进** `onChanged`）；
 * `Commit` 是确认上屏的文本（替换组字区间，按一次普通输入提交）。
 * 取消组字不发单独相位：`Preedit('')` 即清空。
 *
 * @api
 */
enum ImePhase: string
{
    case Preedit = 'preedit';
    case Commit = 'commit';
}
