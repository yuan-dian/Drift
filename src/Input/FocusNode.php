<?php
declare(strict_types=1);

namespace Drift\Input;

/**
 * 一个可聚焦点的声明（值对象）。
 *
 * ★ 不持有"现在谁聚焦"：那是运行态，住 `FocusManager`。Widget 不可变
 *   （`seal()` 后写入即 Fatal），可变焦点状态放进来会撞这条纪律。
 * ★ 让位规则由路由顺序表达（焦点链先于加速键，谁处理谁赢），不逐键声明 ——
 *   列举既会漏，也表达不了"只在编辑时才抢"。
 * ★ 「同容器混用有/无 focusOrder」的判据不在这里兜：值对象没有"兄弟"概念。
 *
 * @api
 */
final readonly class FocusNode
{
    private function __construct(
        public ?int $order,
        public bool $skip,
        public bool $autoFocus,
    ) {
    }

    public static function make(): self
    {
        return new self(null, false, false);
    }

    public function withOrder(int $order): self
    {
        return new self($order, $this->skip, $this->autoFocus);
    }

    public function skipped(): self
    {
        return new self($this->order, true, $this->autoFocus);
    }

    public function withAutoFocus(): self
    {
        return new self($this->order, $this->skip, true);
    }

    /** 是否声明了显式顺序（lint 判据看的就是"有没有它"） */
    public function hasOrder(): bool
    {
        return $this->order !== null;
    }
}
