<?php
declare(strict_types=1);

namespace Drift\DevTools\View;

/**
 * 网络视图：把查询面给出的骨架与报文压成可读文本。
 *
 * ## 它不采集、不脱敏、不判断
 *
 * 输入只有 `network()` / `networkBody()` 的返回；脱敏与截断是查询层的事，
 * 这里只负责如实展示查询层给的元信息（redacted / truncated / window）。
 * 视图若自己再改一个字，"同一份证据不同消费者结论一致"就断了。
 *
 * ## 两条纪律
 *
 * 1. **纯函数**：同样的 answer 必须给出逐字节相同的行；无时间戳、无随机。
 * 2. **自报裁剪**：列表只列了 N 条 / 窗口多少，必须写出来。读者会把
 *    "我没看到"当成"不存在"，而命令本身看不出来。
 *
 * @internal 证据层视图；`devtools/bin/debug-network.php` 是它唯一的调用方
 */
final class Network
{
    /**
     * 骨架列表：表头 + 每行一条请求，末行报窗口与裁剪。
     *
     * @param array<string, mixed> $answer `network()` 的返回
     * @return list<string>
     */
    public static function skeleton(array $answer): array
    {
        $window = $answer['window'] ?? [];
        $total = (int) ($answer['total'] ?? 0);
        $rows = $answer['rows'] ?? [];
        $shown = \count($rows);
        $lines = [\sprintf(
            '请求骨架  %d 条（窗口 %d..%d / 容量 %d）%s',
            $total,
            (int) ($window['from'] ?? 0),
            (int) ($window['to'] ?? 0),
            (int) ($window['capacity'] ?? 0),
            $shown < $total ? "，本次只列 {$shown} 条" : '',
        )];

        if ($shown === 0) {
            // 采集默认开（`RecordOptions::of(network: true)`）；关掉时空白就是"没采"。
            // 两种空白对读者是相反的动作：一个去看应用，一个去开采集。与 Async 同口径。
            $lines[] = ($window['captured'] ?? true) === true
                ? '  （无请求 —— 采集开着，这段证据里真的没有落地请求；--request=N 查具体报文）'
                : '  （未开启网络采集 —— 空白不是"没有请求"）';

            return $lines;
        }

        $lines[] = '  ID  方法   状态  字节   耗时     瓶颈  帧      路径、来源';
        foreach ($rows as $row) {
            $status = (int) ($row['status'] ?? 0);
            $lines[] = \sprintf(
                '  #%-3d %-6s %-4s %-6d %-7.1f %-4s  %d→%d  %s %s',
                (int) ($row['request'] ?? 0),
                (string) ($row['method'] ?? ''),
                $status === 0 ? 'ERR' : (string) $status,
                (int) ($row['bytes'] ?? 0),
                (float) ($row['elapsedMs'] ?? 0.0),
                self::bottleneck(\is_array($row['timing'] ?? null) ? $row['timing'] : null),
                (int) ($row['startedAtFrame'] ?? 0),
                (int) ($row['settledAtFrame'] ?? 0),
                (string) ($row['path'] ?? ''),
                (string) ($row['initiator'] ?? ''),
            );
        }

        return $lines;
    }

    /**
     * 最慢段的简称；未分段返回 `-`。
     *
     * 列表只答「慢在哪一段」，具体毫秒用 {@see self::timing()}。把数字也塞进来
     * 会撑爆这一行，而扫列表的人此刻要的是"哪条值得深看"。
     *
     * @param array<string, mixed>|null $timing
     */
    private static function bottleneck(?array $timing): string
    {
        if ($timing === null || !isset($timing['dnsMs'])) {
            return '-';
        }
        $labels = [
            'dnsMs' => 'dns', 'connectMs' => 'tcp', 'tlsMs' => 'tls',
            'sendMs' => 'send', 'waitMs' => 'wait', 'downloadMs' => 'dl',
        ];
        $slow = '-';
        $max = -1.0;
        foreach ($labels as $key => $label) {
            $value = $timing[$key] ?? null;
            if (\is_numeric($value) && (float) $value > $max) {
                $max = (float) $value;
                $slow = $label;
            }
        }

        return $slow;
    }

    /**
     * 一条请求的耗时分解：六段条形 + 合计 + 首字节。
     *
     * 未分段时直说「只有总时长」—— 空白不是「各段都是 0」，那是相反的事实。
     *
     * @param array<string, mixed> $answer `network(request: N)` 的返回
     * @return list<string>
     */
    public static function timing(array $answer): array
    {
        $rows = $answer['rows'] ?? [];
        if (!\is_array($rows[0] ?? null)) {
            // 查不到 ≠ 没采集分段：前者是 ID 错了，后者是这条请求没测。
            return [\sprintf(
                '耗时分解查不到：%s（ID 取自骨架列表）',
                (string) ($answer['miss'] ?? 'unknown-request'),
            )];
        }
        $row = $rows[0];
        $request = (int) ($row['request'] ?? 0);
        $total = (float) ($row['elapsedMs'] ?? 0.0);
        $timing = \is_array($row['timing'] ?? null) ? $row['timing'] : null;

        if ($timing === null || !isset($timing['dnsMs'])) {
            return [\sprintf(
                '请求 #%d 耗时分解  %.2fms —— 未采集分段（旧证据包，或 worker 未回传）',
                $request,
                $total,
            )];
        }

        $protocol = (string) ($timing['protocol'] ?? '');
        $redirects = (int) ($timing['redirects'] ?? 0);
        $reused = ($timing['connectionReused'] ?? false) === true;
        $notes = \array_filter([
            $protocol !== '' ? $protocol : null,
            $redirects > 0 ? $redirects . ' 次重定向' : null,
            $reused ? '连接复用' : null,
        ]);

        $lines = [\sprintf(
            '请求 #%d 耗时分解  合计 %.2fms%s',
            $request,
            $total,
            $notes === [] ? '' : '  （' . \implode(' · ', $notes) . '）',
        )];

        $segments = [
            'dns' => $timing['dnsMs'] ?? 0.0,
            'tcp' => $timing['connectMs'] ?? 0.0,
            'tls' => $timing['tlsMs'] ?? 0.0,
            'send' => $timing['sendMs'] ?? 0.0,
            'wait' => $timing['waitMs'] ?? 0.0,
            'dl' => $timing['downloadMs'] ?? 0.0,
        ];
        $max = \max(0.01, \max(\array_map('\floatval', $segments)));
        foreach ($segments as $name => $ms) {
            $ms = (float) $ms;
            $lines[] = \sprintf(
                '  %-5s %8.2fms  %s',
                $name,
                $ms,
                \str_repeat('█', (int) \round($ms / $max * 20)),
            );
        }

        $ttfb = $total - (float) $segments['dl'];
        $redirectMs = (float) ($timing['redirectMs'] ?? 0.0);
        $lines[] = \sprintf('  首字节 %.2fms', $ttfb)
            . ($redirects > 0 ? \sprintf(' · 重定向 %.2fms（已含在合计内，不参与分段加和）', $redirectMs) : '');

        return $lines;
    }

    /**
     * 一条报文：先报元信息（格式 / 字节 / 脱敏 / 截断），再逐行打印文本。
     * 查不到时把 miss 原因与窗口一起说，不静默空输出。
     *
     * @param array<string, mixed> $answer `networkBody()` 的返回
     * @return list<string>
     */
    public static function body(array $answer): array
    {
        $request = (int) ($answer['request'] ?? 0);
        if (($answer['found'] ?? false) !== true) {
            $window = $answer['window'] ?? [];

            return [\sprintf(
                '请求 #%d 查不到：%s（报文窗口 %d..%d / 容量 %d，已存 %d 条）',
                $request,
                (string) ($answer['miss'] ?? 'unknown'),
                (int) ($window['from'] ?? 0),
                (int) ($window['to'] ?? 0),
                (int) ($window['capacity'] ?? 0),
                (int) ($window['requests'] ?? 0),
            )];
        }

        // 关掉脱敏时标题必须说清"含明文"：`redacted: 0` 与"没扫过"是两件事，
        // 只报数字会让读者把明文当成"已检查且干净"。
        $plain = ($answer['requestMeta']['redact'] ?? true) === false
            || ($answer['responseMeta']['redact'] ?? true) === false;
        $lines = [
            "请求 #{$request} 报文（"
            . ($plain ? '含明文，未脱敏' : '已脱敏')
            . '；只看这一条，不进证据包）',
        ];
        foreach (['request' => '请求', 'response' => '响应'] as $key => $name) {
            if (!\array_key_exists($key . 'Body', $answer)) {
                continue;
            }
            /** @var array{bytes: int, truncated: bool, redacted: int, redact: bool, format: string} $meta */
            $meta = $answer[$key . 'Meta'] ?? [];
            $lines[] = \sprintf(
                '  %s  %s  %d 字节  %s  %s',
                $name,
                (string) ($meta['format'] ?? 'text'),
                (int) ($meta['bytes'] ?? 0),
                ($meta['redact'] ?? true) === false
                    ? '未脱敏（明文）'
                    : '脱敏 ' . (int) ($meta['redacted'] ?? 0) . ' 处',
                ($meta['truncated'] ?? false) === true ? '已截断' : '完整',
            );
            /** @var array<string, string> $headers */
            $headers = \is_array($answer[$key . 'Headers'] ?? null) ? $answer[$key . 'Headers'] : [];
            if ($headers !== []) {
                // 头先于 body 打：定位"是不是被网关换了 Content-Type"时，头比正文先要用。
                $lines[] = '  ' . $name . '头（' . \count($headers) . ' 项）';
                foreach ($headers as $headerName => $headerValue) {
                    $lines[] = '    ' . $headerName . ': ' . $headerValue;
                }
            }
            foreach (\explode("\n", (string) ($answer[$key . 'Body'] ?? '')) as $line) {
                $lines[] = "    {$line}";
            }
        }

        return $lines;
    }
}
