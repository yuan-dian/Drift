<?php
declare(strict_types=1);

namespace Drift\Input;

/**
 * 加速键解析结果（`AcceleratorTable::resolveShortcut()`）。
 *
 * - `Matched`：命中绑定（调用方派发命令）；
 * - `Conflict`：`Ctrl+Alt` 与 AltGr 同形（键盘布局用它输入字符）⇒ 一律不匹配；
 * - `NotAccelerator`：未绑定的普通文本 / 导航键（无命令修饰且非 F 键）；
 * - `None`：其余未绑定（带修饰键或 F 键）⇒ 交回焦点链。
 *
 * @api
 */
enum ShortcutResolution: string
{
    case Matched = 'matched';
    case NotAccelerator = 'not-accelerator';
    case Conflict = 'conflict';
    case None = 'none';
}
