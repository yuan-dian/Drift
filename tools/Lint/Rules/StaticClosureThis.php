<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Rules;

use Drift\Dev\Lint\Diagnostic;
use Drift\Dev\Lint\Project;
use Drift\Dev\Lint\Rule;
use Drift\Dev\Lint\SourceQuery;

/**
 * `static` 闭包里用 `$this` —— 解释器只在执行到那行才炸，tpc 翻译期直接拒。
 *
 * PHP 编译期不报（`static function () { return $this->x; }` 能过 `php -l`），
 * 所以"那个分支没走到"等于全绿；AOT 构建停在
 * `The variable $this is undefined`。与 `int-literal-division` 同一类：
 * token 层判得准、零误报（A88 的机械化原则）。
 *
 * 判据：一个 `$this` 往外走，**第一个能确定"这里有没有对象"的作用域**是 static。
 *
 * ★ 不能只看最内层：`static function () { return function () { $this->x; }; }` 的
 *   最内层是普通闭包，但外层静态闭包没有对象，内层继承的也是"没有" ⇒ 要报。
 *   反过来，具名方法体里有对象（`$this` 就是那个实例）⇒ 走到它就停。
 * ★ 静态闭包里可以出现**匿名类**，它的方法照常有 `$this`（`tools/golden-raster.php`
 *   就这么写）。按"外层有 static 闭包就报"会把它咬红 —— 误报比漏报贵（A88）。
 * ★ 一个 `$this` 只报一次：遍历 token 而不是遍历作用域，天然去重。
 */
final class StaticClosureThis implements Rule
{
    public function name(): string
    {
        return 'static-closure-this';
    }

    public function serves(): string
    {
        return 'AOT';
    }

    public function summary(): string
    {
        return '`static` 闭包里不许用 `$this`（解释器执行到才炸，tpc 编译期直接拒）—— 去掉 static 或 use 进来';
    }

    public function check(Project $project): array
    {
        $found = [];

        foreach ($project->files() as $file) {
            $tokens = $file->tokens();
            $scopes = self::scopes($tokens);
            if ($scopes === []) {
                continue;
            }

            foreach ($tokens as $index => $token) {
                if (!\is_array($token) || $token[0] !== T_VARIABLE || $token[1] !== '$this') {
                    continue;
                }

                if (!self::losesObject($scopes, $index)) {
                    continue;
                }

                $found[] = new Diagnostic(
                    $this->name(),
                    Diagnostic::ERROR,
                    $file->path(),
                    $token[2],
                    'static 作用域里用了 $this —— 静态闭包 / 静态方法都不绑对象：'
                        . '解释器执行到这行才报 "Using $this when not in object context"，tpc 在翻译期就拒。'
                        . "\n" . '修法：① 去掉 `static`（闭包会绑当前对象）；'
                        . '② 或把要用的值 `use (...)` 进来、作为形参传入。',
                );
            }
        }

        return $found;
    }

    /**
     * 全部函数作用域的 `[起, 止, 是否 static, 是否具名方法]`。
     *
     * @param array<int, array|string> $tokens
     * @return list<array{int, int, bool, bool}>
     */
    private static function scopes(array $tokens): array
    {
        $scopes = [];
        $count = \count($tokens);

        for ($i = 0; $i < $count; ++$i) {
            $token = $tokens[$i];
            if (!\is_array($token)) {
                continue;
            }

            $method = false;
            if ($token[0] === T_FN) {
                $span = self::arrowSpan($tokens, $i);
            } elseif ($token[0] === T_FUNCTION) {
                $span = self::functionSpan($tokens, $i, $method);
            } else {
                continue;
            }
            if ($span === null) {
                continue;
            }

            $scopes[] = [$span[0], $span[1], self::precededByStatic($tokens, $i), $method];
        }

        return $scopes;
    }

    /**
     * 这个 `$this` 的对象是不是被某个 static 作用域掐掉了。
     *
     * 从最内层往外走：static ⇒ 掐掉了；具名方法 ⇒ 对象在这里出现，停；
     * 普通闭包 ⇒ 继承外层的对象，继续走。走到顶还没结论 ⇒ 不归本规则管
     * （顶层闭包里的 `$this` 本来就无对象，但那不是 AOT 差异，留给运行期）。
     *
     * @param list<array{int, int, bool, bool}> $scopes
     */
    private static function losesObject(array $scopes, int $index): bool
    {
        $inside = [];
        foreach ($scopes as $scope) {
            if ($index > $scope[0] && $index < $scope[1]) {
                $inside[] = $scope;
            }
        }
        usort($inside, static fn(array $a, array $b): int => ($a[1] - $a[0]) <=> ($b[1] - $b[0]));

        foreach ($inside as $scope) {
            if ($scope[2]) {
                return true;
            }
            if ($scope[3]) {
                return false;
            }
        }

        return false;
    }

    /**
     * `static` 修饰就是紧邻的**前一个**有意义的 token —— 方法声明与闭包同一个写法。
     *
     * 不从 `static` 往后认：`public static function name()` 与 `static function () {}`
     * 在那一边长得一样，分不出方法声明与闭包；而这一边两者都确实是 static。
     *
     * @param array<int, array|string> $tokens
     */
    private static function precededByStatic(array $tokens, int $function): bool
    {
        $prev = SourceQuery::prevIndex($tokens, $function - 1);

        return $prev !== null && \is_array($tokens[$prev]) && $tokens[$prev][0] === T_STATIC;
    }

    /**
     * 具名函数 / 闭包体：形参表之后第一个 `{` 到配对的 `}`。
     *
     * `;` 先到就是抽象方法 / 接口方法（没有体）⇒ null，否则会一路吃到下一个函数的括号。
     *
     * @param array<int, array|string> $tokens
     * @param bool $method 出参：`function` 后面紧跟名字 ⇒ 具名方法
     * @return null|array{int, int}
     */
    private static function functionSpan(array $tokens, int $function, bool &$method): ?array
    {
        $params = self::afterReference($tokens, $function + 1);
        if ($params === null) {
            return null;
        }
        if (\is_array($tokens[$params]) && $tokens[$params][0] === T_STRING) {
            $method = true;
            $params = SourceQuery::nextIndex($tokens, $params + 1);   // 具名：跳过名字
        }
        if ($params === null || $tokens[$params] !== '(') {
            return null;
        }

        $paramsEnd = SourceQuery::matchBracket($tokens, $params);
        if ($paramsEnd === null) {
            return null;
        }

        $count = \count($tokens);
        for ($i = $paramsEnd + 1; $i < $count; ++$i) {
            if ($tokens[$i] === ';') {
                return null;
            }
            if ($tokens[$i] === '{') {
                $end = SourceQuery::matchBracket($tokens, $i);

                return $end === null ? null : [$i, $end];
            }
        }

        return null;
    }

    /**
     * 箭头函数的体：`=>` 起，到宿主表达式结束（`;` / `,` / 宿主右括号）为止。
     *
     * @param array<int, array|string> $tokens
     * @return null|array{int, int}
     */
    private static function arrowSpan(array $tokens, int $fn): ?array
    {
        $params = SourceQuery::nextIndex($tokens, $fn + 1);
        if ($params === null || $tokens[$params] !== '(') {
            return null;
        }
        $paramsEnd = SourceQuery::matchBracket($tokens, $params);
        if ($paramsEnd === null) {
            return null;
        }

        $count = \count($tokens);
        $arrow = null;
        for ($i = $paramsEnd + 1; $i < $count; ++$i) {
            if (\is_array($tokens[$i]) && $tokens[$i][0] === T_DOUBLE_ARROW) {
                $arrow = $i;
                break;
            }
        }
        if ($arrow === null) {
            return null;
        }

        $depth = 0;
        for ($i = $arrow + 1; $i < $count; ++$i) {
            $tok = $tokens[$i];
            if (\is_array($tok)) {
                continue;
            }
            if ($tok === '(' || $tok === '[' || $tok === '{') {
                ++$depth;
                continue;
            }
            if ($tok === ')' || $tok === ']' || $tok === '}') {
                if ($depth === 0) {
                    return [$arrow, $i];
                }
                --$depth;
                continue;
            }
            if ($depth === 0 && ($tok === ';' || $tok === ',')) {
                return [$arrow, $i];
            }
        }

        return [$arrow, $count];
    }

    /**
     * 跳过引用符 `&`，给出下一个 token 的下标。
     *
     * @param array<int, array|string> $tokens
     */
    private static function afterReference(array $tokens, int $from): ?int
    {
        $i = SourceQuery::nextIndex($tokens, $from);
        while ($i !== null) {
            $tok = $tokens[$i];
            $amp = $tok === '&' || (\is_array($tok) && $tok[1] === '&');
            if (!$amp) {
                return $i;
            }
            $i = SourceQuery::nextIndex($tokens, $i + 1);
        }

        return null;
    }
}
