<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\App;

/**
 * conversion-method-arity 的"该响"夹具。
 *
 * `toArray($max)` 解释器与 `php -l` 全绿，tpc 翻译层直接 Fatal
 * 「Conversion method must not accept arguments」。
 */
final class ConversionMethodBad
{
    /** @return list<int> */
    public function toArray(int $max): array
    {
        return [$max];
    }
}
