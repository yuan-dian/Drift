<?php
declare(strict_types=1);

namespace Drift\App;

/**
 * 状态文件的原子替换：同目录临时文件 → 校验写入字节数 → `rename` 替换。
 *
 * ★ 直接覆盖原文件时，进程崩在写一半或磁盘写满会把已有状态截成半份；
 *   `rename` 是原子替换，读者只会看到旧文件或新文件。
 * ★ 必须校验写入字节数：磁盘满 / 短写时 `file_put_contents()` 可能返回少于
 *   `strlen()`（或 false），不能拿半份数据去覆盖旧状态。
 * ★ 临时名带 pid + 单调时间：多窗口 / 多进程并发写时各自的临时文件不互踩。
 * 调用方负责建目录与可写性检查；失败时是报诊断还是抛错由调用方决定。
 *
 * @internal
 */
final class AtomicFile
{
    /**
     * @return string 空串 = 替换成功；否则是失败原因（临时文件已清理）
     */
    public static function write(string $path, string $data): string
    {
        $tmp = $path . '.tmp.' . \getmypid() . '.' . \hrtime(true);
        $written = @\file_put_contents($tmp, $data, LOCK_EX);
        if ($written !== \strlen($data)) {
            if (\is_file($tmp)) {
                @\unlink($tmp);
            }

            return '临时文件写入不完整';
        }
        if (!@\rename($tmp, $path)) {
            @\unlink($tmp);

            return '替换目标失败';
        }

        return '';
    }
}
