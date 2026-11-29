<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Rules;

use Drift\Dev\Lint\Diagnostic;
use Drift\Dev\Lint\Project;
use Drift\Dev\Lint\Rule;

/**
 * 两个字面量整数相除且除不尽 —— PHP 得 float，AOT 得截断的 int。
 *
 * ★ 真事故（2026-10-24）：`AspectRatio::make(16 / 9)` 真机画出近正方形，
 *   而 smoke 断言 640×360 全绿。tpc 把常量除法生成成 C++ `int / int` ⇒ 1。
 *
 * 只判**除不尽**的常量对：`8 / 4` 两侧都是 int 2，没有分歧，不该响。
 * 除数为 0 也放过 —— 那是"运行期就该炸"，与静默语义无关。
 *
 * ★ 左侧必须是**表达式起点**：`340.0 * 2 / 3` 的 `2` 是乘除链中间项，
 *   整链值域由链首决定（浮点链无分歧），token 层判不了 ⇒ 不判。
 *   漏报一种（链首是整数时真有分歧），换零误报。
 * 操作数带括号（`(16) / 9`）不追：token 层到此为止，漏报优于误报。
 */
final class IntLiteralDivision implements Rule
{
    public function name(): string
    {
        return 'int-literal-division';
    }

    public function serves(): string
    {
        return 'AOT';
    }

    public function summary(): string
    {
        return '常量整数相除且除不尽（如 `16 / 9`）—— 解释器得 float，AOT 得截断的 int；比值一律写浮点字面量';
    }

    public function check(Project $project): array
    {
        $found = [];

        foreach ($project->files() as $file) {
            $tokens = $file->tokens();
            $count = \count($tokens);
            for ($i = 0; $i < $count; ++$i) {
                if ($tokens[$i] !== '/') {
                    continue;
                }
                $left = self::intLiteral($tokens, $i, -1, true);
                $right = self::intLiteral($tokens, $i, 1, false);
                if ($left === null || $right === null || $right === 0 || $left % $right === 0) {
                    continue;
                }

                $found[] = new Diagnostic(
                    $this->name(),
                    Diagnostic::ERROR,
                    $file->path(),
                    self::lineBefore($tokens, $i),
                    \sprintf(
                        '常量整数除法 %d / %d 除不尽 —— AOT 下截断成 %d，解释器里是 %s；比值写浮点字面量（%d.0 / %d）',
                        $left,
                        $right,
                        \intdiv($left, $right),
                        (string) ($left / $right),
                        $left,
                        $right,
                    ),
                );
            }
        }

        return $found;
    }

    /**
     * `/` 一侧的整数字面量；不是字面量返回 null。
     *
     * `$leading` 只在左侧为 true：左侧必须站在表达式起点，否则它可能只是
     * `a * 2 / 3` 的中间项 —— 这种链的值域由链首决定，不在 token 层的判断范围。
     *
     * @param array<int, array|string> $tokens
     */
    private static function intLiteral(array $tokens, int $slash, int $step, bool $leading): ?int
    {
        $i = self::skip($tokens, $slash + $step, $step);
        if ($i === null || !\is_array($tokens[$i]) || $tokens[$i][0] !== T_LNUMBER) {
            return null;
        }
        $value = self::intOf($tokens[$i][1]);

        $prev = self::skip($tokens, $i + $step, $step);
        if ($prev === null) {
            return $value;
        }

        // 一元负号：`-16 / 9`。判它是二元还是链尾，要看符号再往前一个 token。
        if ($tokens[$prev] === '-') {
            $before = self::skip($tokens, $prev + $step, $step);
            if ($before !== null && self::endsValue($tokens[$before])) {
                return null;   // `$x - 16 / 9`：左操作数是 `$x - 16`，不是 16
            }

            return -$value;
        }

        if ($leading && self::isBinary($tokens[$prev])) {
            return null;       // `340.0 * 2 / 3` 的 `2`
        }

        return $value;
    }

    /** @param array|string $token */
    private static function isBinary(array|string $token): bool
    {
        if (\is_string($token)) {
            return \in_array($token, ['+', '*', '/', '%', '.', '&', '|', '^'], true);
        }

        return \in_array($token[0], [
            T_POW, T_SL, T_SR, T_COALESCE,
            T_BOOLEAN_AND, T_BOOLEAN_OR, T_LOGICAL_AND, T_LOGICAL_OR, T_LOGICAL_XOR,
        ], true);
    }

    /** 这个 token 能不能作为"值"的结尾 —— 用来识别二元运算符。 @param array|string $token */
    private static function endsValue(array|string $token): bool
    {
        if (\is_string($token)) {
            return \in_array($token, [')', ']', '}'], true);
        }

        return \in_array($token[0], [
            T_VARIABLE, T_LNUMBER, T_DNUMBER, T_CONSTANT_ENCAPSED_STRING,
            T_STRING, T_END_HEREDOC, T_ENCAPSED_AND_WHITESPACE,
        ], true);
    }

    /** @param array<int, array|string> $tokens */
    private static function skip(array $tokens, int $from, int $step): ?int
    {
        $count = \count($tokens);
        for ($i = $from; $i >= 0 && $i < $count; $i += $step) {
            $tok = $tokens[$i];
            if (\is_array($tok) && \in_array($tok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $i;
        }

        return null;
    }

    private static function intOf(string $literal): int
    {
        return (int) \intval(\str_replace('_', '', $literal), 0);
    }

    /** @param array<int, array|string> $tokens */
    private static function lineBefore(array $tokens, int $i): int
    {
        for (; $i >= 0; --$i) {
            if (\is_array($tokens[$i])) {
                return $tokens[$i][2];
            }
        }

        return 0;
    }
}
