<?php
declare(strict_types=1);

namespace Drift\DevTools\View;

/**
 * 节点卡的文本出口：把 `NodeContext` 的八段信封渲染成可读行。
 *
 * 与 Web 的节点卡读同一个查询（`nodeContext`），只是渲染不同——同 A66 `Report::lines()`
 * 的纪律：模型只有一份，出口可以有多个。
 *
 * 三条渲染纪律：
 * 1. 四态不折叠成"空"：`empty` / `unavailable` / `error` 各给一个前缀，并原样带
 *    `reason`，让"这层没采"与"这帧没内容"不再看起来一样。
 * 2. `stale` 必须显眼：几何与绘制回退到旧帧时印出真实帧号，不把旧快照说成当前帧。
 * 3. 属性段直接复用 {@see Props::lines()}，终端与页面同一份行模型。
 *
 * @internal 终端视图；`devtools/bin/debug-node.php` 是它唯一的调用方
 */
final class NodeCard
{
    /** 两字段落名：天然对齐，不需要算中文宽度。 */
    private const array LABELS = [
        'identity' => '身份',
        'geometry' => '几何',
        'layout' => '约束',
        'causality' => '因果',
        'paint' => '绘制',
        'network' => '网络',
        'properties' => '属性',
        'source' => '源码',
    ];

    /** 约束来源的读音（与页面 `HOP_SOURCE` 同义）。 */
    private const array HOP = [
        'base' => '父级内沿直接给',
        'parent-flex' => '父级 Flex 重新分配',
        'child-custom' => '子级自己改了约束',
        'parent-performLayout' => '父级布局里另算',
        'parent-outside-window' => '父级几何不在窗口里',
    ];

    /**
     * @param array<string, mixed> $answer `nodeContext` 的返回
     * @return list<string>
     */
    public static function lines(array $answer): array
    {
        $node = (int) ($answer['node'] ?? 0);
        $frame = (int) ($answer['frame'] ?? 0);
        $sections = (array) ($answer['sections'] ?? []);
        $lines = [\sprintf('节点 #%d  @帧 %d', $node, $frame)];

        foreach (self::LABELS as $name => $label) {
            $section = $sections[$name] ?? null;
            if (!\is_array($section)) {
                continue;
            }
            foreach (self::section($name, $section) as $i => $row) {
                $lines[] = ($i === 0 ? '  ' . $label . '  ' : '      ') . $row;
            }
        }

        $finding = self::finding($sections);
        if ($finding !== null) {
            $lines[] = '  → ' . $finding;
        }

        return $lines;
    }

    /**
     * 一条可复算的发现：三段同时成立才说，不猜。
     *
     * 只说"先看父边"，不说"就是父传播"——`causes` 的 kind 在这儿没细看，
     * 给方向而不是给结论。
     *
     * @param array<string, mixed> $sections
     */
    private static function finding(array $sections): ?string
    {
        $causal = (array) ($sections['causality'] ?? []);
        $geo = (array) ($sections['geometry'] ?? []);
        $net = (array) ($sections['network'] ?? []);
        if (($causal['status'] ?? '') !== 'ok' || ($causal['data']['rebuilt'] ?? false) !== true) {
            return null;
        }
        if (($geo['status'] ?? '') !== 'ok' || ($geo['data']['stale'] ?? false) !== true) {
            return null;
        }
        if (($net['status'] ?? '') !== 'empty') {
            return null;
        }

        return '本帧重建、几何仍是上一次的快照、没有请求落地：先看父边是不是只是传播';
    }

    /** @return list<string> 至少一行；多行只出现在属性段 */
    private static function section(string $name, array $section): array
    {
        $status = (string) ($section['status'] ?? 'empty');
        $reason = (string) ($section['reason'] ?? '');
        $data = \is_array($section['data'] ?? null) ? $section['data'] : [];

        if ($status === 'empty') {
            return ['· 空' . self::why($reason, $data)];
        }
        if ($status === 'unavailable') {
            return ['— 未采集' . self::why($reason, [])];
        }
        if ($status === 'error') {
            return ['✗ 出错：' . ($reason !== '' ? $reason : 'unknown')];
        }

        return match ($name) {
            'identity' => self::identity($data),
            'geometry' => [self::geometry($data)],
            'layout' => [self::layout($data)],
            'causality' => [self::causality($data)],
            'paint' => [self::paint($data)],
            'network' => [self::network($data)],
            'properties' => self::properties($data),
            'source' => [self::source($data)],
            default => ['·'],
        };
    }

    /** @return list<string> 类名一行，路径一行（路径是身份的一部分，不是另起一段） */
    private static function identity(array $data): array
    {
        $out = [\sprintf('%s · %s', (string) ($data['type'] ?? '?'), (string) ($data['status'] ?? '?'))];
        $path = (string) ($data['path'] ?? '');
        if ($path !== '') {
            $out[] = $path;
        }

        return $out;
    }

    private static function geometry(array $data): string
    {
        $size = (array) ($data['size'] ?? []);
        $offset = (array) ($data['offset'] ?? []);
        $text = \sprintf('%s×%s @ (%s,%s)', self::num($size['w'] ?? null), self::num($size['h'] ?? null),
            self::num($offset['x'] ?? null), self::num($offset['y'] ?? null));

        return $text . self::stale($data);
    }

    private static function layout(array $data): string
    {
        $chain = (array) ($data['chain'] ?? []);
        $hops = (int) ($data['hops'] ?? \count($chain));
        if ($hops === 0) {
            // 没有父级可对账，不是"对账失败"：渲染盒记录的父链到这里就断了。
            return '根盒（没有父级可对账）' . self::stale($data);
        }

        $verified = 0;
        foreach ($chain as $hop) {
            if (($hop['verified'] ?? false) === true) {
                ++$verified;
            }
        }
        $text = \sprintf('%d 跳，%d 自证', $hops, $verified);

        $first = (array) ($chain[0] ?? []);
        $source = (string) ($first['source'] ?? '');
        if ($source !== '') {
            $text .= ' · ' . (self::HOP[$source] ?? $source);
        }

        return $text . self::stale($data);
    }

    private static function causality(array $data): string
    {
        $causes = (array) ($data['causes'] ?? []);
        $text = ($data['rebuilt'] ?? false) === true ? '本帧重建' : '本帧存在但未重建';
        if ($causes !== []) {
            $text .= ' · ' . \count($causes) . ' 条边';
        }

        return $text;
    }

    private static function paint(array $data): string
    {
        $text = \sprintf('命中 %d 次 / 共 %d 次', (int) ($data['layerHits'] ?? 0), (int) ($data['paintedTotal'] ?? 0));

        return $text . self::stale($data);
    }

    private static function network(array $data): string
    {
        $parts = [];
        foreach ((array) ($data['requests'] ?? []) as $one) {
            $parts[] = \sprintf('#%d %s %s(%s)',
                (int) ($one['request'] ?? 0),
                (string) ($one['method'] ?? ''),
                (string) ($one['url'] ?? ''),
                (string) ($one['status'] ?? 0),
            );
        }

        return $parts === [] ? '有落地请求' : \implode('；', $parts);
    }

    /** 属性段只给标题与规模：字段明细是 `debug props` 的活，节点卡不抢。 */
    private static function properties(array $data): array
    {
        $view = Props::rows($data);
        $rows = (array) ($view['rows'] ?? []);
        $out = [(string) ($view['title'] ?? '')];
        if ($rows !== []) {
            $out[] = \sprintf(
                '%d 行字段；%s（drift debug props --node=%d 看全部）',
                \count($rows),
                (string) ($view['notes'][0] ?? ''),
                (int) ($data['node'] ?? 0),
            );
        }

        return $out;
    }

    private static function source(array $data): string
    {
        $file = (string) ($data['file'] ?? '?');
        $line = (int) ($data['line'] ?? 0);
        $how = ($data['via'] ?? '') === 'type'
            ? '类定义（这条链没带调用点）'
            : (string) ($data['method'] ?? '调用点');

        return \sprintf('%s:%d  %s', $file, $line, $how);
    }

    /** `stale` 时把真实帧号印出来：旧快照不能冒充当前帧。 */
    private static function stale(array $data): string
    {
        if (($data['stale'] ?? false) !== true) {
            return '';
        }

        return \sprintf('  ← 陈旧：这是第 %d 帧的快照', (int) ($data['frame'] ?? 0));
    }

    private static function why(string $reason, array $data): string
    {
        if ($reason === '') {
            return '';
        }
        $detail = (string) ($data['detail'] ?? '');

        return '（' . $reason . ($detail !== '' ? '：' . $detail : '') . '）';
    }

    /** 裸浮点不进输出：`21.199999999999996` 让人怀疑数据，而不是怀疑格式化。 */
    private static function num(mixed $value): string
    {
        if (!\is_numeric($value)) {
            return '—';
        }
        $n = (float) $value;
        if ($n === \floor($n) && \abs($n) < 1e15) {
            return (string) (int) $n;
        }

        return \rtrim(\rtrim(\sprintf('%.2f', $n), '0'), '.');
    }
}
