<?php
declare(strict_types=1);

namespace Drift\Dev\Lint;

/**
 * 这条规则只判 Drift 仓库自身，应用工程里没有对应物（A132）。
 *
 * 标记而不是方法：默认"哪都判"，标记是**显式豁免**。新规则忘了想适用面，
 * 结果是对应用代码多判一次（会咬红，看得见），不是静默漏判。
 *
 * 判据形状：分层矩阵、命令注册表、按 `src/Widget` / `src/Layout` 路径切的守卫、
 * 仓库自称、worker argv、能力声明 —— 它们的前提都是"这是框架的源码树"。
 */
interface RepoScope
{
}
