<?php
declare(strict_types=1);

namespace Drift\Dev\Smoke\Frame;

/**
 * @internal 兼容壳；实现已提升到公开包 `Drift\Testing\RecordingSurface`。
 *
 * 不删这个类：158 个内部测试仍用这个 FQN。保留壳让"公开面"与"内部夹具"
 * 共用一份实现，避免两份 RecordingSurface 各自演化。
 */
final class RecordingSurface extends \Drift\Testing\RecordingSurface
{
}
