<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Verify;

/**
 * 已知红注册表：把「测试自身无法拥有的非确定性」显式化、可追踪、有退场压力。
 *
 * ★ 不是放宽门禁：只豁免 PHPUnit JUnit XML 里精确命中的登记用例；注册表畸形、
 *   JUnit 缺失 / 解析失败、构建或进程失败（XML 无失败却非 0）一律 fail-closed。
 * ★ 纪律（docs/guides/testing.md）：只登记墙钟预算类抖动，代码错 / 契约变了必须修；
 *   禁止 `#[ignore]` / skip 藏红；每条带追踪卡，稳定两轮全量跑绿后删除。
 */
final class KnownRed
{
    /** `PHP_OS_FAMILY` → 注册表平台段 */
    private const array OS_SECTIONS = [
        'Linux' => 'linux',
        'Windows' => 'windows',
        'Darwin' => 'macos',
    ];

    /**
     * 解析注册表；文件不存在 ⇒ 空表（零豁免）。
     *
     * 段：`[default]` + `[linux]` / `[windows]` / `[macos]`。
     * 行：`<Class::method> # <reason> [card: <token>]`
     *
     * @return array<string, array{reason: string, card: string}>
     */
    public static function registry(string $path, ?string $osFamily = null): array
    {
        if (!\is_file($path)) {
            return [];
        }
        $raw = \file_get_contents($path);
        if ($raw === false) {
            throw new \InvalidArgumentException('已知红注册表读不到：' . $path);
        }

        $os = self::OS_SECTIONS[$osFamily ?? \PHP_OS_FAMILY] ?? '';
        $active = $os === '' ? ['default'] : ['default', $os];

        $worlds = [];
        $world = 'default';
        foreach (\explode("\n", $raw) as $i => $line) {
            $text = \trim($line);
            if ($text === '' || \str_starts_with($text, '#')) {
                continue;
            }
            if (\str_starts_with($text, '[') && \str_ends_with($text, ']')) {
                $world = \substr($text, 1, -1);
                if (!\in_array($world, ['default', 'linux', 'windows', 'macos'], true)) {
                    throw new \InvalidArgumentException('已知红注册表第 ' . ($i + 1) . ' 行：未知段 ' . $world);
                }
                $worlds[$world] ??= [];
                continue;
            }
            if (!\preg_match('/^([^\s#]+)\s+#\s+(.+?)\s+\[card:\s*([A-Za-z0-9_.-]+)\]$/', $text, $m)) {
                throw new \InvalidArgumentException('已知红注册表第 ' . ($i + 1) . ' 行格式错（需 `<Class::method> # <reason> [card: <token>]`）');
            }
            $id = $m[1];
            if (!\str_contains($id, '::')) {
                throw new \InvalidArgumentException('已知红注册表第 ' . ($i + 1) . ' 行：条目须是 `Class::method`，得到 ' . $id);
            }
            if (isset($worlds[$world][$id])) {
                throw new \InvalidArgumentException('已知红注册表重复条目：' . $id);
            }
            $worlds[$world][$id] = ['reason' => $m[2], 'card' => $m[3]];
        }

        $seen = [];
        foreach ($worlds as $section => $rows) {
            foreach ($rows as $id => $_) {
                if (isset($seen[$id])) {
                    throw new \InvalidArgumentException('已知红注册表跨段重复条目：' . $id . '（' . $seen[$id] . ' / ' . $section . '）');
                }
                $seen[$id] = $section;
            }
        }

        $out = [];
        foreach ($active as $section) {
            foreach ($worlds[$section] ?? [] as $id => $row) {
                $out[$id] = $row;
            }
        }

        return $out;
    }

    /**
     * 解析 PHPUnit JUnit XML；畸形即抛（fail-closed）。
     *
     * @return array{failed: list<string>, passed: list<string>, total: int}
     */
    public static function parseJUnit(string $xml): array
    {
        if (\trim($xml) === '') {
            throw new \InvalidArgumentException('JUnit XML 为空');
        }
        $doc = new \DOMDocument();
        $prev = \libxml_use_internal_errors(true);
        $ok = $doc->loadXML($xml);
        \libxml_clear_errors();
        \libxml_use_internal_errors($prev);
        if (!$ok || $doc->documentElement === null
            || !\in_array($doc->documentElement->tagName, ['testsuites', 'testsuite'], true)) {
            throw new \InvalidArgumentException('JUnit XML 畸形或根元素不是 testsuites/testsuite');
        }

        $failed = [];
        $passed = [];
        foreach ($doc->getElementsByTagName('testcase') as $case) {
            $class = $case->getAttribute('class');
            if ($class === '') {
                $class = $case->getAttribute('classname');
            }
            $name = $case->getAttribute('name');
            if ($class === '' || $name === '') {
                throw new \InvalidArgumentException('JUnit XML 的 testcase 缺 class / name');
            }
            $bad = false;
            foreach ($case->childNodes as $child) {
                if ($child instanceof \DOMElement && \in_array($child->tagName, ['failure', 'error'], true)) {
                    $bad = true;
                    break;
                }
            }
            if ($bad) {
                $failed[] = $class . '::' . $name;
            } else {
                $passed[] = $class . '::' . $name;
            }
        }

        return ['failed' => $failed, 'passed' => $passed, 'total' => \count($failed) + \count($passed)];
    }

    /**
     * @param list<string> $failed
     * @param list<string> $passed
     * @param array<string, array{reason: string, card: string}> $allowed
     * @return array{ok: bool, unexpected: list<string>, knownRed: list<string>, nowGreen: list<string>}
     */
    public static function judge(array $failed, array $passed, array $allowed, bool $fullRun): array
    {
        $failedSet = \array_flip($failed);
        $passedSet = \array_flip($passed);

        $unexpected = [];
        $knownRed = [];
        foreach ($failed as $id) {
            if (isset($allowed[$id])) {
                $knownRed[] = $id;
            } else {
                $unexpected[] = $id;
            }
        }

        // 只有「真跑了且通过」才算可退场；没跑到不算绿（与 SKIP≠通过同源）。
        $nowGreen = [];
        if ($fullRun) {
            foreach ($allowed as $id => $_) {
                if (!isset($failedSet[$id]) && isset($passedSet[$id])) {
                    $nowGreen[] = $id;
                }
            }
        }

        return ['ok' => $unexpected === [], 'unexpected' => $unexpected,
            'knownRed' => $knownRed, 'nowGreen' => $nowGreen];
    }
}
