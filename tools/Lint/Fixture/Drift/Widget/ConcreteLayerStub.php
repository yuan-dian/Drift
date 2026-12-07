<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\Widget;

/**
 * `app-instanceof-concrete` 的靶子：App 层认识它就是"认识下层实现"。
 *
 * ★ 标 `@api` 是为了不让 `internal-leak` 跟着报 —— 那是另一条规则的正例。
 *
 * @api
 */
final class ConcreteLayerStub
{
}
