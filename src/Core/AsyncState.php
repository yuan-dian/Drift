<?php
declare(strict_types=1);

namespace Drift\Core;

/**
 * 异步任务结算状态：事件词汇，故住 Core 而不是证据层。
 *
 * @internal
 */
final class AsyncState
{
    public const string QUEUED = 'queued';
    public const string RUNNING = 'running';
    public const string OK = 'ok';
    public const string FAILED = 'failed';
    public const string CANCELLED = 'cancelled';
    public const string TIMEOUT = 'timeout';
}
