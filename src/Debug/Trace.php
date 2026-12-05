<?php
declare(strict_types=1);

namespace Drift\Debug;

use Drift\Input\InputEvent;
use Drift\Rendering\SurfaceProfile;
use Drift\Widget\Element;
use Drift\Widget\State;

/**
 * 观测事件总线：src 唯一的调试驻留代码。
 *
 * 只做两件事——记住"这一帧谁在听"，把事件转给它。缓冲、证据、查询、脱敏全在
 * devtools 的 `TraceSink` 实现里；AOT 下没人注册，每个入口只是一次空判断。
 *
 * 帧内压栈而非存旧值写回：重入（离屏预热）时后者会冲掉中间层，把两帧的因果写进
 * 同一本账，事后无从归因。
 *
 * @internal
 */
final class Trace
{
    private static ?TraceSink $current = null;

    /** @var list<?TraceSink> */
    private static array $frames = [];

    private static bool $ownsProfile = false;

    public static function install(?TraceSink $sink): ?TraceSink
    {
        if (self::$current === null && $sink !== null && $sink->enabled('profile')) {
            self::$ownsProfile = !SurfaceProfile::$on;
            if (self::$ownsProfile) {
                SurfaceProfile::$on = true;
            }
        }

        return self::$current = $sink;
    }

    public static function uninstall(): void
    {
        if (self::$ownsProfile) {
            SurfaceProfile::$on = false;
            SurfaceProfile::reset();
        }
        self::$ownsProfile = false;
        self::$current = null;
        self::$frames = [];
    }

    public static function setCurrent(?TraceSink $sink): void
    {
        self::$current = $sink;
    }

    public static function enter(?TraceSink $sink): void
    {
        self::$frames[] = $sink;
    }

    public static function leave(): void
    {
        if (self::$frames !== []) {
            \array_pop(self::$frames);
        }
    }

    public static function current(): ?TraceSink
    {
        return self::$frames === [] ? self::$current : self::$frames[\count(self::$frames) - 1];
    }

    public static function installed(): bool
    {
        return self::current() !== null;
    }

    /** 量具是否是总线打开的：观察者只在自己开的时候清零，不毁调用方的跨帧累计。 */
    public static function ownsProfile(): bool
    {
        return self::$ownsProfile;
    }

    /** 只借无主的 sink：有主的是另一个窗口的账，借到就是静默串证据。 */
    public static function unowned(): ?TraceSink
    {
        $sink = self::$current;

        return $sink !== null && $sink->ownerId() === null ? $sink : null;
    }

    public static function subscribes(string $domain): bool
    {
        return self::current()?->enabled($domain) ?? false;
    }

    public static function stateWrite(State $state): void
    {
        self::current()?->noteStateWrite($state);
    }

    public static function input(InputEvent $event, ?float $t): void
    {
        self::current()?->noteInput($event, $t);
    }

    public static function rebuild(Element $element): void
    {
        self::current()?->noteRebuild($element);
    }

    public static function paint(object $box, bool $replayed, string $reason): void
    {
        self::current()?->notePaint($box, $replayed, $reason);
    }

    /** 未订阅时返回 0，调用方据此跳过结算记录。 */
    public static function networkStart(string $method, string $url, string $path, bool $mock = false): int
    {
        $sink = self::current();

        return $sink === null || !$sink->enabled('network')
            ? 0
            : $sink->noteNetworkStart($method, $url, $path, $mock);
    }

    /** @param array<string, mixed> $timing 形状见 {@see \Drift\App\Io\HttpTiming::toArray()} */
    public static function networkSettle(
        int $requestId,
        int $status,
        int $bytes,
        array $timing,
        bool $ok,
    ): void {
        self::current()?->noteNetworkSettle($requestId, $status, $bytes, $timing, $ok);
    }

    public static function networkProgress(int $requestId, float $fraction): void
    {
        self::current()?->noteNetworkProgress($requestId, $fraction);
    }

    public static function networkBody(
        int $requestId,
        string $requestRaw,
        string $responseRaw,
        array $requestHeaders = [],
        array $responseHeaders = [],
    ): void {
        self::current()?->noteNetworkBody($requestId, $requestRaw, $responseRaw, $requestHeaders, $responseHeaders);
    }

    /** 未订阅时返回 0。 */
    public static function asyncSubmit(string $backend, string $job, int $worker): int
    {
        $sink = self::current();

        return $sink === null || !$sink->enabled('async')
            ? 0
            : $sink->noteAsyncSubmit($backend, $job, $worker);
    }

    public static function asyncStart(int $id, int $worker): void
    {
        self::current()?->noteAsyncStart($id, $worker);
    }

    public static function asyncSettle(int $id, string $state, string $code, float $elapsedMs): void
    {
        self::current()?->noteAsyncSettle($id, $state, $code, $elapsedMs);
    }
}
