<?php
declare(strict_types=1);

namespace Drift\Debug;

use Drift\Input\InputEvent;
use Drift\Widget\Element;
use Drift\Widget\State;

/**
 * 事件接收者：`Trace` 的观察面。实现住 devtools，src 只认本契约。
 *
 * 一个 sink 自己决定订阅哪些域（`enabled()`）；总线不认识配置类型。
 *
 * @internal
 */
interface TraceSink extends \Drift\Core\PaintObserver
{
    public function enabled(string $domain): bool;

    public function bindTo(object $owner): void;

    public function unbind(): void;

    public function ownerId(): ?int;

    public function beginFrame(float $t): void;

    public function endFrame(array $facts, float $costMs, ?Element $root = null, bool $aborted = false): void;

    public function noteStateWrite(State $state): void;

    public function noteRebuild(Element $element): void;

    public function noteInput(InputEvent $event, ?float $t): void;

    public function noteEffect(string $name, array $args, ?float $t): void;

    public function noteHighlight(int $node, ?float $t): void;

    public function noteNetworkStart(string $method, string $url, string $path, bool $mock = false): int;

    /**
     * @param array<string, mixed> $timing 耗时分解，形状即 `App\Io\HttpTiming::toArray()`。
     *        用数组而非对象：本层是观察面，不该反向依赖 `App\Io`（`Debug` 的允许集不含 `App`）。
     */
    public function noteNetworkSettle(int $requestId, int $status, int $bytes, array $timing, bool $ok): void;

    public function noteNetworkProgress(int $requestId, float $fraction): void;

    public function noteNetworkBody(
        int $requestId,
        string $requestRaw,
        string $responseRaw,
        array $requestHeaders = [],
        array $responseHeaders = [],
    ): void;

    public function noteAsyncSubmit(string $backend, string $job, int $worker): int;

    public function noteAsyncStart(int $id, int $worker): void;

    public function noteAsyncSettle(int $id, string $state, string $code, float $elapsedMs): void;

    public function frameId(): int;
}
