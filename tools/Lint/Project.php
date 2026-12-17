<?php
declare(strict_types=1);

namespace Drift\Dev\Lint;

use Drift\Dev\Psr4Table;

/**
 * 仓库快照：文件表 + 符号表 + PSR-4 前缀表。
 *
 * 前缀表由 `Psr4Table` 聚合（根清单 + 各示例清单）—— lint 与装载器读同一份数据，
 * 边界只有一个来源。
 */
final class Project
{
    /** 框架前缀：命名空间以此开头 = 框架自己的代码 */
    public const FRAMEWORK_PREFIX = 'Drift\\';

    /** 默认扫描根（相对仓库根） */
    public const DEFAULT_DIRS = ['src', 'devtools', 'tools', 'tests', 'examples', 'dev', 'testing'];

    /**
     * 应用工程的受检根（相对工程根）。
     *
     * 只收**会进产物**的两处：`src/` 与组合根 `bin/`。工程根下的 `*.php`
     * 是入口脚本与本地工具（`main.php` / `dev-entry.php` / `mock-server.php`），
     * 它们的 `require` 是 PHP 唯一的引导手段，拿产物纪律判就是误报。
     *
     * `vendor/` 是别人的代码，`tests/` 是判据自己 —— 都不在受检面内。
     */
    public const APP_DIRS = ['src', 'bin'];

    /**
     * 工具链目录。工具与测试都跑在 php.exe 里、**永不参与 AOT 编译** ⇒
     * 针对"产物"的纪律（nano-hygiene 等）对它们不适用。
     */
    public const TOOLCHAIN_DIR = 'tools/';

    /** 测试目录，与 `tools/` 同待遇（同属"不产盒"的一侧） */
    public const TESTS_DIR = 'tests/';

    /**
     * 审查面目录（A72）：协议 / 查询 / 会话审查的实现，物理上在 `src/` 之外，
     * 因此**不会被任何应用的 sources 收进去**。与 `tools/` 同待遇。
     */
    public const DEVTOOLS_DIR = 'devtools/';

    /**
     * @param list<SourceFile> $files 受检文件（规则遍历的那一份）
     * @param list<SourceFile> $world 世界文件（符号 / 类表 / 层级判据的来源）
     * @param array<string, array{file: string, api: bool, kind: string}> $symbols
     * @param array<string, string> $dirToPrefix 世界根的 PSR-4 表
     * @param array<string, string> $subjectPrefixes 受检根的 PSR-4 表（仓内模式为空）
     */
    private function __construct(
        private readonly string $root,
        private readonly array $files,
        private readonly array $world,
        private readonly array $symbols,
        private readonly array $dirToPrefix,
        private readonly ?string $subjectRoot = null,
        private readonly array $subjectPrefixes = [],
    ) {
    }

    /** @var null|array<string, string> 小写 FQN => 声明 FQN（懒建，见 `symbolFqcn()`） */
    private ?array $lowerSymbols = null;

    /** @var null|array<string, list<string>> 小写短名 => FQN 列表（懒建，见 `symbolsByShortName()`） */
    private ?array $shortSymbols = null;

    /** @var null|ClassTable 世界类表（懒建，见 `classTable()`） */
    private ?ClassTable $classTable = null;

    /** @param list<string> $ignore 相对路径前缀，命中即跳过 */
    /**
     * @param array<string, string> $namespaceProjection 加载期命名空间投影：物理前缀 => 投影前缀。
     *        在 `token_get_all()` 之前替换 namespace 声明，用于让夹具用隔离命名空间、而
     *        量具仍看到它扮演的核心 FQN（A142）。PSR-4 前缀表同步投影，namespace-mismatch 才不误报。
     * @param array<string, string> $pathProjection 报告路径投影：物理前缀 => 投影前缀。
     *        不少规则按 `src/Widget/**` 这类物理路径划射程，`FILE_EXCEPTIONS` 也按路径登记，
     *        所以夹具改目录后必须把路径一起投影回去，规则才认得出自己想判的文件。
     */
    public static function scan(
        string $root,
        array $ignore = [],
        array $dirs = self::DEFAULT_DIRS,
        array $namespaceProjection = [],
        array $pathProjection = [],
    ): self {
        $root = self::normalize($root);
        $files = self::collect($root, $dirs, $ignore, $namespaceProjection, $pathProjection);
        $prefixes = self::readPrefixes($root);

        foreach ($prefixes as $dir => $prefix) {
            foreach ($namespaceProjection as $from => $to) {
                if (str_starts_with($prefix, $from)) {
                    $prefixes[$dir] = $to . substr($prefix, strlen($from));
                    break;
                }
            }
        }

        // 仓内模式：世界与受检同根，两层是同一份列表（A132 之前的行为原样保留）。
        return self::assemble($root, $files, $files, $prefixes);
    }

    /**
     * 一个**应用工程**的快照（A132）：受检 = 应用源码，世界 = 框架 `src/` + 应用源码。
     *
     * 世界那一半决定"什么为真"（符号表、类层级、PSR-4、`isFramework()`），
     * 受检那一半决定"报给谁看"。分成两个根是因为应用 `src/` 与框架 `src/`
     * 是同一个相对路径 —— 合成一份列表后，`isFramework()` 与 `byDirectory()`
     * 都会把应用文件错认成框架（前者豁免掉本该报的泄漏，后者算错命名空间）。
     *
     * @param string $packageRoot 框架包根（世界根）
     * @param string $appRoot 应用工程根（含 composer.json）
     * @param list<string> $ignore 相对应用根的路径前缀
     */
    public static function forApp(string $packageRoot, string $appRoot, array $ignore = []): self
    {
        $package = self::normalize($packageRoot);
        $app = self::normalize($appRoot);

        if (!is_file($app . '/composer.json')) {
            throw new \RuntimeException(
                '应用工程缺少 composer.json：' . $app
                . "\n" . '--project 要指向工程根（含 composer.json 与 src/ 的那一层）。'
            );
        }

        $subject = self::collect($app, self::APP_DIRS, $ignore);
        $world = self::collect($package, ['src'], []);

        return self::assemble(
            $package,
            $subject,
            [...$world, ...$subject],
            self::readPrefixes($package),
            $app,
            self::readPrefixes($app),
        );
    }

    /**
     * 从 `$from` 向上找最近的 `composer.json`；撞到框架包根就停（⇒ 仓库模式）。
     *
     * 只认清单文件，不猜目录形状。`--project` 缺省时由它决定扫哪里 ——
     * 判定结果必须被打印出来（见 `tools/lint.php` 的首行），推断不许静默。
     */
    public static function locateAppRoot(string $from, string $packageRoot): ?string
    {
        $package = self::normalize($packageRoot);
        $dir = self::normalize($from);

        while (true) {
            if ($dir === $package) {
                return null;
            }
            if (is_file($dir . '/composer.json')) {
                return $dir;
            }

            $parent = self::normalize(\dirname($dir));
            if ($parent === $dir) {
                return null;
            }
            $dir = $parent;
        }
    }

    /**
     * @param list<SourceFile> $files 受检
     * @param list<SourceFile> $world 世界
     * @param array<string, string> $dirToPrefix 世界根的 PSR-4
     * @param array<string, string> $subjectPrefixes 受检根的 PSR-4
     */
    private static function assemble(
        string $root,
        array $files,
        array $world,
        array $dirToPrefix,
        ?string $subjectRoot = null,
        array $subjectPrefixes = [],
    ): self {
        $symbols = [];
        foreach ($world as $file) {
            foreach ($file->types() as $type) {
                $symbols[$type['fqn']] = [
                    'file' => $file->path(),
                    'api' => $type['api'],
                    'kind' => $type['kind'],
                ];
            }
        }

        return new self($root, $files, $world, $symbols, $dirToPrefix, $subjectRoot, $subjectPrefixes);
    }

    /**
     * @param list<string> $dirs 相对 `$root` 的目录
     * @param list<string> $ignore 相对路径前缀
     * @return list<SourceFile>
     */
    private static function collect(
        string $root,
        array $dirs,
        array $ignore,
        array $namespaceProjection = [],
        array $pathProjection = [],
    ): array {
        $paths = [];
        foreach ($dirs as $dir) {
            $base = $root . '/' . trim($dir, '/');
            if (!is_dir($base)) {
                continue;
            }
            foreach (self::phpFiles($base) as $absolute) {
                $paths[] = $absolute;
            }
        }

        $files = [];
        foreach ($paths as $absolute) {
            $relative = str_replace('\\', '/', substr($absolute, strlen($root) + 1));
            foreach ($ignore as $prefix) {
                if (str_starts_with($relative, $prefix)) {
                    continue 2;
                }
            }
            foreach ($pathProjection as $from => $to) {
                if (str_starts_with($relative, $from)) {
                    $relative = $to . substr($relative, strlen($from));
                    break;
                }
            }
            $code = (string) file_get_contents($absolute);
            foreach ($namespaceProjection as $from => $to) {
                $code = preg_replace(
                    '/^namespace\s+' . preg_quote($from, '/') . '([^;]*);/m',
                    'namespace ' . $to . '$1;',
                    $code,
                    1,
                );
            }
            $files[] = new SourceFile($root, $relative, $code);
        }

        usort($files, static fn(SourceFile $a, SourceFile $b): int => strcmp($a->path(), $b->path()));

        return $files;
    }

    private static function normalize(string $path): string
    {
        return rtrim(str_replace('\\', '/', $path), '/');
    }

    public function root(): string
    {
        return $this->root;
    }

    /** @return list<SourceFile> 受检文件 —— 规则遍历的就是这一份 */
    public function files(): array
    {
        return $this->files;
    }

    /**
     * 世界文件：符号 / 类表 / 层级判据的来源（A132）。
     *
     * 仓内模式与 `files()` 是同一份；应用工程里比它多出框架 `src/`。
     * ★ 需要"这类继承自哪个类"的规则读这里，读 `files()` 会看不见框架基类。
     *
     * @return list<SourceFile>
     */
    public function world(): array
    {
        return $this->world;
    }

    /**
     * 世界类表（FQN ⇒ 声明、按文件分组），**懒建一次**。
     *
     * ★ 五个规则各自 `ClassTable::fromProject()` 时，同一份全仓类索引要建五遍
     *   —— 每遍都是 O(世界文件数 + 类数)。类表是"世界"的全局事实，建一次就够。
     * ★ 与 `files()` / `world()` 的分工不变：那两条给文件，这条给"按类查"。
     */
    public function classTable(): ClassTable
    {
        return $this->classTable ??= ClassTable::fromProject($this);
    }

    /** 应用工程模式？ */
    public function isApp(): bool
    {
        return $this->subjectRoot !== null;
    }

    /** 受检根（应用工程根）；仓内模式为 null */
    public function subjectRoot(): ?string
    {
        return $this->subjectRoot;
    }

    /** @return array<string, array{file: string, api: bool, kind: string}> */
    public function symbols(): array
    {
        return $this->symbols;
    }

    /**
     * 按名字查本仓符号，**大小写不敏感**（PHP 类名大小写不敏感 ⇒ `use` 的大小写
     * 不必与声明一致，写错大小写的代码是能跑的）。命中返回声明的真实 FQN。
     *
     * ★ 抽在这里而不是各规则自己建索引：`class-missing-use` 的四个落点
     *   （`new` / `::` / `catch` / `instanceof`）判的是同一件事（"这个名字在本文件
     *   看不看得见"），分成四份索引就是四份口径。
     */
    public function symbolFqcn(string $fqn): ?string
    {
        if ($this->lowerSymbols === null) {
            $map = [];
            foreach ($this->symbols as $declared => $_) {
                $map[strtolower($declared)] = $declared;
            }
            $this->lowerSymbols = $map;
        }

        return $this->lowerSymbols[strtolower($fqn)] ?? null;
    }

    /**
     * 短名（小写）=> 本仓所有同名类的 FQN。
     *
     * `instanceof` / `new` / `::` / `catch` 的判据都靠它回答同一个问题：
     * **"这个短名在仓里确实是个类吗？"** —— 是 ⇒ 解析落空就是漏 `use`；
     * 不是（PHP 内建 / 第三方）⇒ 静态无从区分，不报（宁漏勿误）。
     *
     * @return array<string, list<string>>
     */
    public function symbolsByShortName(): array
    {
        if ($this->shortSymbols === null) {
            $map = [];
            foreach ($this->symbols as $fqn => $_) {
                $short = strtolower(substr($fqn, (int) strrpos($fqn, '\\') + 1));
                $map[$short][] = $fqn;
            }
            $this->shortSymbols = $map;
        }

        return $this->shortSymbols;
    }

    /** @return array<string, string> */
    public function dirToPrefix(): array
    {
        return $this->dirToPrefix;
    }

    /**
     * 该文件该按哪张 PSR-4 表算命名空间：受检根的文件读受检根的清单，其余读世界根。
     *
     * ★ 不能合成一张表：应用 `src/` 与框架 `src/` 是同一个相对路径，
     *   而这张表是"目录 ⇒ 前缀"的单值映射，合成后必然一边覆盖另一边。
     *
     * @return array<string, string>
     */
    public function dirToPrefixFor(SourceFile $file): array
    {
        return $file->root() === $this->root ? $this->dirToPrefix : $this->subjectPrefixes;
    }

    /** 该文件是否属于工具链 / 测试 / 审查面（都不参与 AOT 编译） */
    public function isToolchain(SourceFile $file): bool
    {
        return str_starts_with($file->path(), self::TOOLCHAIN_DIR)
            || str_starts_with($file->path(), self::TESTS_DIR)
            || str_starts_with($file->path(), self::DEVTOOLS_DIR);
    }

    /**
     * 工具链命名空间：与框架同包（`Drift\` 前缀），但**不进产物、不进公共契约面**。
     *
     * `Drift\Dev\` 是命令行工具，`Drift\DevTools\` 是审查面（A72 搬到 `devtools/`）。
     * 两者都不是 `src/` 里的框架代码，按命名空间判就要在这里排除 ——
     * 否则依赖矩阵会把「审查面调框架」当成「框架内部互调」。
     */
    private static function isToolkitFqn(string $fqn): bool
    {
        return str_starts_with($fqn, self::FRAMEWORK_PREFIX . 'Dev\\')
            || str_starts_with($fqn, self::FRAMEWORK_PREFIX . 'DevTools\\');
    }

    /**
     * 该文件是否属于框架本体。
     *
     * ★★ **不能只看命名空间**：`src/Platform/Win32/ResizeHook.php` 刻意**不带**
     *   `namespace`（AOT 下 C++ 壳按符号名直接调用一个全局具名入口，带前缀就找不到）
     *   ⇒ 只看命名空间会把它判成"消费者"，于是框架内部互调内部方法被报成泄漏。
     *   判据要用**物理位置**（composer.json 的前缀表：`src/` ⇒ `Drift`）。
     */
    public function isFramework(SourceFile $file): bool
    {
        // ★ 先比根（A132）：应用 `src/Foo.php` 与框架 `src/` 同相对路径，
        //   只按路径前缀判会把应用文件当成框架，从而豁免掉本该报的泄漏。
        if ($file->root() !== $this->root) {
            return false;
        }
        if (self::isToolkitFqn($file->namespace())) {
            return false;
        }
        if (str_starts_with($file->namespace(), self::FRAMEWORK_PREFIX)) {
            return true;
        }
        $framework = rtrim(self::FRAMEWORK_PREFIX, '\\');
        foreach ($this->dirToPrefix as $dir => $prefix) {
            if ($prefix === $framework && str_starts_with($file->path(), $dir)) {
                return true;
            }
        }
        return false;
    }

    /** @return null|array{file: string, api: bool, kind: string} */
    public function symbol(string $fqn): ?array
    {
        return $this->symbols[$fqn] ?? null;
    }

    /**
     * 该类型是否属于框架的"非公共面"（§10.1.3：默认 `@internal`，只有 `@api` 才进契约面）。
     *
     * 三条否判：不是框架前缀、不是本仓库声明的类型（PHP 内建 / 第三方）、
     * 属于工具链（`Drift\Dev\`，工具入口自行注册，不在应用可见范围内）。
     */
    public function isInternal(string $fqn): bool
    {
        if (!str_starts_with($fqn, self::FRAMEWORK_PREFIX) || self::isToolkitFqn($fqn)) {
            return false;
        }
        $symbol = $this->symbols[$fqn] ?? null;
        return $symbol !== null && !$symbol['api'];
    }

    /**
     * 该 FQN 是否属于框架本体（类型一定有命名空间 ⇒ 只按命名空间判）。
     *
     * 工具链（`Drift\Dev\`）与框架同包但不算"内部面"（`10` §2：工具入口自行注册）。
     */
    public function isFrameworkFqn(string $fqn): bool
    {
        if (!str_starts_with($fqn, self::FRAMEWORK_PREFIX)) {
            return false;
        }
        return !self::isToolkitFqn($fqn);
    }

    /** @return list<string> */
    private static function phpFiles(string $dir): array
    {
        $found = [];
        // `vendor/` 是 `composer install` 的产物（第三方代码），不进符号表、不按本仓纪律判。
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                static fn(\SplFileInfo $item): bool => !($item->isDir() && $item->getFilename() === 'vendor')
            )
        );
        foreach ($iterator as $item) {
            if ($item->isFile() && $item->getExtension() === 'php') {
                $found[] = str_replace('\\', '/', $item->getPathname());
            }
        }
        sort($found);
        return $found;
    }

    /** @return array<string, string> 目录（带尾斜杠）=> 命名空间前缀 */
    private static function readPrefixes(string $root): array
    {
        return Psr4Table::byDirectory($root);
    }
}
