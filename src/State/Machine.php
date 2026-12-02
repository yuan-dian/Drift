<?php
declare(strict_types=1);

namespace Drift\State;

/**
 * 纯函数状态机：step 决定"变成什么"，本类只负责推进与发号。
 *
 * ★ 与线性流水线（`AsyncScope`）的分工：那里状态就是协程的指令指针，天然互斥；
 *   本类给**多事件源仲裁**（防抖 / 拖拽 / 对话框流程）—— 几个事件随时都能进来，
 *   只有"当前持有的那个 attempt"的答案算数。
 * ★ 发号器与状态同生命周期：重建 `Machine` 即作废它发过的所有 attempt。
 *
 * ```php
 * $machine = new Machine($state, static function (mixed $s, mixed $e, Seq $seq): mixed {
 *     if ($e->kind === Query::KIND) {
 *         return Probe::waiting($seq->next(), $e->query);
 *     }
 *     if ($s->kind === Probe::WAITING && $e->attempt === $s->attempt) {
 *         return Probe::done($s->query);
 *     }
 *
 *     return $s;   // 过期答案：不动
 * });
 *
 * $state = $machine->dispatch($event);
 * ```
 *
 * @api
 */
final class Machine
{
    /** ★ 一个实例一副发号器：重建 Machine 就等于作废它发出的所有 attempt */
    private Seq $seq;

    /** @param \Closure(mixed, mixed, Seq): mixed $step */
    public function __construct(
        private mixed $state,
        private \Closure $step,
    ) {
        $this->seq = new Seq();
    }

    public function state(): mixed
    {
        return $this->state;
    }

    /**
     * 推进一步，返回新状态。
     *
     * ★ 先取变量再调用（AOT 已验证形态）；`$this->state` 每一步都换成 step 的结果，
     *   调用方不得直接写状态 —— 否则"非法状态"又从后门回来了。
     */
    public function dispatch(mixed $event): mixed
    {
        $step = $this->step;
        $this->state = $step($this->state, $event, $this->seq);

        return $this->state;
    }
}
