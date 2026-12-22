<?php
declare(strict_types=1);

namespace Drift\App;

/**
 * 第二次启动带来的激活载荷：参数（不含程序名）、工作目录、可选激活 token。
 *
 * @api
 */
final readonly class ActivationPayload
{
    /** @param list<string> $args */
    private function __construct(
        public array $args,
        public string $cwd,
        public ?string $token = null,
    ) {
    }

    /** @param list<string> $args */
    public static function of(array $args, string $cwd, ?string $token = null): self
    {
        return new self(\array_values($args), $cwd, $token);
    }

    /** 从当前进程环境取样；程序名不入参数表。 */
    public static function current(): self
    {
        $args = WorkerProcess::arguments();
        $cwd = (string) \getcwd();
        $token = \getenv('DRIFT_ACTIVATION_TOKEN');
        $token = $token === false ? null : (string) $token;

        return self::of($args, $cwd, $token);
    }

    /**
     * @internal mailbox 序列化用
     * @return array{args: list<string>, cwd: string, token: ?string}
     */
    public function toArray(): array
    {
        return ['args' => $this->args, 'cwd' => $this->cwd, 'token' => $this->token];
    }

    /**
     * @internal mailbox 反序列化用；坏数据不当载荷，直接丢弃
     * @return self|null
     */
    public static function fromArray(mixed $raw): ?self
    {
        if (!\is_array($raw) || !isset($raw['args'], $raw['cwd'])
            || !\is_array($raw['args']) || !\is_string($raw['cwd'])) {
            return null;
        }
        $args = [];
        foreach ($raw['args'] as $arg) {
            if (!\is_string($arg)) {
                return null;
            }
            $args[] = $arg;
        }
        $token = $raw['token'] ?? null;

        return self::of($args, (string) $raw['cwd'], \is_string($token) ? $token : null);
    }
}
