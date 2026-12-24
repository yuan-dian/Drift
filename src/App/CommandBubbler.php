<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\Commands\CommandArg;
use Drift\Commands\CommandRouter;
use Drift\Errors;
use Drift\Widget\Element;
use Drift\Widget\States;

/**
 * 命令分发：树内冒泡优先于应用级注册表，并在菜单项派发后收口菜单。
 *
 * ★ 页面最知道这条命令是不是它的，返回 true 就停。
 * ★ 冒泡从根深度优先，不从焦点父链上溯。
 * ★ 门控在冒泡之前判一次 ⇒ 按键 / 点击 / 其它入口共用同一判定。
 * ★ 命令分发之后才关浮层 —— 菜单项的处理逻辑可能自己开关浮层，先关会把它关掉；
 *   模态不走这条：模态里的按钮派完命令后模态必须还在（"校验失败留在框里"）。
 *
 * @internal 由 `AppShell` 持有
 */
final class CommandBubbler
{
    public function __construct(
        private readonly CommandRouter $router,
        private readonly OverlayManager $overlays,
    ) {
    }

    /**
     * 派发一条命令（`$root` 为 `null` = 未挂载，直接走应用级注册表）。
     */
    public function dispatch(?Element $root, string $name, ?CommandArg $arg = null): bool
    {
        $arg ??= CommandArg::none();

        if (!$this->router->enabled($name, $arg)) {
            // 被拦要响亮：按了没反应且查不出原因是最难查的一类 bug。
            // 提前 return 不清浮层 ⇒ 禁用菜单项点完菜单仍开着（与 WPF/Qt 同形）。
            Errors::report(\sprintf('命令 %s 当前不可用（门控拒绝）', $name), Errors::DIAGNOSTIC);

            return false;
        }

        $handled = false;
        if ($root !== null && $this->bubble($root, $name, $arg)) {
            $handled = true;
        } else {
            $handled = $this->router->dispatchRegistered($name, $arg);
        }

        if ($handled && $this->overlays->isMenuOpen() && !$this->overlays->isModalOpen()) {
            $this->overlays->closeMenu();
        }

        return $handled;
    }

    /** 深度优先找第一个接得的 `State`（第 ①② 环） */
    private function bubble(Element $element, string $name, CommandArg $arg): bool
    {
        if (States::of($element)?->handleCommand($name, $arg) === true) {
            return true;
        }

        $accepted = false;
        $element->visitChildren(function (Element $child) use ($name, $arg, &$accepted): void {
            if (!$accepted && $this->bubble($child, $name, $arg)) {
                $accepted = true;
            }
        });

        return $accepted;
    }
}
