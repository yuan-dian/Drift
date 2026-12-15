<?php
declare(strict_types=1);

namespace Drift\Dev\Lint;

/**
 * `@api` 面清单（ARCH-REVIEW-2026-10-24 §5.2 U1）。
 *
 * 332 个 `@api` + 253 个 `@internal` 之前只能 `grep -rc` 粗数 —— 且 grep 口径
 * **把描述性提及当标注**（实测：@internal 真标注 107，字样 253 ⇒ 146 处是
 * "它本身是 `@internal` 的实现细节"这类行内文字）。本类把"应用开发者能用
 * 什么"变成可打印清单（`php tools/lint.php --api`），按层分组，当文档用。
 *
 * ★ 为什么不是 Rule：Rule 契约是 `run(): list<Diagnostic>`（该响会响）。
 *   api-surface 不报错只列清单 —— 硬塞进 Rule 会为一种形态污染接口。
 *   与 docref 同构：独立实现，挂在 lint.php 的 mode 上。
 * ★ 为什么行扫描而不用 token 流：本仓 docblock 与声明**紧邻**是铁律
 *   （实测无 attribute 间隔），行扫描足够且可读；代价是遇到未识别的
 *   声明形态必须记 `unmatched` 并由 selftest 断言为 0（漏形态 = 静默少算）。
 */
final class ApiSurface
{
    /** 扫描范围与排除：夹具 / 构建产物 / 归档 / 依赖都不是 API 面 */
    private const EXCLUDE = ['/fixtures/', '/build/', '/_build/', '/.git/', '/vendor/', '/node_modules/'];

    /** 承载成员的类型声明（interface 的方法签名也带 @api） */
    private const TYPE_KINDS = ['class', 'interface', 'trait', 'enum'];

    /**
     * 解析单个源文件。
     *
     * @return array{entries: list<array<string, string|int>>, mentions: int, unmatched: int}
     *   entries 每项：file/line/layer/symbol/kind/visibility
     */
    public static function parseSource(string $src, string $rel): array
    {
        $entries = [];
        $mentions = 0;
        $unmatched = 0;
        $layer = self::layerOf($rel);
        $currentClass = null;
        $currentClassApi = false;
        $currentTypeKind = null;
        $currentTypeAbstract = false;
        $claimedLine = -1;   // attach 已归属的声明行号（避免主循环重复记成员）

        $lines = explode("\n", $src);
        $docBuf = null;   // 待归属的 docblock 行
        $docLine = 0;

        foreach ($lines as $i => $line) {
            $lineno = $i + 1;

            if ($docBuf !== null) {
                $docBuf[] = $line;
                if (preg_match('#\*/#', $line) !== 1) {
                    continue;
                }
                $mentions += self::mentionsOf($docBuf);
                [$newEntries, $newUnmatched, $claimedLine] = self::attach($docBuf, $lines, $i, $rel, $layer, $docLine, $currentClass, $currentClassApi, $currentTypeKind, $currentTypeAbstract);
                $entries = [...$entries, ...$newEntries];
                $unmatched += $newUnmatched;
                $docBuf = null;
                continue;
            }

            $trim = trim($line);

            // 单行 docblock：`/** @internal 夹具… */` / `/** @api */`
            // （与多行同走 attach：本行即闭合，从下一行开始找声明）
            if (str_starts_with($trim, '/**') && preg_match('#\*/#', substr($trim, 3)) === 1) {
                $docBuf = [$line];
                $docLine = $lineno;
                $mentions += self::mentionsOf($docBuf);
                [$newEntries, $newUnmatched, $claimedLine] = self::attach($docBuf, $lines, $i, $rel, $layer, $docLine, $currentClass, $currentClassApi, $currentTypeKind, $currentTypeAbstract);
                $entries = [...$entries, ...$newEntries];
                $unmatched += $newUnmatched;
                $docBuf = null;
                continue;
            }

            if (str_starts_with($trim, '/**')) {
                $docBuf = [$line];
                $docLine = $lineno;
                continue;
            }

            // 无 docblock 也要跟踪当前类（方法的 owner 靠它）；顺带补上"类级 @api
            // 覆盖公开工厂"这条 —— 工厂多半没有自己的 docblock，走不到 attach。
            // ★ `$lineno === $claimedLine` 的行 attach 已经处理过，这里再判会把它刚
            //   定下的 `$currentClassApi` 冲成 false（类声明行会被走两遍）。
            $decl = self::parseDeclaration($trim, $currentClass);
            if ($decl !== null && $lineno !== $claimedLine) {
                if (\in_array($decl['kind'], self::TYPE_KINDS, true)) {
                    $currentClass = $decl['symbol'];
                    $currentClassApi = false;
                    $currentTypeKind = $decl['kind'];
                    $currentTypeAbstract = ($decl['abstract'] ?? false) === true;
                } elseif ($currentClassApi && $decl['kind'] === 'method') {
                    $entry = self::contractEntry($lines, $i, $rel, $layer, $lineno, $currentClass, $currentTypeKind, $currentTypeAbstract);
                    if ($entry !== null) {
                        $entries[] = $entry;
                    }
                }
            }
        }

        return ['entries' => $entries, 'mentions' => $mentions, 'unmatched' => $unmatched];
    }

    /** @return array{api: list<array<string, string|int>>, internal: list<array<string, string|int>>, mentions: int, unmatched: int, files: int} */
    public static function scan(string $root): array
    {
        $api = [];
        $internal = [];
        $mentions = 0;
        $unmatched = 0;
        $files = 0;

        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root . '/src', \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $f) {
            if (!$f->isFile() || strtolower($f->getExtension()) !== 'php') {
                continue;
            }
            $rel = substr(str_replace('\\', '/', $f->getPathname()), \strlen($root) + 1);
            $excluded = false;
            foreach (self::EXCLUDE as $needle) {
                if (str_contains('/' . $rel, $needle)) {
                    $excluded = true;
                    break;
                }
            }
            if ($excluded) {
                continue;
            }
            ++$files;
            $r = self::parseSource((string) file_get_contents($f->getPathname()), $rel);
            $mentions += $r['mentions'];
            $unmatched += $r['unmatched'];
            foreach ($r['entries'] as $e) {
                if ($e['visibility'] === 'api') {
                    $api[] = $e;
                } else {
                    $internal[] = $e;
                }
            }
        }

        return ['api' => $api, 'internal' => $internal, 'mentions' => $mentions, 'unmatched' => $unmatched, 'files' => $files];
    }

    /** markdown 清单（当文档用：可直接贴进 docs/） */
    public static function render(array $r): string
    {
        $out = "# Drift API 面清单（@api / @internal）\n\n";
        $out .= "> 由 `php tools/lint.php --api` 自动生成，勿手改（当前无自动闸门，靠人工审查）。\n";
        $out .= "> 口径：docblock **独立标注行**（` * @api` 或单行 `/** @api … */`）；\n";
        $out .= "> 行内描述性提及（如「它本身是 @internal 的实现细节」这类文字）不计入。\n";
        $out .= "> ★ **不含行号**（2026-11-03）：行号每加一行代码就漂 —— 留着它等于给一个\n";
        $out .= "> 100% 会过期的跳转目标。找行号用编辑器搜符号名。\n\n";

        // 总览：按层
        $layers = [];
        foreach ([...$r['api'], ...$r['internal']] as $e) {
            $l = (string) $e['layer'];
            if (!isset($layers[$l])) {
                $layers[$l] = ['api' => 0, 'internal' => 0];
            }
            ++$layers[$l][$e['visibility'] === 'api' ? 'api' : 'internal'];
        }
        ksort($layers);

        $out .= "## 总览\n\n";
        $out .= "| 层 | @api | @internal |\n|---|---|---|\n";
        foreach ($layers as $l => $c) {
            $out .= "| {$l} | {$c['api']} | {$c['internal']} |\n";
        }
        $out .= '| **合计** | **' . \count($r['api']) . '** | **' . \count($r['internal']) . "** |\n\n";
        $out .= "覆盖 {$r['files']} 个文件 · 描述性提及 {$r['mentions']} 处（grep 口径的污染源，不计入）";
        if ($r['unmatched'] > 0) {
            $out .= " · ⚠️ {$r['unmatched']} 处 docblock 标注未能归属到声明（解析器漏形态，须修）";
        }
        $out .= "\n\n";

        foreach (array_keys($layers) as $l) {
            $out .= "## {$l} 层\n\n";
            foreach (['api' => '@api（应用可读面）', 'internal' => '@internal（框架内部）'] as $vis => $title) {
                $rows = array_values(array_filter(
                    $vis === 'api' ? $r['api'] : $r['internal'],
                    static fn(array $e): bool => $e['layer'] === $l
                ));
                if ($rows === []) {
                    continue;
                }
                $out .= "### {$title} · " . \count($rows) . "\n\n";
                $out .= "| 符号 | 种类 | 文件 |\n|---|---|---|\n";
                foreach ($rows as $e) {
                    $out .= "| `{$e['symbol']}` | {$e['kind']} | {$e['file']} |\n";
                }
                $out .= "\n";
            }
        }

        return $out;
    }

    /**
     * 声明的完整签名（跨行累加，空白归一）。
     *
     * 只对方法 / 属性取值：类级 `@api` 的"签名"是空的，删掉它靠 `removed` 抓，
     * 不需要额外文本。常量不取 —— 值进签名会让改文案也红。
     *
     * ★ 截断靠首个 `{` 或 `;`：签名里不会出现裸的这两个字符（默认值是字面量 /
     *   `new` / 箭头函数），唯一的例外是默认值字符串里含 `{` —— 本仓无此写法。
     * ★ 归一化必须让"一行写完"与"跨行 + trailing comma"产出**同一份文本**，
     *   否则纯格式化就会误报 changed。步骤：折叠空白 → 括号逗号贴紧 → 去 trailing
     *   comma → 逗号后补空格 → 返回类型的 `:` 后补空格（`::` 除外）。
     *   已知代价：默认值字符串里含 `,` 会被插空格（罕见，且只会误报不会漏报）。
     */
    private static function signatureOf(array $lines, int $start, string $kind): string
    {
        if ($kind !== 'method' && $kind !== 'property') {
            return '';
        }

        $sig = '';
        for ($k = $start, $n = \count($lines); $k < $n; ++$k) {
            $sig .= trim($lines[$k]);
            if (strpbrk($lines[$k], '{;') !== false) {
                break;
            }
        }

        $sig = substr($sig, 0, strcspn($sig, '{;'));
        $sig = (string) preg_replace('/\s+/', ' ', $sig);
        $sig = (string) preg_replace('/\s*([(),])\s*/', '$1', $sig);
        $sig = str_replace(',)', ')', $sig);
        $sig = str_replace(',', ', ', $sig);
        $sig = (string) preg_replace('/(?<!:)\s*:\s*(?!:)/', ': ', $sig);

        return trim($sig);
    }

    /**
     * `@api` 面的**可比对**快照：符号 => 签名，按符号排序。
     *
     * 与 {@see self::render()} 的分工：那个给人读（按层分组、带文件），这个给机器比。
     * 只收 `@api` —— `@internal` 不是承诺，它变了不算破坏。
     *
     * @param array<string, mixed> $r `scan()` 的返回
     * @return array<string, string>
     */
    public static function snapshot(array $r): array
    {
        $out = [];
        foreach ($r['api'] as $e) {
            $out[(string) $e['symbol']] = (string) ($e['signature'] ?? '');
        }
        ksort($out);

        return $out;
    }

    /**
     * 两个快照的差异。
     *
     * 三类分开报，因为它们的处置不同：`removed` / `changed` 是破坏性变更
     * （要写 CHANGELOG 的 Breaking 小节），`added` 只是新增承诺。
     *
     * @param array<string, string> $old
     * @param array<string, string> $new
     * @return array{added: array<string, string>, removed: list<string>, changed: array<string, array{0: string, 1: string}>}
     */
    public static function diff(array $old, array $new): array
    {
        $added = [];
        $removed = [];
        $changed = [];

        foreach ($new as $symbol => $signature) {
            if (!\array_key_exists($symbol, $old)) {
                $added[$symbol] = $signature;
                continue;
            }
            if ($old[$symbol] !== $signature) {
                $changed[$symbol] = [$old[$symbol], $signature];
            }
        }
        foreach ($old as $symbol => $_) {
            if (!\array_key_exists($symbol, $new)) {
                $removed[] = $symbol;
            }
        }

        return ['added' => $added, 'removed' => $removed, 'changed' => $changed];
    }

    public static function selftest(): void
    {
        // 正例：类级 @api（多行 docblock）
        $r = self::parseSource(
            "/**\n * 文本控件。\n *\n * @api\n */\nclass Text\n{\n}\n",
            'src/Widget/Text.php'
        );
        self::assert(count($r['entries']) === 1 && $r['entries'][0]['symbol'] === 'Text' && $r['entries'][0]['visibility'] === 'api', '类级 @api 没抓到');

        // 正例：单行 docblock + property + @internal 带说明文字
        $r = self::parseSource(
            "class C\n{\n    /** @internal 缓存字段；子类覆写不受影响 */\n    private array \$cache = [];\n}\n",
            'src/App/C.php'
        );
        self::assert($r['entries'] === [[
            'file' => 'src/App/C.php', 'line' => 3, 'layer' => 'App',
            'symbol' => 'C::$cache', 'kind' => 'property', 'visibility' => 'internal',
            'signature' => 'private array $cache = []',
        ]], '单行 docblock property 解析不对: ' . json_encode($r['entries']));

        // 正例：方法带 owner（类名先于方法出现）
        $r = self::parseSource(
            "class D\n{\n    /**\n     * @api\n     */\n    public static function make(): void {}\n}\n",
            'src/Widget/D.php'
        );
        self::assert($r['entries'][0]['symbol'] === 'D::make()' && $r['entries'][0]['kind'] === 'method', '方法 owner 解析不对');

        // 正例：docblock 与声明之间隔空行仍归属（容错，不制造 unmatched）
        $r = self::parseSource(
            "/**\n * @api\n */\n\nclass E\n{\n}\n",
            'src/Widget/E.php'
        );
        self::assert($r['unmatched'] === 0, '空行间隔不该记 unmatched');
        self::assert(\count($r['entries']) === 1 && $r['entries'][0]['symbol'] === 'E', '空行间隔后归属失败');

        // 反例：行内描述性提及不计入（@api 字样但不是标注）
        $r = self::parseSource(
            "class F\n{\n    /** 帧计数（自持，不穿 Frame::run() 的 @api 签名） */\n    private int \$n = 0;\n}\n",
            'src/Layout/F.php'
        );
        self::assert($r['entries'] === [] && $r['mentions'] === 1, '行内提及被当成标注了');

        // 反例：`//` 行注释与 `/* */` 普通块注释里的 @api 不算
        $r = self::parseSource(
            "// @api 不是标注\n/* @internal 也不是 */\nclass G {}\n",
            'src/Widget/G.php'
        );
        self::assert($r['entries'] === [], '行注释/块注释被当成 docblock');

        // 反例：docblock 标注但后面不是声明（use 语句）⇒ unmatched，不是静默丢弃
        $r = self::parseSource(
            "/**\n * @api\n */\nuse Drift\\Widget;\n",
            'src/Widget/H.php'
        );
        self::assert($r['unmatched'] === 1 && $r['entries'] === [], '非声明行应记 unmatched');

        // 形态覆盖（2026-10-24 全仓护栏抓到过，补成夹具）：
        // final/abstract 双修饰符 / \Ns 前缀类型 property / docblock 与声明间夹 attribute
        $r = self::parseSource(
            "class I\n{\n    /**\n     * @api\n     */\n    final public function layout(): void {}\n\n    /** @internal */\n    abstract protected function paint(): void;\n\n    /** @internal */\n    private ?\\Closure \$cb = null;\n\n    /**\n     * @api\n     */\n    #[\\Override]\n    public function seal(): void {}\n}\n",
            'src/Widget/I.php'
        );
        $syms = array_column($r['entries'], 'symbol');
        self::assert($r['unmatched'] === 0, '新形态样本误报 unmatched');
        self::assert($syms === ['I::layout()', 'I::paint()', 'I::$cb', 'I::seal()'], '新形态解析不对: ' . implode(',', $syms));
        self::assert($r['entries'][3]['visibility'] === 'api' && $r['entries'][1]['visibility'] === 'internal', '新形态 visibility 不对');

        // 签名：跨行与一行写完必须归一成同一份（否则纯格式化就误报 changed）
        $one = self::parseSource(
            "/** @api */\nclass J\n{\n    /** @api */\n    public static function of(int \$a, string \$b = ''): self {}\n}\n",
            'src/Widget/J.php'
        );
        $multi = self::parseSource(
            "/** @api */\nclass J\n{\n    /** @api */\n    public static function of(\n        int \$a,\n        string \$b = '',\n    ): self {}\n}\n",
            'src/Widget/J.php'
        );
        $sigOf = static function (array $r): array {
            $out = [];
            foreach ($r['entries'] as $e) {
                $out[$e['symbol']] = $e['signature'];
            }
            return $out;
        };
        $a = $sigOf($one);
        $b = $sigOf($multi);
        self::assert($a['J::of()'] === 'public static function of(int $a, string $b = \'\'): self', '单行签名不对: ' . $a['J::of()']);
        self::assert($a['J::of()'] === $b['J::of()'], "跨行签名未归一：{$a['J::of()']} vs {$b['J::of()']}");
        self::assert($a['J'] === '', '类级签名应为空');

        // 反例：常量不取签名（值进签名会让改文案也红）
        $r = self::parseSource(
            "/** @api */\nclass K\n{\n    /** @api */\n    public const string NAME = 'x';\n}\n",
            'src/Widget/K.php'
        );
        self::assert($sigOf($r)['K::NAME'] === '', '常量不该取签名');

        // 正例：类级 @api 覆盖公开静态工厂（参数名是冻结面，必须可机检）
        $r = self::parseSource(
            "/**\n * @api\n */\nclass L\n{\n    public static function make(int \$a, bool \$b = false): self { return new self(); }\n\n    public static function symmetric(float \$horizontal = 0.0, float \$vertical = 0.0): self { return new self(); }\n\n    public function other(int \$a): void {}\n}\n",
            'src/Widget/L.php'
        );
        $syms = array_column($r['entries'], 'symbol');
        self::assert(\in_array('L::make()', $syms, true), '类级 @api 没覆盖 make: ' . implode(',', $syms));
        self::assert(\in_array('L::symmetric()', $syms, true), '类级 @api 没覆盖非 make 的静态工厂: ' . implode(',', $syms));
        self::assert(!\in_array('L::other()', $syms, true), '实例方法不该继承类级 @api');
        $mk = array_values(array_filter($r['entries'], static fn (array $e): bool => $e['symbol'] === 'L::make()'))[0];
        self::assert($mk['visibility'] === 'api' && str_contains($mk['signature'], 'int $a'), 'make 签名不对: ' . $mk['signature']);

        // 反例：类没有 @api ⇒ 它的 make 不进面
        $r = self::parseSource(
            "class M\n{\n    public static function make(): self { return new self(); }\n}\n",
            'src/Widget/M.php'
        );
        self::assert($r['entries'] === [], '无 @api 的类不该产出条目');

        // 反例：非 public static 的同名方法不继承（类级 @api 只覆盖公开工厂）
        $r = self::parseSource(
            "/**\n * @api\n */\nclass N\n{\n    private static function make(): self { return new self(); }\n}\n",
            'src/Widget/N.php'
        );
        self::assert(array_column($r['entries'], 'symbol') === ['N'], '私有 make 不该进面');

        // 契约：接口的 public 实例方法无条件进基线（实现者签名变了就崩）；可省 public
        $r = self::parseSource(
            "/**\n * @api\n */\ninterface Sink\n{\n    public function write(string \$s): void;\n\n    function flush(): void;\n\n    /** @internal */\n    public function debugDump(): string;\n}\n",
            'src/Io/Sink.php'
        );
        $syms = array_column($r['entries'], 'symbol');
        self::assert(\in_array('Sink::write()', $syms, true), '接口 public 方法该进契约基线');
        self::assert(\in_array('Sink::flush()', $syms, true), '接口省略 public 的方法该进契约基线');
        $internal = array_values(array_filter($r['entries'], static fn (array $e): bool => $e['symbol'] === 'Sink::debugDump()'));
        self::assert(\count($internal) === 1 && $internal[0]['visibility'] === 'internal', '接口里标 @internal 的方法不该进 api 面');

        // 契约：抽象类的 public 实例方法（含 abstract public / abstract public static）与
        // abstract protected 方法都进，普通 protected 不进
        $r = self::parseSource(
            "/**\n * @api\n */\nabstract class Base\n{\n    public function shared(): int { return 1; }\n\n    abstract public function must(): void;\n\n    abstract public static function create(): self;\n\n    abstract protected function build(): void;\n\n    protected abstract function hook(): void;\n\n    protected function helper(): void {}\n}\n",
            'src/Layout/Base.php'
        );
        $syms = array_column($r['entries'], 'symbol');
        self::assert(\in_array('Base::shared()', $syms, true), '抽象类 public 方法该进基线');
        self::assert(\in_array('Base::must()', $syms, true), 'abstract public 契约方法该进基线');
        self::assert(\in_array('Base::create()', $syms, true), 'abstract public static 契约方法该进基线');
        self::assert(\in_array('Base::build()', $syms, true), 'abstract protected 契约方法该进基线');
        self::assert(\in_array('Base::hook()', $syms, true), 'protected abstract 契约方法该进基线');
        self::assert(!\in_array('Base::helper()', $syms, true), '非 abstract 的 protected 不该进基线');

        // 反例：具体类的 public 实例方法不因类级 @api 自动进面（保持旧口径，避免基线暴涨）
        $r = self::parseSource(
            "/**\n * @api\n */\nclass Concrete\n{\n    public static function make(): self { return new self(); }\n\n    public function ordinary(): void {}\n}\n",
            'src/Widget/Concrete.php'
        );
        $syms = array_column($r['entries'], 'symbol');
        self::assert(\in_array('Concrete::make()', $syms, true) && !\in_array('Concrete::ordinary()', $syms, true), '具体类只该收静态工厂');

        // snapshot / diff：三类差异都要分得开
        $snap = self::snapshot(['api' => [
            ['symbol' => 'B::x()', 'signature' => 'x'],
            ['symbol' => 'A::y()', 'signature' => 'y'],
        ]]);
        self::assert(array_keys($snap) === ['A::y()', 'B::x()'], 'snapshot 未按符号排序: ' . json_encode(array_keys($snap)));
        $d = self::diff(['A::y()' => 'y', 'B::x()' => 'x'], ['A::y()' => 'y2', 'C::z()' => 'z']);
        self::assert($d['removed'] === ['B::x()'], 'removed 判定不对');
        self::assert($d['changed'] === ['A::y()' => ['y', 'y2']], 'changed 判定不对');
        self::assert($d['added'] === ['C::z()' => 'z'], 'added 判定不对');

        // 全仓护栏：解析器不许漏形态（unmatched 必须为 0）
        $root = dirname(__DIR__, 2);
        $full = self::scan($root);
        self::assert($full['unmatched'] === 0, "全仓有 {$full['unmatched']} 处标注未能归属 —— 解析器漏了声明形态");
        self::assert(\count($full['api']) > 300, 'api 清单异常稀少，解析器可能坏了');
        self::assert(str_contains(self::render($full), '# Drift API 面清单'), 'render 产出异常');

        fwrite(STDOUT, "  ok    api-surface 解析器双向自检通过（@api " . \count($full['api'])
            . " / @internal " . \count($full['internal']) . " / 提及 " . $full['mentions'] . "）\n");
    }

    private static function assert(bool $cond, string $msg): void
    {
        if (!$cond) {
            throw new \RuntimeException('selftest: ' . $msg);
        }
    }

    // ─────────────────────────── 内部 ───────────────────────────

    /**
     * 把待归属 docblock 挂到它的下一条声明上（跳过空行与纯注释行）。
     *
     * @param list<string> $docBuf docblock 全部行（含闭合行）
     * @param list<string> $lines  全文件行
     * @return array{0: list<array<string, string|int>>, 1: int, 2: int} [新 entries, unmatched 增量, 归属的声明行号]
     */
    private static function attach(array $docBuf, array $lines, int $i, string $rel, string $layer, int $docLine, ?string &$currentClass, bool &$currentClassApi, ?string &$currentTypeKind, bool &$currentTypeAbstract): array
    {
        $pending = self::annotationsOf($docBuf);
        $entries = [];
        $unmatched = 0;

        for ($j = $i + 1; $j < \count($lines); ++$j) {
            $t = trim($lines[$j]);
            // attribute（`#[\Override]`）是声明的一部分，不算间隔
            if ($t === '' || str_starts_with($t, '//') || str_starts_with($t, '/*') || str_starts_with($t, '*') || str_starts_with($t, '#[')) {
                continue;
            }
            $decl = self::parseDeclaration($t, $currentClass);
            if ($decl === null) {
                // 标注了却挂不上声明 ⇒ 记数不静默（selftest 断言全仓为 0）
                $unmatched = $pending === [] ? 0 : 1;
                break;
            }
            if (\in_array($decl['kind'], self::TYPE_KINDS, true)) {
                $currentClass = $decl['symbol'];
                $currentClassApi = \in_array('api', $pending, true);
                $currentTypeKind = $decl['kind'];
                $currentTypeAbstract = ($decl['abstract'] ?? false) === true;
            }

            $signature = self::signatureOf($lines, $j, $decl['kind']);
            $symbol = self::symbolOf($decl, $currentClass);

            foreach ($pending as $vis) {
                $entries[] = [
                    'file' => $rel,
                    'line' => $docLine,
                    'layer' => $layer,
                    'symbol' => $symbol,
                    'kind' => $decl['kind'],
                    'visibility' => $vis,
                    'signature' => $signature,
                ];
            }

            // 类级 @api 覆盖它的公开契约成员（`$pending === []`：自带 @api / @internal 时
            // 上面已经记过，别记第二遍，也别把显式 @internal 覆盖成 api）。
            if ($currentClassApi && $pending === [] && $decl['kind'] === 'method') {
                $entry = self::contractEntry($lines, $j, $rel, $layer, $docLine, $currentClass, $currentTypeKind, $currentTypeAbstract);
                if ($entry !== null) {
                    $entries[] = $entry;
                }
            }

            return [$entries, $unmatched, $j + 1];
        }

        return [$entries, $unmatched, -1];
    }

    /**
     * 类级 `@api` 覆盖的**契约成员**：静态工厂一律收；接口 / 抽象类的 public 实例
     * 方法与 `abstract protected` 方法也收 —— 它们是下游要实现 / 继承的契约，加一个
     * 方法或改签名就破坏所有实现者，与"改工厂参数名"同级。普通具体类的实例方法
     * 只是调用面（加方法不破坏调用方），保持原口径不收，避免基线暴涨；那批方法若
     * 有独立 `@api` 标注仍按 attach 收。
     *
     * ★ 按**修饰符集合**判，不匹配固定前缀：`abstract public` / `abstract public static`
     *   与 `public abstract` 等价，精确前缀会静默漏掉它们（`Application::buildRoot()` /
     *   `StatefulWidget::createState()` 这些核心契约）。接口方法可省 `public`（PHP 隐式公开）。
     * ★ 标了 `@internal` 的成员自带标注行、走 attach 记为 internal，不进这里
     *   （`$pending === []` 的调用点已保证）。
     *
     * @return array<string, string|int>|null
     */
    private static function contractEntry(array $lines, int $j, string $rel, string $layer, int $docLine, ?string $currentClass, ?string $typeKind, bool $typeAbstract): ?array
    {
        if ($currentClass === null) {
            return null;
        }
        $signature = self::signatureOf($lines, $j, 'method');
        if (preg_match('/^((?:(?:final|abstract|public|protected|private|static)\s+)*)function\s+&?(\w+)\s*\(/', $signature, $m) !== 1) {
            return null;
        }

        $mods = preg_split('/\s+/', trim($m[1])) ?: [];
        $isPublic = \in_array('public', $mods, true)
            || ($typeKind === 'interface' && !\in_array('protected', $mods, true) && !\in_array('private', $mods, true));
        $isStatic = \in_array('static', $mods, true);
        $isAbstract = \in_array('abstract', $mods, true);
        $isContractType = $typeKind === 'interface' || ($typeKind === 'class' && $typeAbstract);

        $take = ($isPublic && $isStatic)
            || ($isContractType && $isPublic)
            || ($isContractType && $isAbstract && \in_array('protected', $mods, true));
        if (!$take) {
            return null;
        }

        return [
            'file' => $rel,
            'line' => $docLine,
            'layer' => $layer,
            'symbol' => $currentClass . '::' . $m[2] . '()',
            'kind' => 'method',
            'visibility' => 'api',
            'signature' => $signature,
        ];
    }

    /**
     * docblock 里的独立标注行（` * @api` / ` * @internal 说明`）。
     * 单行 docblock（`/**` 与 `@` 同行闭合）也走这：`/**` 后紧跟 @ 才算。
     *
     * @param list<string> $docBuf
     * @return list<string> ['api'|'internal', ...]
     */
    private static function annotationsOf(array $docBuf): array
    {
        $out = [];
        foreach ($docBuf as $line) {
            $t = trim($line);
            if (preg_match('/^\*\s*@(api|internal)\b/', $t, $m) === 1) {
                $out[] = $m[1];
                continue;
            }
            // 单行 docblock 的首行：`/** @internal 说明 */`
            if (preg_match('#^/\*\*\s*@(api|internal)\b#', $t, $m) === 1) {
                $out[] = $m[1];
            }
        }
        return $out;
    }

    /**
     * docblock 里**提及**（含字样但非标注）的行数 —— grep 口径的污染源。
     *
     * @param list<string> $docBuf
     */
    private static function mentionsOf(array $docBuf): int
    {
        $n = 0;
        foreach ($docBuf as $line) {
            if (preg_match('/@(api|internal)\b/', $line) !== 1) {
                continue;
            }
            $t = trim($line);
            $isAnnotation = preg_match('/^\*\s*@(api|internal)\b/', $t) === 1
                || preg_match('#^/\*\*\s*@(api|internal)\b#', $t) === 1;
            if (!$isAnnotation) {
                ++$n;
            }
        }
        return $n;
    }

    /** @return array{kind: string, symbol: string}|null kind：class/method/function/const/property */
    private static function parseDeclaration(string $trim, ?string $currentClass = null): ?array
    {
        if (preg_match('/^(?:final\s+|abstract\s+|readonly\s+)*(class|interface|trait|enum)\s+(\w+)/', $trim, $m) === 1) {
            return ['kind' => $m[1], 'symbol' => $m[2], 'abstract' => str_contains($m[0], 'abstract ')];
        }
        // 修饰符顺序不固定（`abstract public` / `protected abstract` / `static public` …）
        if (preg_match('/^((?:(?:final|abstract|public|protected|private|static)\s+)+)function\s+&?(\w+)/', $trim, $m) === 1) {
            return ['kind' => 'method', 'symbol' => $m[2] . '()'];
        }
        // 无修饰符的 `function foo()`：接口方法（隐式 public）归 method，顶层函数归 function
        if (preg_match('/^function\s+&?(\w+)/', $trim, $m) === 1) {
            return ['kind' => $currentClass !== null ? 'method' : 'function', 'symbol' => $m[1] . '()'];
        }
        // const：PHP 8.3 起可带类型（`const array FIELDS = [...]`，本仓已在用）⇒
        //   第一个词后面还有词时，第一个是类型、第二个是名字。
        if (preg_match('/^(?:public\s+|protected\s+|private\s+)?(?:static\s+)?(?:readonly\s+)?const\s+([^\s=;]+)(?:\s+([^\s=;]+))?/', $trim, $m) === 1) {
            return ['kind' => 'const', 'symbol' => ($m[2] ?? '') !== '' ? $m[2] : $m[1]];
        }
        // property：类型含 `?` / `\Ns\Type` / 联合类型，一律按"非空白非 = 非 ;"吞
        if (preg_match('/^(?:public|protected|private)\s+(?:static\s+)?(?:readonly\s+)?[^\s=;]+\s+\$(\w+)/', $trim, $m) === 1) {
            return ['kind' => 'property', 'symbol' => '$' . $m[1]];
        }
        return null;
    }

    /** @param array{kind: string, symbol: string} $decl */
    private static function symbolOf(array $decl, ?string $currentClass): string
    {
        $typeKinds = ['class', 'interface', 'trait', 'enum'];
        if (\in_array($decl['kind'], $typeKinds, true) || $currentClass === null) {
            return $decl['symbol'];
        }
        return $currentClass . '::' . $decl['symbol'];
    }

    private static function layerOf(string $rel): string
    {
        $parts = explode('/', $rel);
        return \count($parts) > 1 ? $parts[1] : '(root)';
    }
}
