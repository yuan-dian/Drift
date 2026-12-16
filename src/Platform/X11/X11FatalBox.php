<?php
declare(strict_types=1);

namespace Drift\Platform\X11;

/**
 * X11 崩溃前的最后一句：stderr 之后尝试 zenity / xmessage。
 *
 * ★ 崩溃路径上不无限等：助手缺失或超时就直接返回，避免异常退出变挂起。
 *
 * @internal 只归 X11Platform::fatalBox() 使用
 */
final class X11FatalBox
{
    private const DEFAULT_TIMEOUT_MS = 10000;

    public static function available(): bool
    {
        return self::helper() !== null;
    }

    public static function show(string $title, string $body): void
    {
        $helper = self::helper();
        if ($helper === null) {
            return;
        }

        $base = \basename($helper);
        if (\str_contains($base, 'xmessage')) {
            $args = ['-center', '-title', $title, $body];
        } else {
            // 崩溃文案里的 `&` `<` `>` 不能被当 Pango markup 吃掉（同 X11Dialog / X11Tray）。
            $args = ['--error', '--no-markup', '--title=' . $title, '--text=' . $body];
        }
        $argv = [$helper, ...$args];
        // ★ 前缀 `exec`：否则 `/bin/sh -c` 留在中间，`proc_terminate(9)` 杀的是 shell，
        //   助手照旧弹框，`stream_get_contents` 会一直阻塞到用户关框（超时上界失效）。
        $command = 'exec ' . \implode(' ', \array_map('escapeshellarg', $argv));
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];
        $process = @\proc_open($command, $descriptors, $pipes);
        if (!\is_resource($process)) {
            return;
        }
        @\fclose($pipes[0]);

        $timeoutMs = (int) (\getenv('DRIFT_X11_FATAL_TIMEOUT_MS') ?: self::DEFAULT_TIMEOUT_MS);
        $deadline = \microtime(true) + \max(1, $timeoutMs) / 1000.0;
        $status = \proc_get_status($process);
        while ($status['running']) {
            if (\microtime(true) >= $deadline) {
                \proc_terminate($process, 9);
                break;
            }
            \usleep(20000);
            $status = \proc_get_status($process);
        }

        @\stream_get_contents($pipes[1]);
        @\stream_get_contents($pipes[2]);
        @\fclose($pipes[1]);
        @\fclose($pipes[2]);
        @\proc_close($process);
    }

    private static function helper(): ?string
    {
        return Tool::find('zenity', 'DRIFT_X11_FATAL_BIN')
            ?? Tool::find('xmessage', 'DRIFT_X11_FATAL_BIN');
    }
}
