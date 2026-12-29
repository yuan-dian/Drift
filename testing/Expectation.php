<?php
declare(strict_types=1);

namespace Drift\Testing;

use Drift\Input\SemanticsNode;
use Drift\Input\SemanticsRole;

/**
 * 语义节点断言视图：方法一律返回 bool，不抛异常、不绑定断言库。
 *
 * ★ 状态断言要求**恰好一个**匹配；多匹配返回 false（先用 `count()` 排查）。
 * ★ `checked()` 认 `selectState === 2` 或 `value === 'checked'`（开关类控件把选中态写进 value）；
 *   `selected()` 只认 `selectState === 2`；`expanded()` 只认 `expandState === 2`。
 *
 * @api experimental
 */
final class Expectation
{
    /** @param list<SemanticsNode> $nodes */
    public function __construct(private readonly array $nodes)
    {
    }

    public function exists(): bool
    {
        return \count($this->nodes) > 0;
    }

    public function absent(): bool
    {
        return \count($this->nodes) === 0;
    }

    public function count(int $expected): bool
    {
        return \count($this->nodes) === $expected;
    }

    public function role(SemanticsRole $expected): bool
    {
        $node = $this->one();

        return $node !== null && $node->role === $expected->value;
    }

    public function name(string $expected): bool
    {
        $node = $this->one();

        return $node !== null && $node->name === $expected;
    }

    public function value(string $expected): bool
    {
        $node = $this->one();

        return $node !== null && $node->value === $expected;
    }

    /** 比较「可读文本」：有 value 取 value，否则取 name（按钮用 name、开关用 value） */
    public function text(string $expected): bool
    {
        $node = $this->one();
        if ($node === null) {
            return false;
        }

        $actual = $node->value !== '' ? $node->value : $node->name;

        return $actual === $expected;
    }

    public function enabled(): bool
    {
        $node = $this->one();

        return $node !== null && $node->enabled;
    }

    public function disabled(): bool
    {
        $node = $this->one();

        return $node !== null && !$node->enabled;
    }

    public function focused(): bool
    {
        $node = $this->one();

        return $node !== null && $node->focused;
    }

    public function checked(bool $expected = true): bool
    {
        $node = $this->one();
        if ($node === null) {
            return false;
        }

        return (($node->selectState === 2) || $node->value === 'checked') === $expected;
    }

    public function selected(bool $expected = true): bool
    {
        $node = $this->one();

        return $node !== null && ($node->selectState === 2) === $expected;
    }

    public function expanded(bool $expected = true): bool
    {
        $node = $this->one();

        return $node !== null && ($node->expandState === 2) === $expected;
    }

    /** 唯一匹配时返回节点本体（读未覆盖字段用）；否则 null */
    public function node(): ?SemanticsNode
    {
        return $this->one();
    }

    private function one(): ?SemanticsNode
    {
        return \count($this->nodes) === 1 ? $this->nodes[0] : null;
    }
}
