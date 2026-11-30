<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Table;

/**
 * 承接"控件上报的粘贴块"—— 应用侧就是这三个字段的写入者。
 *
 * ★ 与 `SelectionSink` 同一个理由（引用参数在返回类型 / 箭头函数里会被静默破坏）：
 *   用一个一字段的对象把身份固定住，断言失败时能一眼看出是谁在接。
 */
final class PasteSink
{
    /** @var list<list<string>> */
    public array $block = [];

    public string|int|null $row = null;

    public ?string $col = null;

    public int $count = 0;

    /**
     * @param list<list<string>> $block
     */
    public function receive(array $block, string|int $row, ?string $col): void
    {
        $this->block = $block;
        $this->row = $row;
        $this->col = $col;
        ++$this->count;
    }
}
