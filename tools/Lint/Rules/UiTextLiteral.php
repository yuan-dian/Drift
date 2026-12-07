<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Rules;

use Drift\Dev\Lint\Diagnostic;
use Drift\Dev\Lint\Project;
use Drift\Dev\Lint\RepoScope;
use Drift\Dev\Lint\Rule;

/**
 * 界面文案不许写成中文字面量 —— 必须走 `$ctx->text('key', '缺省')`（A147）。
 *
 * 判据只认**落点**：反向黑名单（诊断、日志、`Errors::report()`）一开就得给全仓
 * 1754 处中文报错串逐个豁免，所以只白名单落点。
 *
 * ★ 为什么需要它：`tools/i18n.php` 只认 `->text('…'` 这个形状，硬编码的界面文案
 *   它一个字也看不见 —— 新控件写 `Text::make('加载中…')` 时门是绿的，英文界面
 *   直接露中文。这正是 A147 想消灭的那类 bug。
 * ★ `text()` 的第二个实参**正是**允许写中文的位置，所以 `text` 不在落点表里。
 * ★ 只判**字面量**实参：`Text::make($label)` 判不了（可能已经翻好），报了只会逼人绕成 `sprintf`。
 * ★ 射程限 `src/`：应用自己的中文界面文案是正常的（它有自己的表），不该被框架规则管。
 */
final class UiTextLiteral implements Rule, RepoScope
{
    /**
     * 落点：方法名（小写）=> [要判的实参下标（0 起）, 界面角色]。
     *
     * ★ 位置是判据的一部分：`Text::of($src, $prefix, $suffix)` 的文案在第 2、3 参，
     *   而 `Option::of(string $value)` 的第 1 参是**值**不是文案 —— 只按名字判两头都错。
     * ★ `semantics(role, name)` 的文案在第 2 参（`$name`），不是第 1 参的 role。
     * ★ **不收 `new`**：`new` 的对象绝大多数不是控件（异常、值对象），收进来第一跑就
     *   误报 6 条异常消息，而 `new Text('…')` 在本仓 0 用法（文档只教链式）。宁漏勿误。
     * ★ 表里每条都必须在 `src/Widget/` 有真实方法、且有一条夹具命中（selftest 守）——
     *   否则就是改名留下的化石，既不响也不报错，只让覆盖面悄悄少一格。
     */
    private const SINKS = [
        'make'        => [[0], '控件文案'],
        'title'       => [[0], '标题'],
        'label'       => [[0], '标签'],
        'placeholder' => [[0], '占位'],
        'helper'      => [[0], '辅助说明'],
        'tooltip'     => [[0], '悬停提示'],
        'semantics'   => [[1], '无障碍名'],
        'of'          => [[1, 2], '文本前后缀'],
    ];

    /** @return array<string, array{0: list<int>, 1: string}> 落点表（selftest 用它做双向对账） */
    public static function sinks(): array
    {
        return self::SINKS;
    }

    public function name(): string
    {
        return 'ui-text-literal';
    }

    public function serves(): string
    {
        return 'A147';
    }

    public function summary(): string
    {
        return 'src/ 里界面文案不许写成中文字面量 —— 走 $ctx->text()，否则英文界面露中文';
    }

    public function check(Project $project): array
    {
        $found = [];

        foreach ($project->files() as $file) {
            if (!\str_starts_with($file->path(), 'src/')) {
                continue;
            }

            // 去空白后 `(` 的前一个 token 就是被调者 —— 跨行调用同样成立
            $tokens = \array_values(\array_filter(
                $file->tokens(),
                static fn(array|string $token): bool => !\is_array($token) || $token[0] !== T_WHITESPACE,
            ));

            $last = \count($tokens) - 2;
            for ($i = 1; $i < $last; $i++) {
                if ($tokens[$i] !== '(') {
                    continue;
                }

                $callee = $tokens[$i - 1];
                if (!\is_array($callee) || $callee[0] !== T_STRING) {
                    continue;
                }

                $sink = self::SINKS[\strtolower($callee[1])] ?? null;
                if ($sink === null) {
                    continue;
                }
                [$positions, $role] = $sink;

                $segments = self::argSegments($tokens, $i);
                foreach ($positions as $position) {
                    $arg = self::literalAt($tokens, $segments[$position] ?? []);
                    if ($arg === null || \preg_match('/[\x{4e00}-\x{9fa5}]/u', $arg[1]) !== 1) {
                        continue;
                    }

                    $found[] = new Diagnostic(
                        $this->name(),
                        Diagnostic::ERROR,
                        $file->path(),
                        $arg[2],
                        \sprintf(
                            '%s写成了字面量 %s —— 换成 $ctx->text(\'key\', %s)，否则英文界面直接露中文（诊断/日志文案不受此限）',
                            $role,
                            $arg[1],
                            $arg[1],
                        ),
                    );
                }
            }
        }

        return $found;
    }

    /**
     * 顶层逗号切出的实参段（每段是 token 下标，已去空白）。
     *
     * @param list<mixed> $tokens
     * @return list<list<int>>
     */
    private static function argSegments(array $tokens, int $open): array
    {
        $segments = [];
        $current = [];
        $depth = 0;

        for ($i = $open + 1, $count = \count($tokens); $i < $count; $i++) {
            $token = $tokens[$i];

            if ($token === ')') {
                if ($depth === 0) {
                    if ($current !== []) {
                        $segments[] = $current;
                    }

                    return $segments;
                }
                $depth--;
            } elseif ($token === '(' || $token === '[' || $token === '{') {
                $depth++;
            } elseif ($token === ']' || $token === '}') {
                $depth--;
            } elseif ($token === ',' && $depth === 0) {
                $segments[] = $current;
                $current = [];
                continue;
            }

            $current[] = $i;
        }

        return $segments;
    }

    /**
     * 该实参段若是字面量就返回它的 token；命名参数 `make(content: '…')` 跳过 `label:`。
     *
     * @param list<mixed> $tokens
     * @param list<int> $segment
     * @return null|array<int, mixed>
     */
    private static function literalAt(array $tokens, array $segment): ?array
    {
        $index = $segment[0] ?? null;
        if ($index === null) {
            return null;
        }

        $first = $tokens[$index];
        if (\is_array($first) && $first[0] === T_STRING && ($tokens[$index + 1] ?? null) === ':') {
            $index += 2;
        }

        $token = $tokens[$index] ?? null;

        return \is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING ? $token : null;
    }
}
