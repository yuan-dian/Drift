<?php
declare(strict_types=1);

namespace Drift\Input;

/**
 * 鼠标指针形状。
 *
 * 由控件声明（`Widget::cursor()`），命中链取最近的声明者交给 `WindowHost::setCursor()`。
 *
 * ★ 不开自绘光标的口子：自绘要自己画、自己跟帧，为装饰把渲染路径拉进输入态不划算；
 *   这里只有"选一个系统光标"一种表达。
 * ★ `value` 就是桥的 ABI 编号（`drift_win_set_cursor` 收它），改名→`IDC_*` 映射只在
 *   壳里一处；改 value 等于改 ABI，须与 `cpp-src/win32/drift_win32.cc` 同步。
 * ★ `Default` 不是"未声明"：`null` 才是没声明。`Default` 是明确决定（"这里就该是
 *   箭头"）会挡住祖先，`null` 是"问上面"。
 *
 * @api
 */
enum CursorShape: int
{
    /** 标准箭头 —— 同时是"整条链都没声明"时的解析结果 */
    case Default = 0;

    /** 文本 I 形（`TextField` / 可选中文本） */
    case IBeam = 1;

    /** 手形（可点） */
    case PointingHand = 2;

    /** 四向移动（拖动把手 / 面板分隔条） */
    case SizeAll = 3;

    /** 上下缩放（水平分隔条） */
    case SizeNS = 4;

    /** 左右缩放（垂直分隔条） */
    case SizeWE = 5;

    /** 忙碌（转圈）—— 是光标转圈，不是 `Spinner` 控件 */
    case Wait = 6;

    /** 禁止（不可放置 / 不可操作） */
    case NotAllowed = 7;
}
