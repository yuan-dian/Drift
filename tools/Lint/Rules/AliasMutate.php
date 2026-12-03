<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Rules;

use Drift\Dev\Lint\Diagnostic;
use Drift\Dev\Lint\Project;
use Drift\Dev\Lint\Rule;
use Drift\Dev\Lint\SourceQuery;

/**
 * §16.6.3 #11 → §21 A12：同一个 Widget 被 mutate 两次（A12）。
 *
 * 判据：同一个 `children([...])` 数组里，同一个根变量出现 ≥2 次**且至少一处跟写链**
 * —— `children([$t->a(), $t->b()])`、`children([$t, $t->a()])`。链式写法 `mutate()`
 * 原地改并 `return $this`（§15.2），所以第二处读到的是**已被第一处改过**的同一个实例。
 *
 * ★ 纯只读共享**不报**（A100 收窄）：`Widget::seal()` 明说 `children([$t, $t])` 合法
 *   —— Widget 是纯描述，各处各有自己的 Element。规则从前只数"元素起点的重复根"、
 *   不看后面跟不跟 `->`，把这种合法写法也报成 error。
 * ★ 只认**元素起点**的变量（紧跟 `[` 或 `,`），并把 `(...)` 深度压住：
 *   `Each::make(fn($u) => $u->name())` 里的 `$u` 出现在 `fn(` 之后 ⇒ 不误响。
 * ★ **`$this` 豁免**（2026-10-17）：`children([$this->pageA(), $this->pageB()])` 的方法
 *   工厂每次返回**新** Widget，不构成别名；不加豁免每个多子节点页都误响。
 * ★ **`$this` 的别名同样豁免**（2026-12-03，外部工程实测）：`$root = $this;` 之后
 *   `children([$root->label(), $root->label()])` 与直接写 `$this->label()` 是同一件事，
 *   而豁免只认字面 `$this` 时，把 `$this` 存进局部变量这个**最常见**的写法就全成了误报。
 * ★ 只扫 `children(`（§15.6.1 的批量子节点入口）；`->child(...)` 无此问题。
 */
final class AliasMutate implements Rule
{
    public function name(): string
    {
        return 'alias-mutate';
    }

    public function serves(): string
    {
        return 'A12';
    }

    public function summary(): string
    {
        return '同一个 children([...]) 里两次用到同一根变量且有写链 ⇒ 链式原地改会互相污染';
    }

    public function check(Project $project): array
    {
        $found = [];

        foreach ($project->files() as $file) {
            if ($project->isToolchain($file)) {
                continue; // 工具跑在 php.exe 里、不进 AOT 产物 ⇒ 产物纪律不适用（同 nano-hygiene）
            }
            $tokens = $file->tokens();
            $aliases = self::thisAliases($tokens);

            for ($i = 0, $n = count($tokens); $i < $n; $i++) {
                $tok = $tokens[$i];
                if (!is_array($tok) || $tok[0] !== T_STRING || strcasecmp($tok[1], 'children') !== 0) {
                    continue;
                }
                // 声明（`public function children(...)`）不是调用
                $prev = SourceQuery::prevIndex($tokens, $i - 1);
                if ($prev !== null && $tokens[$prev][0] === T_FUNCTION) {
                    continue;
                }
                $openI = SourceQuery::nextIndex($tokens, $i + 1);
                if ($openI === null || $tokens[$openI] !== '(') {
                    continue;
                }
                $argI = SourceQuery::nextIndex($tokens, $openI + 1);
                if ($argI === null || $tokens[$argI] !== '[') {
                    continue;
                }
                $closeI = SourceQuery::matchBracket($tokens, $argI);
                if ($closeI === null) {
                    continue;
                }

                foreach ($this->duplicateRoots($tokens, $argI, $closeI, $aliases) as $hit) {
                    $found[] = new Diagnostic(
                        $this->name(),
                        Diagnostic::ERROR,
                        $file->path(),
                        $hit['line'],
                        sprintf(
                            "同一个 \$%s 在 children([...]) 里用了 %d 次且带写链 —— 链式 mutate() 原地改并 return \$this ⇒ 两个孩子共享一份配置（A12）",
                            $hit['name'],
                            $hit['count']
                        )
                    );
                }

                $i = $closeI;
            }
        }

        return $found;
    }

    /**
     * 数组字面量里，出现在**元素起点**的变量根；同一个根出现 ≥2 次且至少一处跟写链即报。
     *
     * @param list<mixed> $tokens
     * @param array<string, true> $aliases `$x = $this;` 的变量名（与 `$this` 同待遇）
     * @return list<array{name: string, line: int, count: int}>
     */
    private function duplicateRoots(array $tokens, int $open, int $close, array $aliases): array
    {
        $seen = [];      // name => first line
        $dupes = [];     // name => [line, count]
        $chains = [];    // name => 至少一处跟了 `->m(` 写链
        $arrDepth = 1;   // 已进入最外层数组
        $parenDepth = 0;
        $expectRoot = true;

        for ($i = $open + 1; $i < $close; $i++) {
            $tok = $tokens[$i];
            if (is_array($tok)) {
                if ($tok[0] === T_WHITESPACE || $tok[0] === T_COMMENT || $tok[0] === T_DOC_COMMENT) {
                    continue;
                }
                if ($expectRoot && $arrDepth === 1 && $parenDepth === 0 && $tok[0] === T_VARIABLE) {
                    $name = ltrim($tok[1], '$');
                    if ($name === 'this' || isset($aliases[$name])) {
                        $expectRoot = false; // `$this->工厂()` 每次返回新实例 ⇒ 别名不成立（见类注释）
                        continue;
                    }
                    if (isset($seen[$name])) {
                        $dupes[$name] = ['line' => $tok[2], 'count' => ($dupes[$name]['count'] ?? 1) + 1];
                    } else {
                        $seen[$name] = $tok[2];
                    }
                    if ($this->hasChain($tokens, $i)) {
                        $chains[$name] = true;
                    }
                    $expectRoot = false;
                }
                continue;
            }

            if ($tok === '[') {
                $arrDepth++;
                continue;
            }
            if ($tok === ']') {
                $arrDepth--;
                continue;
            }
            if ($tok === '(') {
                $parenDepth++;
                continue;
            }
            if ($tok === ')') {
                if ($parenDepth > 0) {
                    $parenDepth--;
                }
                continue;
            }
            if ($tok === ',' && $arrDepth === 1 && $parenDepth === 0) {
                $expectRoot = true;
            }
        }

        $out = [];
        foreach ($dupes as $name => $hit) {
            if (empty($chains[$name])) {
                continue; // 纯只读共享：`children([$t, $t])` 合法（见类注释）
            }
            $out[] = ['name' => $name, 'line' => $hit['line'], 'count' => $hit['count']];
        }

        return $out;
    }

    /**
     * 文件里 `$x = $this;` 形态的变量名。
     *
     * 只要这一处赋值就豁免：`$this` 的方法工厂返回新控件，把 `$this` 存进局部变量
     * 不改变这件事。反过来的形状（`$w = $this->card();`）不受影响 —— 赋值右侧不是 `$this`。
     *
     * @param list<mixed> $tokens
     * @return array<string, true>
     */
    private static function thisAliases(array $tokens): array
    {
        $out = [];
        $count = count($tokens);

        for ($i = 0; $i < $count; ++$i) {
            $tok = $tokens[$i];
            if (!is_array($tok) || $tok[0] !== T_VARIABLE || $tok[1] === '$this') {
                continue;
            }
            $assign = SourceQuery::nextIndex($tokens, $i + 1);
            if ($assign === null || $tokens[$assign] !== '=') {
                continue;
            }
            $value = SourceQuery::nextIndex($tokens, $assign + 1);
            if ($value === null || !is_array($tokens[$value])) {
                continue;
            }
            if ($tokens[$value][0] === T_VARIABLE && $tokens[$value][1] === '$this') {
                $out[ltrim($tok[1], '$')] = true;
            }
        }

        return $out;
    }

    /**
     * 变量后面跟了 `->m(` / `?->m(` 形态的写链。
     *
     * ★ 只认"方法调用"：`->name` 属性读不是链式写（Widget 的链式方法全部 `return $this`）。
     *
     * @param list<mixed> $tokens
     */
    private function hasChain(array $tokens, int $varI): bool
    {
        $arrow = SourceQuery::nextIndex($tokens, $varI + 1);
        if ($arrow === null || !is_array($tokens[$arrow])) {
            return false;
        }
        if ($tokens[$arrow][0] !== T_OBJECT_OPERATOR && $tokens[$arrow][0] !== T_NULLSAFE_OBJECT_OPERATOR) {
            return false;
        }
        $nameI = SourceQuery::nextIndex($tokens, $arrow + 1);
        if ($nameI === null || !is_array($tokens[$nameI]) || $tokens[$nameI][0] !== T_STRING) {
            return false;
        }
        $callI = SourceQuery::nextIndex($tokens, $nameI + 1);

        return $callI !== null && $tokens[$callI] === '(';
    }
}
