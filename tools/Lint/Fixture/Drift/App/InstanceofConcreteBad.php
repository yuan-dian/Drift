<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\App;

use Drift\Widget\ConcreteLayerStub;

/**
 * App 层用 instanceof 认下层具体类 —— 该抽能力接口，而不是认识实现。
 */
final class InstanceofConcreteBad
{
    public function accepts(object $node): bool
    {
        return $node instanceof ConcreteLayerStub;
    }
}
