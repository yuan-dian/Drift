<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\App;

/**
 * conversion-method-arity 的"不该响"夹具：三种转换方法都不带形参。
 */
final class ConversionMethodGood
{
    /** @return array<string, int> */
    public function toArray(): array
    {
        return ['ok' => 1];
    }

    public function jsonSerialize(): int
    {
        return 1;
    }

    public function __toString(): string
    {
        return 'good';
    }
}
