<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Table;

/**
 * 承接"控件上报的剪切"—— 应用侧拿 TSV 写剪贴板、拿 cells 清数据。
 *
 * ★ 与 `PasteSink` 同构：对象固定身份，断言失败时能一眼看出是谁在接。
 */
final class CutSink
{
    public string $tsv = '';

    /** @var array<string|int, list<string>> */
    public array $cells = [];

    public int $count = 0;

    /** @param array<string|int, list<string>> $cells */
    public function receive(string $tsv, array $cells): void
    {
        $this->tsv = $tsv;
        $this->cells = $cells;
        ++$this->count;
    }
}
