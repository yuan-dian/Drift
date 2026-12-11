<?php
declare(strict_types=1);

namespace Drift\Dev\Lint;

/**
 * token 级的类结构查询 —— 需要"方法体范围 / 属性表 / 实现列表"的规则共用一处实现。
 *
 * 只抽编译期可见的事实（G1）：类名、`extends`/`implements`、声明的属性与其类型、
 * 方法体的 token 区间。不预判任何规则的判据。
 *
 * ★ 与 `SourceFile::parse()` 的分工：那边扫"文件级"事实（命名空间 / use / 引用），
 *   这边扫"类内部"事实。两边都只有 token 可见性，不引入 php-parser。
 */
final class SourceQuery
{
    private const SKIP = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];

    /** PHP 内建类型：解析时保持小写原文，不套命名空间 */
    private const BUILTIN_TYPES = [
        'int' => true, 'float' => true, 'string' => true, 'bool' => true,
        'array' => true, 'object' => true, 'mixed' => true, 'callable' => true,
        'iterable' => true, 'void' => true, 'never' => true, 'null' => true,
        'true' => true, 'false' => true, 'self' => true, 'static' => true, 'parent' => true,
    ];

    /** 属性声明里"可见性"与 `$name` 之间允许出现的类型 token */
    private const TYPE_TOKENS = [
        T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NS_SEPARATOR,
        T_ARRAY, T_CALLABLE, T_STATIC, T_READONLY,
    ];

    private function __construct()
    {
    }

    /**
     * 下一个有效 token 的下标。
     *
     * @param list<mixed> $tokens
     */
    public static function nextIndex(array $tokens, int $i): ?int
    {
        for ($n = count($tokens); $i < $n; $i++) {
            $tok = $tokens[$i];
            if (is_array($tok) && in_array($tok[0], self::SKIP, true)) {
                continue;
            }
            return $i;
        }
        return null;
    }

    /**
     * 上一个有效 token 的下标。
     *
     * @param list<mixed> $tokens
     */
    public static function prevIndex(array $tokens, int $i): ?int
    {
        for (; $i >= 0; $i--) {
            $tok = $tokens[$i];
            if (is_array($tok) && in_array($tok[0], self::SKIP, true)) {
                continue;
            }
            return $i;
        }
        return null;
    }

    /**
     * "这里必须是类"的三处语境里的类名 + 行号：`new X` / `X::` / `catch (X $e)`。
     *
     * 为什么只收这三处：它们是 **PHP 不在加载时报错**的位置 ——
     * - `new X` 与 `X::` 在运行期抛 `class not found`（`X::class` 更糟：静默返回字符串）；
     * - `catch (X $e)` 连错都不抛，**这一条 catch 永远不命中**（与 `instanceof` 同一种静默）。
     * `extends` / `implements` 不在此列：漏 use 在类加载时就 fatal，任何一次挂载/测试
     * 都会红，静态规则只是重复已有的保险。
     *
     * 边界（与 `instanceofNames()` 同一套口径）：
     * - 右侧/左侧是变量（`new $cls` / `$cls::m()`）⇒ 不判
     * - `self` / `static` / `parent` ⇒ 不判（语言结构关键字）
     * - `new class {…}`（匿名类）⇒ 不判
     *
     * @param list<mixed> $tokens
     * @return list<array{name: string, line: int, among: string}> among ∈ new|static|catch
     */
    public static function classNames(array $tokens): array
    {
        $out = [];

        foreach ($tokens as $i => $tok) {
            if (!is_array($tok)) {
                continue;
            }

            if ($tok[0] === T_NEW) {
                $at = self::nextIndex($tokens, $i + 1);
                $name = $at === null ? null : self::classNameAt($tokens, $at);
                if ($name !== null) {
                    $out[] = ['name' => $name[0], 'line' => $name[1], 'among' => 'new'];
                }
                continue;
            }

            if ($tok[0] === T_CATCH) {
                foreach (self::catchNames($tokens, $i) as [$name, $line]) {
                    $out[] = ['name' => $name, 'line' => $line, 'among' => 'catch'];
                }
                continue;
            }

            // `X::`（静态调用 / 常量 / `::class`）—— 只有名字后面紧跟 `::` 才算
            $at = self::nextIndex($tokens, $i + 1);
            if ($at === null) {
                continue;
            }
            $next = $tokens[$at];
            if (!is_array($next) || $next[0] !== T_DOUBLE_COLON) {
                continue;
            }
            $name = self::classNameAt($tokens, $i, false);
            if ($name !== null) {
                $out[] = ['name' => $name[0], 'line' => $name[1], 'among' => 'static'];
            }
        }

        return $out;
    }

    /**
     * 下标 `$i` 处若是类名，返回 [名字, 行号]；否则 null。
     *
     * @param list<mixed> $tokens
     * @return null|array{0: string, 1: int}
     */
    private static function classNameAt(array $tokens, int $i, bool $qualified = true): ?array
    {
        $tok = $tokens[$i] ?? null;
        if (!is_array($tok)) {
            return null;
        }
        $ok = $qualified
            ? in_array($tok[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
            : in_array($tok[0], [T_STRING, T_NAME_QUALIFIED], true);
        if (!$ok) {
            return null;
        }
        if (in_array(strtolower($tok[1]), ['self', 'static', 'parent'], true)) {
            return null;
        }

        return [$tok[1], $tok[2]];
    }

    /**
     * `catch (A | B $e)` 里 `$e` 之前的全部类名。
     *
     * @param list<mixed> $tokens
     * @return list<array{0: string, 1: int}>
     */
    private static function catchNames(array $tokens, int $catch): array
    {
        $open = self::nextIndex($tokens, $catch + 1);
        if ($open === null || $tokens[$open] !== '(') {
            return [];
        }

        $out = [];
        for ($i = self::nextIndex($tokens, $open + 1); $i !== null; $i = self::nextIndex($tokens, $i + 1)) {
            $tok = $tokens[$i];
            if ($tok === ')' || $tok === '|') {
                if ($tok === ')') {
                    break;
                }
                continue;
            }
            if (is_array($tok) && $tok[0] === T_VARIABLE) {
                break;
            }
            $name = self::classNameAt($tokens, $i);
            if ($name !== null) {
                $out[] = $name;
            }
        }

        return $out;
    }

    /**
     * 全部 `instanceof` 右侧的候选类名（短名 / 相对限定名）+ 行号。
     *
     * ★ 抽在这里的理由：两条规则都要它 —— `class-missing-use` 的 `instanceof` 落点
     *   （短名看不看得见）与 `app-instanceof-concrete`（认的是接口还是下层具体类）。
     *   同一份 token 遍历写两遍，判据迟早会漂移（一处补了边界、另一处没补）。
     *
     * 边界（两条规则共用，改这里就是两条一起改）：
     * - 右侧是变量（`$x instanceof $y`）⇒ 不判
     * - 右侧是全限定名（`\A\B`）⇒ 不判（写全了不会错）
     * - `self` / `static` / `parent` ⇒ 不判（语言结构关键字，不是类名）
     *
     * @param list<mixed> $tokens
     * @return list<array{0: string, 1: int}> [类名, 行号]
     */
    public static function instanceofNames(array $tokens): array
    {
        $out = [];

        foreach ($tokens as $i => $tok) {
            if (!is_array($tok) || $tok[0] !== T_INSTANCEOF) {
                continue;
            }
            $nextI = self::nextIndex($tokens, $i + 1);
            if ($nextI === null) {
                continue;
            }
            $next = $tokens[$nextI];
            if (!is_array($next)) {
                continue;
            }
            if ($next[0] !== T_STRING && $next[0] !== T_NAME_QUALIFIED) {
                continue;
            }
            if (in_array(strtolower($next[1]), ['self', 'static', 'parent'], true)) {
                continue;
            }
            $out[] = [$next[1], $next[2]];
        }

        return $out;
    }

    /**
     * 区间内的**实例方法调用**：`->name(` 且 `name` 命中 `$names`。
     *
     * ★ 为什么放在 `SourceQuery` 而不是各规则自己写：`subscriber-mark` 与
     *   `nested-subscribe` 判的是同一件事（"这里有没有发起订阅"），一个在方法体里
     *   找、一个在 `items()` 参数里找 ⇒ **同一个口径，两个落点**。
     * ★ 只认 `->`（实例调用）。静态调用 `Foo::select(` 是 `::`，不在此列 ——
     *   它不产生"谁在订阅"的问题。
     *
     * @param list<string> $names 小写方法名
     * @return list<array{name: string, line: int}>
     */
    public static function methodCalls(SourceFile $file, int $from, int $to, array $names): array
    {
        $tokens = $file->tokens();
        $hits = [];

        for ($i = $from; $i < $to; $i++) {
            $tok = $tokens[$i];
            if (!is_array($tok) || $tok[0] !== T_OBJECT_OPERATOR) {
                continue;
            }
            $nameI = self::nextIndex($tokens, $i + 1);
            if ($nameI === null || $tokens[$nameI][0] !== T_STRING) {
                continue;
            }
            // ★ `->` 之后的属性名/方法名是 **T_STRING**（不是 T_VARIABLE —— 只有 `$foo` 才是）
            $name = strtolower($tokens[$nameI][1]);
            if (!in_array($name, $names, true)) {
                continue;
            }
            $callI = self::nextIndex($tokens, $nameI + 1);
            if ($callI === null || $tokens[$callI] !== '(') {
                continue;
            }
            // ★ `index` 收 `->` 的下标：调用方要判**接收者**（`$this->m(...)` 与
            //   `$obj->m(...)` 是两件不同的事 —— 前者"自己就是那个东西"，
            //   后者"在配置别人的东西"）。
            $hits[] = ['name' => $name, 'line' => $tokens[$i][2], 'index' => $i];
        }

        return $hits;
    }

    /**
     * 括号匹配：从 `(` / `{` / `[` 的下标找对应闭合下标。
     *
     * @param list<mixed> $tokens
     * @return null|int 找不到（源码不完整）时返回 null
     */
    public static function matchBracket(array $tokens, int $open): ?int
    {
        $openChar = is_array($tokens[$open]) ? null : $tokens[$open];
        $closeChar = match ($openChar) {
            '(' => ')',
            '{' => '}',
            '[' => ']',
            default => null,
        };
        if ($closeChar === null) {
            return null;
        }
        $depth = 0;
        for ($i = $open, $n = count($tokens); $i < $n; $i++) {
            $tok = $tokens[$i];
            if (is_array($tok)) {
                continue;
            }
            if ($tok === $openChar) {
                $depth++;
                continue;
            }
            if ($tok === $closeChar) {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }
        return null;
    }

    /**
     * 从闭括号往回找它的开括号（`matchBracket()` 的逆运算）。
     *
     * 用途：判定链式调用的**接收者起点** —— `X::make(…)->padding()` 里
     * `padding` 的接收者是前面那个 `(…)`，要知道它属于谁就必须先回退到开括号。
     *
     * @param list<mixed> $tokens
     * @return null|int
     */
    public static function matchOpenBracket(array $tokens, int $close): ?int
    {
        $closeChar = is_array($tokens[$close]) ? null : $tokens[$close];
        $openChar = match ($closeChar) {
            ')' => '(',
            '}' => '{',
            ']' => '[',
            default => null,
        };
        if ($openChar === null) {
            return null;
        }
        $depth = 0;
        for ($i = $close; $i >= 0; $i--) {
            $tok = $tokens[$i];
            if (is_array($tok)) {
                continue;
            }
            if ($tok === $closeChar) {
                $depth++;
                continue;
            }
            if ($tok === $openChar) {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }
        return null;
    }

    /**
     * 文件内每个类的结构。
     *
     * ★ **多命名空间文件**：fqn 用的是**该类所在位置当时生效的** namespace，
     *   不是 `$file->namespace()`（后者给的是文件里最后一个）。单命名空间文件
     *   两者相同所以看不出来；`drift_lib.stub.php` 有 11 个 namespace ⇒
     *   不按位置算的话，第 2 个之后的类全被算进最后一个命名空间。
     *   （`export-surface-drift` 要读这个产物才暴露出来。）
     *
     * @return list<array{
     *     name: string,
     *     fqn: string,
     *     line: int,
     *     kind: string,
     *     readonly: bool,
     *     extends: list<string>,
     *     implements: list<string>,
     *     properties: array<string, string>,
     *     methods: array<string, array{start: int, end: int, line: int}>,
     *     constants: list<string>,
     *     bodyStart: int, bodyEnd: int
     * }>
     *         `properties`：小写属性名 => 解析后的类型 FQN（无类型声明 ⇒ 空字符串，不入表）；
     *                       含构造器提升参数（`__construct(private Cell $x)`）
     *         `methods`：小写方法名 => 方法体的 `{`…`}` token 区间（无体的不记）
     *         `constants`：类常量声明名（原文大小写；边界见 readBody 内注释）
     *         `bodyStart`/`bodyEnd`：类体 `{`…`}` 的 token 区间
     */
    public static function classes(SourceFile $file): array
    {
        $tokens = $file->tokens();
        $out = [];
        $ns = '';

        for ($i = 0, $n = count($tokens); $i < $n; $i++) {
            $tok = $tokens[$i];
            if (!is_array($tok)) {
                continue;
            }
            $id = $tok[0];

            // namespace 声明：更新"当前生效的命名空间"（`public function namespace()`
            // 那类用法后面跟 `(`，声明后面跟名字或 `{`，据此区分）
            if ($id === T_NAMESPACE) {
                $after = self::nextIndex($tokens, $i + 1);
                if ($after !== null && SourceFile::startsNameOrBlock($tokens[$after][0])) {
                    $ns = SourceFile::readName($tokens, $i + 1);
                }
                continue;
            }

            if ($id !== T_CLASS && $id !== T_INTERFACE && $id !== T_TRAIT && $id !== T_ENUM) {
                continue;
            }
            // `Foo::class` 与 `new class {…}` 都不是声明
            // ★ 单字符 token（`{` / `;` …）没有 [1]/[2]，且 `$tok[0]` 取到的是字符而非 id
        //   ⇒ 先用 is_array 护一下，否则分支永远不命中。
            $prev = self::prevIndex($tokens, $i - 1);
            $prevId = $prev !== null && is_array($tokens[$prev]) ? $tokens[$prev][0] : null;
            if ($prevId !== null && in_array($prevId, [T_DOUBLE_COLON, T_NEW], true)) {
                continue;
            }

            $readonly = $prevId === T_READONLY;

            $info = self::readClass($file, $i, $id, $ns, $readonly);
            if ($info !== null) {
                $out[] = $info;
                $i = $info['bodyEnd'];
            }
        }

        return $out;
    }

    /**
     * @param list<mixed> $tokens
     * @return null|array{
     *     name: string, fqn: string, line: int, kind: string, readonly: bool,
     *     extends: list<string>, implements: list<string>,
     *     properties: array<string, string>,
     *     methods: array<string, array{start: int, end: int, line: int}>,
     *     constants: list<string>,
     *     bodyStart: int, bodyEnd: int
     * }
     * @param string $ns 该类位置当时生效的命名空间（多命名空间文件按位置算，见 classes() 注释）
     */
    private static function readClass(SourceFile $file, int $classToken, int $id, string $ns, bool $readonly): ?array
    {
        $tokens = $file->tokens();
        $nameI = self::nextIndex($tokens, $classToken + 1);
        if ($nameI === null || $tokens[$nameI][0] !== T_STRING) {
            return null;
        }
        $name = $tokens[$nameI][1];

        $extends = [];
        $implements = [];

        // 读到类体的 `{`；enum 可能带 `: int` 备份类型，一并放行
        $j = $nameI + 1;
        $open = null;
        for (; $j < count($tokens); $j++) {
            $tok = $tokens[$j];
            if (is_array($tok)) {
                if ($tok[0] === T_EXTENDS) {
                    $j = self::readNameList($file, $j + 1, $extends) - 1;
                    continue;
                }
                if ($tok[0] === T_IMPLEMENTS) {
                    $j = self::readNameList($file, $j + 1, $implements) - 1;
                    continue;
                }
                continue;
            }
            if ($tok === '{') {
                $open = $j;
                break;
            }
            if ($tok === ';') {
                return null; // `class Foo;` 之类不完整声明
            }
        }
        if ($open === null) {
            return null;
        }
        $close = self::matchBracket($tokens, $open);
        if ($close === null) {
            return null;
        }

        // ★ `$id` 是**整数** token 常量（T_INTERFACE 等），不是字符串
        //   —— 写成字符串分支会全部落空（除非定义了同名常量）。
        $kind = match ($id) {
            T_INTERFACE => 'interface',
            T_TRAIT => 'trait',
            T_ENUM => 'enum',
            default => 'class',
        };
        $info = [
            'name' => $name,
            'fqn' => ltrim($ns . '\\' . $name, '\\'),
            'line' => $tokens[$classToken][2],
            'kind' => $kind,
            'readonly' => $readonly,
            'extends' => $extends,
            'implements' => $implements,
            'properties' => [],
            'methods' => [],
            'constants' => [],
            'bodyStart' => $open,
            'bodyEnd' => $close,
        ];

        // ★ 不能用 `+=`：`$info` 里 properties/methods 两个键已存在（空数组），
        //   联合运算符对已存在的键不做任何事 ⇒ 整个类体都会被静默丢掉。
        $body = self::readBody($file, $open, $close);
        // 提升参数与显式属性是同一件事（都是类属性），合成一张表给规则用 ——
        // 否则每条规则都要记两处来源，迟早漏一处（dead-subscription 就是这么漏的）。
        $info['properties'] = $body['properties'] + $body['promoted'];
        $info['promoted'] = $body['promoted'];
        $info['ctorParams'] = $body['ctorParams'];
        $info['traits'] = $body['traits'];
        $info['methods'] = $body['methods'];
        $info['constants'] = $body['constants'];

        return $info;
    }

    /**
     * 读 `extends` / `implements` 后逗号分隔的名字表，解析为 FQN。
     *
     * @param list<string> $into
     * @param list<mixed> $tokens
     * @return int 名字表之后第一个 token 的下标
     */
    private static function readNameList(SourceFile $file, int $from, array &$into): int
    {
        $tokens = $file->tokens();
        $i = self::nextIndex($tokens, $from);
        $name = '';
        $lastContent = $from;

        // ★ 必须走 nextIndex：`implements Foo` 的 `implements` 与 `Foo` 之间有空白，
        //   裸 for 会被 T_WHITESPACE 打断 ⇒ 整张表读成空（类层级全部丢失）。
        while ($i !== null) {
            $tok = $tokens[$i];
            if (is_array($tok) && in_array($tok[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NS_SEPARATOR], true)) {
                $name .= $tok[1];
                $lastContent = $i;
                $i = self::nextIndex($tokens, $i + 1);
                continue;
            }
            if (!is_array($tok) && $tok === ',') {
                if ($name !== '') {
                    $into[] = $file->resolveName(trim($name, '\\'));
                    $name = '';
                }
                $lastContent = $i;
                $i = self::nextIndex($tokens, $i + 1);
                continue;
            }
            break;
        }
        if ($name !== '') {
            $into[] = $file->resolveName(trim($name, '\\'));
        }

        return $lastContent + 1;
    }

    /**
     * 类体：属性表 + 方法体区间表。
     *
     * ★ 单次前进：命中 `function` 就整块跳过方法体 ⇒ 方法体里的局部变量不会被误读成属性。
     * ★ 构造器提升参数不在此列：它们在**参数表**里，由 `readPromoted()` 单独读进 `promoted`。
     *   跳过方法体是有意契约，不为了让提升参数可见而放宽它。
     *
     * @return array{properties: array<string, string>, promoted: array<string, string>, ctorParams: list<string>, traits: list<string>, methods: array<string, array{start: int, end: int, line: int}>, constants: list<string>}
     *         `constants`：类常量声明名（原文大小写；一条多常量声明只记首名）；
     *         `ctorParams`：构造器**全部**参数名（保序、原大小写 —— 提升与否都在，`FIELDS` 要对的是这一份）；
     *         `traits`：类体内 `use` 的 trait FQN
     */
    private static function readBody(SourceFile $file, int $open, int $close): array
    {
        $tokens = $file->tokens();
        $properties = [];
        $promoted = [];
        $ctorParams = [];
        $traits = [];
        $methods = [];
        $constants = [];

        for ($j = $open + 1; $j < $close; $j++) {
            $tok = $tokens[$j];
            if (!is_array($tok)) {
                continue;
            }

            // 类体内的 `use`：方法体已被下面的 T_FUNCTION 分支整块跳过，
            // 所以这里命中的一定是 trait use（闭包 `use (...)` 到不了）。
            if ($tok[0] === T_USE) {
                $nameI = self::nextIndex($tokens, $j + 1);
                while ($nameI !== null && is_array($tokens[$nameI])) {
                    $id = $tokens[$nameI][0];
                    if ($id === T_STRING || $id === T_NAME_QUALIFIED || $id === T_NAME_FULLY_QUALIFIED || $id === T_NS_SEPARATOR) {
                        $name = '';
                        while ($nameI !== null && is_array($tokens[$nameI])) {
                            $name .= $tokens[$nameI][1];
                            $nameI = self::nextIndex($tokens, $nameI + 1);
                        }
                        $traits[] = self::fqnOf($file, trim($name, '\\'));
                        continue;
                    }
                    if ($tokens[$nameI] === ',') {
                        $nameI = self::nextIndex($tokens, $nameI + 1);
                        continue;
                    }
                    break;
                }
                continue;
            }

            if ($tok[0] === T_FUNCTION) {
                $nameI = self::nextIndex($tokens, $j + 1);
                $isAnonymous = $nameI === null || $tokens[$nameI][0] !== T_STRING;
                if ($isAnonymous) {
                    continue; // 闭包：属性规则看不见它，方法体也不属任何名字
                }
                $name = strtolower($tokens[$nameI][1]);
                // ★ 方法名的下一个有效 token 是参数列表的 `(`，不是方法体的 `{`
                //   （中间还夹着返回类型）⇒ 必须先匹配括号，再往后找 `{`。
                $parenI = self::nextIndex($tokens, $nameI + 1);
                $afterParen = $parenI !== null && $tokens[$parenI] === '('
                    ? self::matchBracket($tokens, $parenI)
                    : null;
                // ★ `)` 之后夹着返回类型（`: float` / `: static` / `: ?Foo`）⇒ 要把
                //   `:` 与类型 token 一起跳过，直到 `{`（有体）或 `;`（抽象/接口方法）。
                $braceI = null;
                if ($afterParen !== null) {
                    for ($k = $afterParen + 1, $n = count($tokens); $k < $n; $k++) {
                        $t = $tokens[$k];
                        if (is_array($t)) {
                            if ($t[0] === T_WHITESPACE || $t[0] === T_COMMENT) {
                                continue;
                            }
                            if (in_array($t[0], self::TYPE_TOKENS, true)) {
                                continue; // 返回类型的名字部分
                            }
                            break; // 不是声明的一部分 ⇒ 停
                        }
                        if ($t === '{' || $t === ';') {
                            $braceI = $k;
                            break;
                        }
                        if ($t === ':' || $t === '?' || $t === '|' || $t === '&') {
                            continue; // 返回类型的标点部分
                        }
                        break;
                    }
                }
                if ($braceI !== null && $tokens[$braceI] === '{') {
                    $end = self::matchBracket($tokens, $braceI);
                    if ($end !== null) {
                        $methods[$name] = [
                            'start' => $braceI,
                            'end' => $end,
                            'line' => $tok[2],
                        ];
                        $j = $end;
                    }
                }
                if ($name === '__construct' && $parenI !== null && $afterParen !== null) {
                    $promoted += self::readPromoted($file, $parenI, $afterParen);
                    $ctorParams = self::readParamNames($tokens, $parenI, $afterParen);
                }
                continue;
            }

            // 类常量（`public const X = …` / `const X = …`）：只记声明名，
            // 表达式整体略过到 `;`。`stale-capability-claim` 的 const 探针靠这张表
            // 判"能力已补"。★ `public const` 会先命中下面的 visibility 分支
            // （readProperty 撞 T_CONST 直接返回 null、不推进 j），循环下一拍才到这里
            // ⇒ 带不带可见性都收得到。★ 一条声明写多个常量（`const A=1,B=2;`）
            // 只记第一个：漏报可接受，本仓 DisplayList 的 op 常量都是一行一个。
            if ($tok[0] === T_CONST) {
                $nameI = self::nextIndex($tokens, $j + 1);
                if ($nameI !== null && is_array($tokens[$nameI]) && $tokens[$nameI][0] === T_STRING) {
                    $constants[] = $tokens[$nameI][1];
                }
                for ($k = $nameI ?? $j; $k < $close; $k++) {
                    if ($tokens[$k] === ';') {
                        $j = $k;
                        break;
                    }
                }
                continue;
            }

            if ($tok[0] === T_PUBLIC || $tok[0] === T_PROTECTED || $tok[0] === T_PRIVATE) {
                $parsed = self::readProperty($file, $j, $close);
                if ($parsed !== null) {
                    [$propName, $type, $after] = $parsed;
                    if ($propName !== '' && $type !== '') {
                        $properties[$propName] = $type;
                    }
                    $j = $after;
                }
            }
        }

        return ['properties' => $properties, 'promoted' => $promoted, 'ctorParams' => $ctorParams, 'traits' => $traits, 'methods' => $methods, 'constants' => $constants];
    }

    /**
     * 把名字解析成 FQN。
     *
     * `SourceFile::resolveName()` 在 `use X;`（**同命名空间**导入）时返回短名 `X` ——
     * `uses` 表记的是"别名 => 原始写法"，不是 FQN。这里补上当前命名空间，
     * 否则调用方拿到的 `JobArgs` 与 `Drift\App\JobArgs` 对不上（静默判否）。
     */
    private static function fqnOf(SourceFile $file, string $name): string
    {
        $resolved = $file->resolveName($name);

        return str_contains($resolved, '\\')
            ? $resolved
            : ltrim($file->namespace() . '\\' . $resolved, '\\');
    }

    /**
     * 构造器的**全部**参数名（保序、原大小写）。
     *
     * 与 {@see self::readPromoted()} 的分工：那个答"哪些参数是属性"（小写键、带类型），
     * 这个答"参数表长什么样"（有序名单）—— `JobArgs::FIELDS` 要对的是后者。
     *
     * @param int $open 参数表 `(` 的下标
     * @param int $close 参数表 `)` 的下标
     * @return list<string>
     */
    private static function readParamNames(array $tokens, int $open, int $close): array
    {
        $out = [];
        foreach (self::paramSegments($tokens, $open, $close) as $seg) {
            foreach ($seg as $i) {
                if (is_array($tokens[$i]) && $tokens[$i][0] === T_VARIABLE) {
                    $out[] = ltrim($tokens[$i][1], '$');
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * 构造器提升参数（`__construct(private Cell $x)`）—— 它们是属性，只是声明位置在参数表。
     *
     * 边界：只认带可见性（或 `readonly`）的参数；普通参数不是属性。
     * 参数上的 attribute（`#[Foo]`）不处理 —— 本仓未用，且不影响类型解析的结论。
     *
     * @param int $open 参数表 `(` 的下标
     * @param int $close 参数表 `)` 的下标
     * @return array<string, string> 小写名 => 类型 FQN（无类型 ⇒ 不入表）
     */
    private static function readPromoted(SourceFile $file, int $open, int $close): array
    {
        $tokens = $file->tokens();
        $out = [];

        foreach (self::paramSegments($tokens, $open, $close) as $seg) {
            $varI = null;
            foreach ($seg as $i) {
                if (is_array($tokens[$i]) && $tokens[$i][0] === T_VARIABLE) {
                    $varI = $i;
                    break;
                }
            }
            if ($varI === null) {
                continue;
            }

            $promoted = false;
            for ($k = self::nextIndex($tokens, $seg[0]); $k !== null && $k < $varI; $k = self::nextIndex($tokens, $k + 1)) {
                $t = $tokens[$k];
                if (is_array($t) && in_array($t[0], [T_PUBLIC, T_PROTECTED, T_PRIVATE, T_READONLY], true)) {
                    $promoted = true;
                    break;
                }
            }
            if (!$promoted) {
                continue;
            }

            $type = self::readTypeBefore($file, $seg[0], $varI);
            if ($type !== '') {
                $out[strtolower(ltrim($tokens[$varI][1], '$'))] = $type;
            }
        }

        return $out;
    }

    /**
     * 参数表按顶层逗号切段 —— 默认值里的数组 / 调用会把逗号埋进嵌套括号。
     *
     * @param list<mixed> $tokens
     * @return list<list<int>> 每段的 token 下标
     */
    private static function paramSegments(array $tokens, int $open, int $close): array
    {
        $segments = [];
        $cur = [];
        $depth = 0;

        for ($i = $open + 1; $i < $close; $i++) {
            $tok = $tokens[$i];
            if (!is_array($tok)) {
                if ($tok === '(' || $tok === '[' || $tok === '{') {
                    $depth++;
                } elseif ($tok === ')' || $tok === ']' || $tok === '}') {
                    $depth--;
                } elseif ($tok === ',' && $depth === 0) {
                    $segments[] = $cur;
                    $cur = [];
                    continue;
                }
            }
            $cur[] = $i;
        }
        if ($cur !== []) {
            $segments[] = $cur;
        }

        return $segments;
    }

    /**
     * 读一条属性声明：可见性… 类型 $name。
     *
     * @param list<mixed> $tokens
     * @return null|array{0: string, 1: string, 2: int} [小写属性名, 类型 FQN, 声明末尾下标]
     */
    private static function readProperty(SourceFile $file, int $visibility, int $classEnd): ?array
    {
        $tokens = $file->tokens();
        $classEnd = self::nextIndex($tokens, $classEnd + 1) ?? $classEnd;
        $i = self::nextIndex($tokens, $visibility + 1);
        if ($i === null) {
            return null;
        }

        // static / readonly 修饰
        while ($i !== null && in_array($tokens[$i][0], [T_STATIC, T_READONLY], true)) {
            $i = self::nextIndex($tokens, $i + 1);
        }

        // ★ 从修饰符之后一路走到 `$name`——中间夹着的是**类型**（`private Cell $x`）。
        //   原稿在这里直接判断 T_VARIABLE，于是每条属性都被当成"无类型声明"丢掉。
        while ($i !== null && $i < $classEnd) {
            $tok = $tokens[$i];
            if (is_array($tok)) {
                if ($tok[0] === T_VARIABLE) {
                    break;
                }
                // 撞上这些 ⇒ 这不是属性声明（是方法 / 常量 / 静态访问）
                if (in_array($tok[0], [T_FUNCTION, T_CONST, T_DOUBLE_COLON], true)) {
                    return null;
                }
                if (!in_array($tok[0], self::TYPE_TOKENS, true)) {
                    return null;
                }
                $i = self::nextIndex($tokens, $i + 1);
                continue;
            }
            if ($tok === '?') { // 可空标记
                $i = self::nextIndex($tokens, $i + 1);
                continue;
            }

            return null;
        }

        if ($i === null || $i >= $classEnd || !is_array($tokens[$i]) || $tokens[$i][0] !== T_VARIABLE) {
            return null; // 无类型声明 ⇒ 本类规则无从判断，跳过
        }

        $propName = strtolower(ltrim($tokens[$i][1], '$'));
        $type = self::readTypeBefore($file, $visibility + 1, $i);

        return [$propName, $type, $i];
    }

    /**
     * 读 `visibility` 与 `$name` 之间的类型，解析成 FQN。
     *
     * @param list<mixed> $tokens
     */
    private static function readTypeBefore(SourceFile $file, int $from, int $before): string
    {
        $tokens = $file->tokens();
        $text = '';
        for ($i = self::nextIndex($tokens, $from); $i !== null && $i < $before; $i = self::nextIndex($tokens, $i + 1)) {
            $tok = $tokens[$i];
            // ★ 单字符 token（`?`）不是数组：`$tok[0]` 是字符本身，`$tok[1]` 不存在
            if (is_array($tok)) {
                // `...`（变长参数）不是类型的一部分，属性声明里不会出现
                if (in_array($tok[0], [T_STATIC, T_READONLY, T_PUBLIC, T_PROTECTED, T_PRIVATE, T_ELLIPSIS], true)) {
                    continue;
                }
                $text .= $tok[1];
                continue;
            }
            // `&`（引用参数）：同上，只可能来自参数表；交集类型拼起来本来就解析不了
            if ($tok === '&') {
                continue;
            }
            $text .= $tok;
        }
        $text = trim(str_replace(' ', '', $text));
        if ($text === '') {
            return '';
        }

        // `?T`：规则只关心"指向哪个类型"，可空性不是它们判据的一部分
        $bare = ltrim($text, '?');
        // ★ 内建类型不是命名空间里的类：`Apprray` 这种形态谁都匹配不上
        if (isset(self::BUILTIN_TYPES[strtolower($bare)])) {
            return strtolower($bare);
        }

        return $file->resolveName($bare);
    }

    /**
     * 区间内 `$this->name` / `$this?->name` 的读点集合（名字保留原文大小写）。
     *
     * ★ `$this->m()` 也记 `m` —— 读点表不区分"属性还是方法"，调用方按自己的
     *   声明面过滤。`$this->a->b` 只记 `a`：`b` 是另一个对象的事。
     *
     * @return array<string, true>
     */
    public static function thisReads(SourceFile $file, int $from, int $to): array
    {
        $tokens = $file->tokens();
        $reads = [];
        $end = min($to, count($tokens));

        for ($i = $from; $i < $end; $i++) {
            $tok = $tokens[$i];
            if (!is_array($tok) || $tok[0] !== T_VARIABLE || $tok[1] !== '$this') {
                continue;
            }
            $op = self::nextIndex($tokens, $i + 1);
            if ($op === null || !is_array($tokens[$op])) {
                continue;
            }
            if (!in_array($tokens[$op][0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)) {
                continue;
            }
            $name = self::nextIndex($tokens, $op + 1);
            if ($name !== null && is_array($tokens[$name]) && $tokens[$name][0] === T_STRING) {
                $reads[$tokens[$name][1]] = true;
            }
        }

        return $reads;
    }

    /**
     * 类体自有的属性与方法可见性（构造函数提升属性也算属性）。
     *
     * ★ 静态属性与常量不算：它们不参与"声明了就必须被读"。
     * ★ 修饰语顺序任意（`public static function` / `abstract public function`），
     *   所以只按"向后撞到什么"定归属，不按位置数令牌。
     *
     * @param array<string, mixed> $class `classes()` 的元素
     * @return array{properties: array<string, array{visibility: string, line: int}>, methods: array<string, string>}
     */
    public static function memberVisibility(SourceFile $file, array $class): array
    {
        $tokens = $file->tokens();
        $properties = [];
        $methods = [];
        $end = min((int) $class['bodyEnd'], count($tokens) - 1);

        for ($i = (int) $class['bodyStart']; $i < $end; $i++) {
            $tok = $tokens[$i];
            if (!is_array($tok)) {
                continue;
            }
            $vis = match ($tok[0]) {
                T_PRIVATE => 'private',
                T_PROTECTED => 'protected',
                T_PUBLIC, T_READONLY => 'public',
                default => null,
            };
            if ($vis === null) {
                continue;
            }

            $static = false;
            for ($j = $i + 1; $j < min($i + 16, $end); $j++) {
                $next = $tokens[$j];
                if (!is_array($next)) {
                    if ($next === ';' || $next === '{') {
                        break;
                    }
                    continue;
                }
                if ($next[0] === T_STATIC) {
                    $static = true;
                    continue;
                }
                if ($next[0] === T_CONST) {
                    break;
                }
                if ($next[0] === T_VARIABLE) {
                    if (!$static) {
                        $properties[ltrim($next[1], '$')] = ['visibility' => $vis, 'line' => $next[2]];
                    }
                    break;
                }
                if ($next[0] === T_FUNCTION) {
                    $nameI = self::nextIndex($tokens, $j + 1);
                    if ($nameI !== null && is_array($tokens[$nameI]) && $tokens[$nameI][0] === T_STRING) {
                        $methods[strtolower($tokens[$nameI][1])] = $vis;
                    }
                    break;
                }
            }
        }

        return ['properties' => $properties, 'methods' => $methods];
    }

    /**
     * 类体自有的 `use A, B;` 特征名（`use` 子句里的短名）。
     *
     * ★ 闭包捕获列表也带 T_USE，紧跟 `(` 的排除掉；命名空间 use 在类体之外。
     *
     * @param array<string, mixed> $class `classes()` 的元素
     * @return list<string>
     */
    public static function traitUses(SourceFile $file, array $class): array
    {
        $tokens = $file->tokens();
        $names = [];
        $end = min((int) $class['bodyEnd'], count($tokens) - 1);

        for ($i = (int) $class['bodyStart']; $i < $end; $i++) {
            $tok = $tokens[$i];
            if (!is_array($tok) || $tok[0] !== T_USE) {
                continue;
            }
            $first = self::nextIndex($tokens, $i + 1);
            if ($first === null || $tokens[$first] === '(') {
                continue;
            }
            for ($j = $first; $j < $end; $j++) {
                $next = $tokens[$j];
                if (is_array($next)) {
                    if ($next[0] === T_STRING) {
                        $names[] = $next[1];
                    } elseif ($next[0] === T_NAME_QUALIFIED || $next[0] === T_NAME_FULLY_QUALIFIED) {
                        $parts = explode('\\', ltrim($next[1], '\\'));
                        $names[] = end($parts);
                    }
                    continue;
                }
                if ($next === ';' || $next === '{') {
                    break;
                }
            }
        }

        return $names;
    }
}
