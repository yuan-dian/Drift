<?php
declare(strict_types=1);

namespace Drift\Dev\Lint;

/**
 * 文档符号反向审计：现行文档反引号里的 `Type::member` 必须能在仓库源码里找到。
 *
 * ★ 为什么不用 ApiSurface：那只有 `@api` 面；概念页与指南大量引用内部类。
 * ★ 为什么不用反射：文档引用的类未必可 autoload（devtools / 工具夹具），加载还有执行副作用。
 * ★ 范围：只审现行文档；`docs/decisions/` 是历史快照，不按现状校验。类不在仓库内按外部符号跳过。
 * ★ 豁免：同一行写 `<!-- doccheck:allow-missing: 理由 -->`（理由必填）。
 */
final class DocSymbols
{
    private const array ROOTS = ['src', 'devtools', 'tools', 'testing', 'dev'];

    private const array SKIP = ['/fixtures/', '/Fixture/', '/build/', '/_build/', '/vendor/', '/node_modules/', '/.git/'];

    private const string ALLOW_PATTERN = '/<!--\s*doccheck:allow-missing(?::\s*(.*?))?\s*-->/u';

    /**
     * 扫描仓库内全部类型成员。
     *
     * @return array{types: array<string, array<string, mixed>>, byShort: array<string, list<string>>, files: int}
     */
    public static function index(string $root): array
    {
        $types = [];
        $byShort = [];
        $files = 0;
        foreach (self::files($root) as $file) {
            foreach (self::parseSource((string) \file_get_contents($file)) as $fqcn => $info) {
                $types[$fqcn] = $info;
                $byShort[self::short($fqcn)][] = $fqcn;
            }
            $files++;
        }

        return ['types' => $types, 'byShort' => $byShort, 'files' => $files];
    }

    /**
     * 抽取 Markdown 里反引号中的 `Type::member` 引用。
     *
     * @return list<array{class: string, member: string, paren: bool, dollar: bool, line: int, raw: string}>
     */
    public static function references(string $md): array
    {
        $out = [];
        foreach (\explode("\n", $md) as $i => $line) {
            if (\preg_match_all('/`([^`\n]+)`/u', $line, $codes) === 0) {
                continue;
            }
            foreach ($codes[1] as $code) {
                if (\preg_match_all(
                    '/(?<![A-Za-z0-9_\\\\$])\\\\?([A-Z][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*)::(\\$?)([A-Za-z_][A-Za-z0-9_]*)(\\()?/u',
                    $code,
                    $ms,
                    \PREG_SET_ORDER,
                ) === 0) {
                    continue;
                }
                foreach ($ms as $m) {
                    if ($m[3] === 'class') {
                        continue;
                    }
                    $out[] = [
                        'class' => $m[1],
                        'member' => $m[3],
                        'dollar' => $m[2] === '$',
                        'paren' => ($m[4] ?? '') === '(',
                        'line' => $i + 1,
                        'raw' => $m[1] . '::' . $m[2] . $m[3] . (($m[4] ?? '') === '(' ? '()' : ''),
                    ];
                }
            }
        }

        return $out;
    }

    /**
     * @param array{types: array<string, array<string, mixed>>, byShort: array<string, list<string>>} $index
     * @return array{errors: list<string>, references: int}
     */
    public static function check(string $md, array $index): array
    {
        $errors = [];
        $exempt = [];
        foreach (\explode("\n", $md) as $i => $line) {
            if (\preg_match(self::ALLOW_PATTERN, $line, $m) === 1) {
                $exempt[$i + 1] = true;
                if (\trim($m[1] ?? '') === '') {
                    $errors[] = ($i + 1) . ': doccheck:allow-missing 缺理由';
                }
            }
        }

        $refs = self::references($md);
        foreach ($refs as $ref) {
            if (isset($exempt[$ref['line']])) {
                continue;
            }
            $cands = $index['byShort'][self::short($ref['class'])] ?? null;
            if ($cands === null) {
                continue;
            }
            $kind = $ref['dollar'] ? 'prop' : ($ref['paren'] ? 'method' : 'any');
            $found = false;
            foreach ($cands as $fqcn) {
                $seen = [];
                if (self::hasMember($index['types'], $index['byShort'], $fqcn, $ref['member'], $kind, $seen)) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $errors[] = \sprintf(
                    '%d: `%s` 在仓库源码里找不到（%s 有定义，无此成员）',
                    $ref['line'],
                    $ref['raw'],
                    self::short($ref['class']),
                );
            }
        }

        return ['errors' => $errors, 'references' => \count($refs)];
    }

    /**
     * 解析器自测：覆盖本仓会用到的声明形态。
     *
     * @throws \RuntimeException
     */
    public static function selftest(): void
    {
        $src = <<<'PHP'
<?php
namespace Demo;
use Other\Thing;

interface Contract { public function contractMethod(): void; }
trait Helps { public function traitMethod(): void; protected float $traitProp = 1.0; }
abstract class Base { public function parentMethod(): void {} public function overridden(): void {} }
enum Color: string {
    case Red = 'r';
    case Blue = 'b';
    public const string PREFIX = 'c';
    public function label(): string { return $this->value; }
}
final class Sample extends Base implements Contract {
    use Helps;
    public const int LIMIT = 3;
    private string $plainProp = 'x';
    public function __construct(public int $promoted = 0, protected ?string $other = null) {
        $inner = function (): int { return 1; };
        $inner();
    }
    public function contractMethod(): void {}
    public function doIt(): void {
        $anon = new class { public function anonOnly(): void {} };
        $anon->anonOnly();
    }
}
PHP;

        $types = [];
        $byShort = [];
        foreach (self::parseSource($src) as $fqcn => $info) {
            $types[$fqcn] = $info;
            $byShort[self::short($fqcn)][] = $fqcn;
        }
        $index = ['types' => $types, 'byShort' => $byShort];

        $md = <<<'MD'
`Sample::doIt()` `Sample::contractMethod()` `Sample::parentMethod()` `Sample::traitMethod()`
`Sample::promoted` `Sample::other` `Sample::plainProp` `Sample::traitProp` `Sample::LIMIT` `Sample::traitMethod()`
`Sample::class` `Contract::contractMethod()` `Color::Red` `Color::PREFIX` `Color::label()`
`Base::overridden()` `ReflectionClass::getFileName()` `Missing::thing()` `Sample::$promoted`
MD;
        $clean = self::check($md, $index);
        self::assertSame([], $clean['errors'], '自测文档应无报错：' . \implode(' | ', $clean['errors']));

        $bad = self::check("`Sample::nope()`\n`Sample::nope()` <!-- doccheck:allow-missing: 反例 -->\n`Sample::x()` <!-- doccheck:allow-missing -->\n", $index);
        self::assertSame(2, \count($bad['errors']), '缺失与缺理由标记应各报一条：' . \implode(' | ', $bad['errors']));
        $joined = \implode(' | ', $bad['errors']);
        if (!\str_contains($joined, 'nope')) {
            throw new \RuntimeException('自测失败：缺失成员未报');
        }
        if (!\str_contains($joined, '缺理由')) {
            throw new \RuntimeException('自测失败：豁免缺理由未报');
        }
        if (\str_contains(\implode('|', $clean['errors']), 'anonOnly')) {
            throw new \RuntimeException('自测失败：匿名类成员泄漏');
        }
    }

    /** @return list<string> */
    private static function files(string $root): array
    {
        $files = [];
        $roots = [];
        foreach (self::ROOTS as $rel) {
            $dir = $root . '/' . $rel;
            if (\is_dir($dir)) {
                $roots[] = $dir;
            }
        }
        foreach (\glob($root . '/examples/*/src') ?: [] as $dir) {
            $roots[] = $dir;
        }
        foreach ($roots as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if (!$f->isFile() || !\str_ends_with($f->getFilename(), '.php')) {
                    continue;
                }
                $path = \str_replace('\\', '/', $f->getPathname());
                foreach (self::SKIP as $skip) {
                    if (\str_contains($path, $skip)) {
                        continue 2;
                    }
                }
                $files[] = $path;
            }
        }
        \sort($files);

        return $files;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function parseSource(string $src): array
    {
        $tokens = \token_get_all($src);
        $n = \count($tokens);
        $out = [];
        $ns = '';
        $depth = 0;
        $typeDepth = -1;
        $current = null;
        $pending = null;
        $names = [];
        $collecting = false;
        $paren = 0;
        $paramVisible = false;
        $inConst = false;
        $prev = null;

        for ($i = 0; $i < $n; $i++) {
            $tok = $tokens[$i];
            $id = \is_array($tok) ? $tok[0] : null;
            $text = \is_array($tok) ? $tok[1] : $tok;

            if ($id === \T_WHITESPACE || $id === \T_COMMENT || $id === \T_DOC_COMMENT) {
                continue;
            }

            if ($text === '{') {
                $depth++;
                if ($pending !== null) {
                    $pending['parents'] = $names;
                    $out[$pending['fqcn']] = $pending;
                    $current = $pending['fqcn'];
                    $typeDepth = $depth;
                    $pending = null;
                    $names = [];
                }
                $collecting = false;
            } elseif ($text === '}') {
                if ($typeDepth === $depth) {
                    $current = null;
                    $typeDepth = -1;
                }
                $depth--;
            } elseif ($text === '(') {
                $paren++;
            } elseif ($text === ')') {
                $paren = \max(0, $paren - 1);
                $paramVisible = false;
            } elseif ($text === ',') {
                if ($paramVisible) {
                    $paramVisible = false;
                }
            } elseif ($text === ';') {
                if ($inConst) {
                    $inConst = false;
                }
                $collecting = false;
            } elseif ($id === \T_NAMESPACE) {
                $j = self::nextSig($tokens, $i + 1);
                if ($j !== null && self::isName($tokens[$j])) {
                    $ns = \is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];
                }
            } elseif ($id === \T_CLASS || $id === \T_INTERFACE || $id === \T_TRAIT || $id === \T_ENUM) {
                if ($id === \T_CLASS && $prev === \T_DOUBLE_COLON) {
                    // `Foo::class`
                } else {
                    $j = self::nextSig($tokens, $i + 1);
                    if ($j !== null && self::isName($tokens[$j]) && $j > $i) {
                        $name = \is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];
                        $pending = [
                            'fqcn' => ($ns === '' ? '' : $ns . '\\') . $name,
                            'kind' => match ($id) {
                                \T_INTERFACE => 'interface',
                                \T_TRAIT => 'trait',
                                \T_ENUM => 'enum',
                                default => 'class',
                            },
                            'methods' => [],
                            'props' => [],
                            'consts' => [],
                            'cases' => [],
                            'parents' => [],
                        ];
                        $names = [];
                        $collecting = false;
                        $i = $j;
                    }
                }
            } elseif ($id === \T_EXTENDS || $id === \T_IMPLEMENTS) {
                if ($pending !== null) {
                    $collecting = true;
                }
            } elseif ($id === \T_USE) {
                if ($current !== null && $depth === $typeDepth && $paren === 0) {
                    $collecting = true;
                }
            } elseif ($id === \T_FUNCTION) {
                if ($current !== null && $depth === $typeDepth && $paren === 0) {
                    $j = self::nextSig($tokens, $i + 1);
                    if ($j !== null && ($tokens[$j] === '&' || (\is_array($tokens[$j]) && \in_array($tokens[$j][0], [\T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG, \T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG], true)))) {
                        $j = self::nextSig($tokens, $j + 1);
                    }
                    if ($j !== null && \is_array($tokens[$j]) && $tokens[$j][0] === \T_STRING) {
                        $out[$current]['methods'][\strtolower($tokens[$j][1])] = true;
                    }
                }
            } elseif ($id === \T_CONST) {
                if ($current !== null && $depth === $typeDepth && $paren === 0) {
                    $inConst = true;
                }
            } elseif ($id === \T_CASE) {
                if ($current !== null && $depth === $typeDepth && $paren === 0 && ($out[$current]['kind'] ?? '') === 'enum') {
                    $j = self::nextSig($tokens, $i + 1);
                    if ($j !== null && \is_array($tokens[$j]) && $tokens[$j][0] === \T_STRING) {
                        $out[$current]['cases'][$tokens[$j][1]] = true;
                    }
                }
            } elseif ($id === \T_PUBLIC || $id === \T_PROTECTED || $id === \T_PRIVATE || $id === \T_READONLY) {
                if ($current !== null && $depth === $typeDepth && $paren > 0) {
                    $paramVisible = true;
                }
            } elseif ($id === \T_VARIABLE) {
                if ($current !== null && $depth === $typeDepth && ($paren === 0 || $paramVisible)) {
                    $name = \substr($text, 1);
                    $out[$current]['props'][$name] = true;
                }
            } elseif ($id === \T_DOUBLE_COLON) {
                // 仅用于 `::class` 排除
            } elseif (self::isName($tok)) {
                $name = $text;
                if ($collecting) {
                    if ($pending !== null) {
                        $names[] = $name;
                    } elseif ($current !== null && $depth === $typeDepth) {
                        $out[$current]['parents'][] = $name;
                    }
                } elseif ($inConst && $current !== null && $depth === $typeDepth) {
                    $j = self::nextSig($tokens, $i + 1);
                    if ($j !== null && $tokens[$j] === '=') {
                        $out[$current]['consts'][$name] = true;
                    }
                }
            }

            $prev = $id ?? $text;
        }

        return $out;
    }

    /** @param array<string, mixed> $types @param array<string, list<string>> $byShort @param array<string, true> $seen */
    private static function hasMember(array $types, array $byShort, string $fqcn, string $member, string $kind, array &$seen): bool
    {
        if (isset($seen[$fqcn])) {
            return false;
        }
        $seen[$fqcn] = true;
        if (!isset($types[$fqcn])) {
            return false;
        }
        $info = $types[$fqcn];
        $hit = match ($kind) {
            'method' => isset($info['methods'][\strtolower($member)]),
            'prop' => isset($info['props'][$member]),
            default => isset($info['methods'][\strtolower($member)])
                || isset($info['props'][$member])
                || isset($info['consts'][$member])
                || isset($info['cases'][$member]),
        };
        if ($hit) {
            return true;
        }
        foreach ($info['parents'] as $parent) {
            foreach ($byShort[self::short($parent)] ?? [] as $cand) {
                if (self::hasMember($types, $byShort, $cand, $member, $kind, $seen)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function nextSig(array $tokens, int $from): ?int
    {
        $n = \count($tokens);
        for ($j = $from; $j < $n; $j++) {
            $t = $tokens[$j];
            if (\is_array($t) && ($t[0] === \T_WHITESPACE || $t[0] === \T_COMMENT || $t[0] === \T_DOC_COMMENT)) {
                continue;
            }

            return $j;
        }

        return null;
    }

    private static function isName(mixed $tok): bool
    {
        return \is_array($tok) && \in_array($tok[0], [\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED, \T_NAME_RELATIVE], true);
    }

    private static function short(string $name): string
    {
        $pos = \strrpos($name, '\\');

        return $pos === false ? $name : \substr($name, $pos + 1);
    }

    private static function assertSame(mixed $expected, mixed $actual, string $msg): void
    {
        if ($expected !== $actual) {
            throw new \RuntimeException('DocSymbols selftest: ' . $msg);
        }
    }
}
