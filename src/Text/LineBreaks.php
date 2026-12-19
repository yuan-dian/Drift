<?php
declare(strict_types=1);

namespace Drift\Text;

/**
 * `LineBreaker::scan()` 的结果：可断字节偏移与其中的强制断点。
 *
 * 偏移都是**逻辑顺序**（源文本字节偏移），升序；不含 0 与串长（sot / eot 不是内部断点）。
 *
 * @api
 */
final readonly class LineBreaks
{
    /**
     * @param list<int> $offsets 可断字节偏移（升序，不含 0 与串长）
     * @param list<int> $forced 强制断点（升序，是 `$offsets` 的子集）
     */
    public function __construct(
        public array $offsets,
        public array $forced,
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->offsets === [];
    }
}
