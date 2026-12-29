<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Verify;

/**
 * verify 结果的三态归类：0 过 / 2·127 没测到 / 其余红。
 *
 * ★ 存在的理由：`2` 是判据自己的"没测到"（`probe_check` 协议、A76 退出码表），
 *   与 `127`（命令起不来）同类。汇总层把它当成红，就把"这次没量成"说成了
 *   "产品坏了" —— 而两者下一步动作相反。归到可单测的纯函数，是因为它是
 *   verify 唯一的口径判据，埋在脚本里连一条测试都写不了。
 */
final class Triage
{
    /** 没测到的退出码。127 = 进程起不来（shell 口径），2 = 判据自己报的"没量成"。 */
    public static function unmeasured(int $code): bool
    {
        return $code === 2 || $code === 127;
    }

    /**
     * 把外部工具的原始退出码归一到本表三态：PHPUnit 用 `2` 表示测试 error（异常 / 断言外错误），
     * 与探针协议的 `2 = 没测到` 冲突 —— PHPUnit step 的 2 必须按红（1）记。
     */
    public static function normalize(int $code, bool $phpunit): int
    {
        return $phpunit && $code === 2 ? 1 : $code;
    }

    /**
     * @param list<array{exitCode: int}> $results
     * @return array{code: int, failed: list<array{exitCode: int}>, notMeasured: list<array{exitCode: int}>}
     *         `code`：有没测到的 ⇒ 2（不能当验收）；否则有红 ⇒ 1；否则 0。
     */
    public static function of(array $results): array
    {
        $failed = [];
        $notMeasured = [];

        foreach ($results as $result) {
            if ($result['exitCode'] === 0) {
                continue;
            }
            if (self::unmeasured($result['exitCode'])) {
                $notMeasured[] = $result;
                continue;
            }
            $failed[] = $result;
        }

        $code = $notMeasured !== [] ? 2 : ($failed !== [] ? 1 : 0);

        return ['code' => $code, 'failed' => $failed, 'notMeasured' => $notMeasured];
    }
}
