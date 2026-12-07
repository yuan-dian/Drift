<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\Widget;

/**
 * 没人 use 的 trait —— 既是死代码，又让编译器为一个空文件白跑一遍。
 */
trait OrphanTraitBad
{
    public function marker(): int
    {
        return 1;
    }
}
