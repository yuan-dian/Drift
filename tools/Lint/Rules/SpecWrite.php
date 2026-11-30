<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Rules;

use Drift\Dev\Lint\Diagnostic;
use Drift\Dev\Lint\Project;
use Drift\Dev\Lint\Rule;
use Drift\Dev\Lint\SourceQuery;

/**
 * A100：能力 payload 的字段只能经 writer trait 写。
 *
 * `interaction()` / `semanticsSpec()` 返回活对象本体，字段又是 `public`（A99 为省样板设的）
 * ⇒ 读与写在语法上长得一样。三条后果：绕过 `writeInteraction()` / `semanticsForWrite()`
 * 的 `clone` 副本；写到 `InteractionSpec::none()` 那个**静态共享实例**上（所有没声明过
 * 交互的控件一起被改，实测 `$a->interaction() === $b->interaction()` 为 true）；
 * 绕过 `mutate()` 的封存校验。
 *
 * 不改只读视图（A100 已裁决）：读侧全在热路径，包一层多态分派按 A98 是 ~47ns 对 ~15ns，
 * 而收益只是挡住本仓自己都不做的事。
 *
 * 只判赋值、不判读（读有 40 余处，全是正当用法）。盲区：经变量中转
 * （`$s = $w->interaction(); $s->x = 1;`）需要数据流分析，token 层判不了。
 */
final class SpecWrite implements Rule
{
    /** 返回能力 payload 的两个读侧入口 */
    private const READERS = ['interaction', 'semanticsSpec'];

    public function name(): string
    {
        return 'spec-write';
    }

    public function serves(): string
    {
        return 'A100';
    }

    public function summary(): string
    {
        return 'interaction() / semanticsSpec() 只能读；给字段赋值会绕过 clone 并污染共享空实例';
    }

    public function check(Project $project): array
    {
        $found = [];

        foreach ($project->files() as $file) {
            if ($project->isToolchain($file)) {
                continue; // 同 alias-mutate：工具不进 AOT 产物，产物纪律不适用
            }
            $tokens = $file->tokens();

            foreach ($tokens as $i => $tok) {
                if (!is_array($tok)) {
                    continue;
                }
                // `->` / `?->`
                if ($tok[0] !== T_OBJECT_OPERATOR && $tok[0] !== T_NULLSAFE_OBJECT_OPERATOR) {
                    continue;
                }
                $nameI = SourceQuery::nextIndex($tokens, $i + 1);
                if ($nameI === null || !is_array($tokens[$nameI]) || $tokens[$nameI][0] !== T_STRING) {
                    continue;
                }

                $hit = $this->writeAt($tokens, $nameI, $tokens[$nameI][1]);
                if ($hit === null) {
                    continue;
                }

                $found[] = new Diagnostic(
                    $this->name(),
                    Diagnostic::ERROR,
                    $file->path(),
                    $hit['line'],
                    $hit['why']
                );
            }
        }

        return $found;
    }

    /**
     * `$nameI` 处的成员名若构成一次 spec 字段写入，返回行号与理由。
     *
     * 两种形态：
     * - `->interaction()->field =` —— 经读侧入口写（最常见，也是 A100 的主要靶子）
     * - `$this->interaction->field =` / `$this->sem->field =` —— 类内部直写私有字段，
     *   同样绕过 `clone`（写侧本该走 `writeInteraction()` / `semanticsForWrite()`）
     *
     * @param list<mixed> $tokens
     * @return null|array{line: int, why: string}
     */
    private function writeAt(array $tokens, int $nameI, string $name): ?array
    {
        $after = SourceQuery::nextIndex($tokens, $nameI + 1);
        if ($after === null) {
            return null;
        }

        // 形态一：`->interaction()` / `->semanticsSpec()` 之后再 `->field =`
        if (in_array($name, self::READERS, true) && $tokens[$after] === '(') {
            $close = SourceQuery::matchBracket($tokens, $after);
            if ($close === null) {
                return null;
            }
            $arrow = SourceQuery::nextIndex($tokens, $close + 1);
            if ($arrow === null || $tokens[$arrow][0] !== T_OBJECT_OPERATOR) {
                return null;
            }
            $fieldI = SourceQuery::nextIndex($tokens, $arrow + 1);
            if ($fieldI === null || !is_array($tokens[$fieldI]) || $tokens[$fieldI][0] !== T_STRING) {
                return null;
            }
            if (!$this->isAssign($tokens, $fieldI)) {
                return null;
            }

            return [
                'line' => $tokens[$arrow][2],
                'why' => sprintf(
                    '经 %s() 的返回值给字段 `%s` 赋值 —— 读侧只读：写要经 WidgetInteraction / WidgetSemantics'
                    . '（clone 副本 + 封存校验），否则改的是共享实例（A100）',
                    $name,
                    $tokens[$fieldI][1]
                ),
            ];
        }

        // 形态二：`$this->interaction->field =` / `$this->sem->field =`
        if ($name !== 'interaction' && $name !== 'sem') {
            return null;
        }
        if ($tokens[$after][0] !== T_OBJECT_OPERATOR) {
            return null;
        }
        $fieldI = SourceQuery::nextIndex($tokens, $after + 1);
        if ($fieldI === null || !is_array($tokens[$fieldI]) || $tokens[$fieldI][0] !== T_STRING) {
            return null;
        }
        if (!$this->isAssign($tokens, $fieldI)) {
            return null;
        }

        return [
            'line' => $tokens[$after][2],
            'why' => sprintf(
                '直写 `$this->%s->%s` —— 绕过 clone：写侧只走 %s（A100）',
                $name,
                $tokens[$fieldI][1],
                $name === 'sem' ? 'semanticsForWrite()' : 'writeInteraction()'
            ),
        ];
    }

    /**
     * `$fieldI` 之后紧跟赋值号？
     *
     * ★ 只认裸 `'='`：`=>` 是 `T_DOUBLE_ARROW`、`==` / `===` 是各自的 token，
     *   不会以单字符 `'='` 出现 ⇒ 不用额外排除比较运算。
     *
     * @param list<mixed> $tokens
     */
    private function isAssign(array $tokens, int $fieldI): bool
    {
        $eq = SourceQuery::nextIndex($tokens, $fieldI + 1);
        if ($eq === null || $tokens[$eq] !== '=') {
            return false;
        }
        // `??=` / `.=` / `+=` 之类：赋值号前一个 token 会是运算符，不是字段名
        $prev = SourceQuery::prevIndex($tokens, $eq - 1);

        return $prev !== null && is_array($tokens[$prev]) && $tokens[$prev][0] === T_STRING;
    }
}
