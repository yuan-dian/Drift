<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\App;

use Drift\App\Io\BodyCollector;
use Drift\App\Io\Http;
use Drift\Dev\Tests\Support\SmokeTestCase;

/**
 * `Http` 的 `maxBytes` / `sink` 选项与 `BodyCollector`。
 *
 * 不发网络：选项校验在 `prepare()` 就抛，收集器行为是纯函数级（分块、超限中止、
 * 落盘）。真 socket 的整链在 `tools/smoke.php`。
 */
final class HttpLimitsTest extends SmokeTestCase
{
    public function testInvalidLimitOptionsAreRejected(): void
    {
        $cases = [
            'maxBytes 负数' => ['maxBytes' => -1],
            'maxBytes 非整数' => ['maxBytes' => '10'],
            'sink 空串' => ['sink' => ''],
            'sink 非字符串' => ['sink' => 123],
        ];
        foreach ($cases as $label => $opts) {
            $threw = null;
            try {
                Http::prepare('GET', 'http://example.test/x', $opts);
            } catch (\InvalidArgumentException $e) {
                $threw = $e;
            }
            check('Http · ' . $label . ' ⇒ InvalidArgumentException', $threw instanceof \InvalidArgumentException, $threw === null ? '没抛' : '抛了');
        }

        $plain = Http::prepare('GET', 'http://example.test/x');
        check('Http · 不给 maxBytes/sink ⇒ 走既有 RETURNTRANSFER（body 收集器不建）', $plain->body === null);
        $plain->close();

        $capped = Http::prepare('GET', 'http://example.test/x', ['maxBytes' => 10]);
        check('Http · 给了 maxBytes ⇒ 建 body 收集器', $capped->body instanceof BodyCollector);
        $capped->close();

        $this->flushChecks();
    }

    public function testBodyCollectorAbortsOnOverflow(): void
    {
        $collector = new BodyCollector(8, null);

        check('未超限的块原样收下', $collector->ingest('1234') === 4 && !$collector->overflowed());
        check('恰好到上限仍收下', $collector->ingest('5678') === 4 && !$collector->overflowed());
        check('超限 ⇒ 返回 0（curl 中止传输）且置 overflow', $collector->ingest('9') === 0 && $collector->overflowed());
        check('已收内容不被超限块污染', $collector->body() === '12345678' && $collector->bytes() === 9,
            'body=' . $collector->body() . ' bytes=' . $collector->bytes());

        $this->flushChecks();
    }

    public function testSinkWritesChunksToFileAndLeavesBodyEmpty(): void
    {
        $path = \sys_get_temp_dir() . '/drift-http-sink-' . \bin2hex(\random_bytes(4)) . '.bin';
        $collector = new BodyCollector(0, $path);
        check('sink 模式：分块写文件', $collector->ingest('hello ') === 6 && $collector->ingest('world') === 5);
        check('sink 模式：commit 前目标文件不出现（只写临时文件）', !\is_file($path));
        check('sink 模式：临时文件存在（.part.*）', \glob($path . '.part.*') !== []);
        $collector->close();
        check('sink 模式：commit 成功', $collector->commit() === true);

        $onDisk = \file_get_contents($path);
        $leftover = \glob($path . '.part.*') ?: [];
        @\unlink($path);
        check('sink 模式：落盘字节逐字节一致', $onDisk === 'hello world', 'disk=' . \var_export($onDisk, true));
        check('sink 模式：提交后无临时文件残留', $leftover === [], 'left=' . \json_encode($leftover));
        check('sink 模式：内存 body 为空（不重复攒一份）', $collector->body() === '');

        $this->flushChecks();
    }

    public function testSinkDiscardLeavesTargetUntouched(): void
    {
        $path = \sys_get_temp_dir() . '/drift-http-sink-' . \bin2hex(\random_bytes(4)) . '.bin';
        \file_put_contents($path, 'old');
        $collector = new BodyCollector(0, $path);
        $collector->ingest('new');
        $collector->discard();

        check('sink 放弃：已有目标文件保持旧内容（不被截断）', \file_get_contents($path) === 'old');
        check('sink 放弃：无临时文件残留', \glob($path . '.part.*') === []);
        @\unlink($path);

        $this->flushChecks();
    }

    public function testSinkAbortedOnOverflowDoesNotTouchTarget(): void
    {
        $path = \sys_get_temp_dir() . '/drift-http-sink-' . \bin2hex(\random_bytes(4)) . '.bin';
        \file_put_contents($path, 'old');
        $prepared = Http::prepare('GET', 'http://example.test/x', ['maxBytes' => 4, 'sink' => $path]);
        $body = $prepared->body;
        check(
            'sink+maxBytes：收集器已建且超限返回 0',
            $body instanceof BodyCollector && $body->ingest('12345') === 0 && $body->overflowed(),
        );
        $prepared->close();
        $threw = false;
        try {
            Http::finish($prepared, '', 0, '', 200, '', Http::readTiming($prepared->handle));
        } catch (\Drift\App\Io\HttpException $e) {
            $threw = \str_contains($e->getMessage(), 'maxBytes');
        }

        check('sink+maxBytes：超限 finish 抛带 maxBytes 的 HttpException', $threw);
        check(
            'sink+maxBytes：目标旧内容不动、无 .part 残留',
            \file_get_contents($path) === 'old' && \glob($path . '.part.*') === [],
        );
        @\unlink($path);

        $this->flushChecks();
    }

    public function testSinkCommitsThroughFinishOnSuccess(): void
    {
        $path = \sys_get_temp_dir() . '/drift-http-sink-' . \bin2hex(\random_bytes(4)) . '.bin';
        $prepared = Http::prepare('GET', 'http://example.test/x', ['sink' => $path]);
        $prepared->body?->ingest('payload');
        $prepared->close();
        $timing = Http::readTiming($prepared->handle);
        $response = Http::finish($prepared, '', 0, '', 200, 'http://example.test/x', $timing);

        check('sink 成功：finish 提交文件（内容完整）', \file_get_contents($path) === 'payload');
        check('sink 成功：响应 body 为空串', $response->body() === '');
        @\unlink($path);

        $this->flushChecks();
    }

    public function testSinkOpenFailureIsRejected(): void
    {
        $dir = \sys_get_temp_dir() . '/drift-no-such-dir-' . \bin2hex(\random_bytes(4));
        $threw = null;
        try {
            new BodyCollector(0, $dir . '/out.bin');
        } catch (\InvalidArgumentException $e) {
            $threw = $e;
        }

        check('sink 打不开 ⇒ InvalidArgumentException（不静默丢响应体）', $threw instanceof \InvalidArgumentException, $threw === null ? '没抛' : '抛了');

        $this->flushChecks();
    }
}
