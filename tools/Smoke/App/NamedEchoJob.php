<?php
declare(strict_types=1);

namespace Drift\Dev\Smoke\App;

use Drift\App\NamedJob;

/**
 * @internal 冒烟夹具：原样回传一个字符串（`smoke.echo`）。
 *
 * 用于大参数 / 大回复的流式读写判据：往返内容逐字节一致即证明 JSONL 行
 * 没被截断或重排（大载荷走 outbox 续写 + 预算内循环读两条路）。
 */
final class NamedEchoJob implements NamedJob
{
    public function __construct(private readonly string $text)
    {
    }

    public function name(): string
    {
        return 'smoke.echo';
    }

    public function args(): array
    {
        return ['text' => $this->text];
    }

    public function run(): mixed
    {
        return $this->text;
    }
}
