<?php
declare(strict_types=1);

namespace Drift\Commands;

/**
 * 命令注册表的**应用侧视图**：注册、门控查询、名册。
 *
 * ★ 不含 `dispatch`：执行必须经 `Application::dispatch()`（先门控、再树内冒泡、
 *   最后才落到注册表）。直接派发会绕掉前两环，且不会在按键 / 点击 / UIA 之间
 *   共用同一条判定。
 *
 * @api
 */
interface CommandRegistry
{
    public function on(string $name, CommandHandler $handler, ?CommandGate $gate = null): self;

    public function enabled(string $name, CommandArg $arg): bool;

    public function has(string $name): bool;

    public function hasInChain(string $name): bool;

    /** @return list<string> */
    public function names(): array;

    /** @return list<string> */
    public function namesInChain(): array;
}
