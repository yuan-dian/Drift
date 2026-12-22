<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\Platform\FileInstanceLock;

/**
 * 单实例激活载荷的短寿命 mailbox：能力目录 `<configDir>/<id>/activation.json`。
 *
 * @internal
 */
final class ActivationMailbox
{
    public static function write(string $configDir, string $id, ActivationPayload $payload): void
    {
        $path = self::path($configDir, $id);
        if ($path === null) {
            return;
        }
        $dir = \dirname($path);
        if (!\is_dir($dir) && !@\mkdir($dir, 0700, true) && !\is_dir($dir)) {
            return;
        }
        $json = \json_encode($payload->toArray(), \JSON_UNESCAPED_UNICODE);
        if (\is_string($json)) {
            @\file_put_contents($path, $json, \LOCK_EX);
        }
    }

    public static function take(string $configDir, string $id): ?ActivationPayload
    {
        $path = self::path($configDir, $id);
        if ($path === null || !\is_file($path)) {
            return null;
        }
        $raw = @\file_get_contents($path);
        @\unlink($path);
        if (!\is_string($raw)) {
            return null;
        }

        return ActivationPayload::fromArray(\json_decode($raw, true));
    }

    private static function path(string $configDir, string $id): ?string
    {
        $base = \rtrim($configDir, '/\\');
        if ($base === '') {
            return null;
        }

        return $base . \DIRECTORY_SEPARATOR . FileInstanceLock::safeId($id)
            . \DIRECTORY_SEPARATOR . 'activation.json';
    }
}
