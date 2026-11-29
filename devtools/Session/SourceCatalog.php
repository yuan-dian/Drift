<?php
declare(strict_types=1);

namespace Drift\DevTools\Session;

/**
 * 项目源码索引：文件 → 方法行区间 + 类名 → 声明行。
 *
 * 用 `PhpToken` 扫文件，不依赖类是否已加载；`SourceLocator` 只负责把 site 翻成答案。
 *
 * 两份索引共用一趟扫描：方法区间回答"这段调用写在哪个方法里"，类声明行回答
 * "这个控件类定义在哪"——后者是节点没有调用点时的退路（`rebuilt=false` 时常见）。
 *
 * @internal L2 内省，不进证据包、不进指纹、不进 AOT 产物
 */
final class SourceCatalog
{
    /** 只扫会出现在因果 site 里的目录。 */
    private const array DIRS = ['src', 'apps', 'devtools', 'tests', 'tools'];

    /** 进程内唯一一份：节点卡定位与源码展开读同一棵缓存，不各扫一遍全仓。 */
    private static ?self $shared = null;

    /**
     * @var array{
     *     methods: array<string, list<array{0: string, 1: int, 2: int}>>,
     *     classes: array<string, array{file: string, line: int}>
     * }|null
     */
    private ?array $index = null;

    public function __construct(private readonly string $root)
    {
    }

    /**
     * 仓库根索引。根取 `getcwd()`：视图的静态资源目录不是仓库根，
     * 而节点卡里的 `file` 也按仓库相对路径给，两边必须同根。
     */
    public static function shared(): self
    {
        return self::$shared ??= new self((string) \getcwd());
    }

    /** 换根 / 测试重建时调用，别让上一轮的文件冒充这一轮。 */
    public static function resetShared(): void
    {
        self::$shared = null;
    }

    /** @return array<string, list<array{0: string, 1: int, 2: int}>> */
    public function methods(): array
    {
        return $this->index()['methods'];
    }

    /**
     * 短类名 → 声明位置。同名类按 {@see DIRS} 顺序先到先得（`src/` 在前），
     * 因为调用方给的是 `History::typeOf()` 的短名，没有命名空间可区分。
     *
     * @return array<string, array{file: string, line: int}>
     */
    public function classes(): array
    {
        return $this->index()['classes'];
    }

    /**
     * @return array{
     *     methods: array<string, list<array{0: string, 1: int, 2: int}>>,
     *     classes: array<string, array{file: string, line: int}>
     * }
     */
    private function index(): array
    {
        return $this->index ??= $this->scan();
    }

    /** @return array{methods: array<string, list<array{0: string, 1: int, 2: int}>>, classes: array<string, array{file: string, line: int}>} */
    private function scan(): array
    {
        $methods = [];
        $classes = [];
        foreach (self::DIRS as $dir) {
            $path = $this->root . '/' . $dir;
            if (!\is_dir($path)) {
                continue;
            }

            try {
                $files = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
                );
                foreach ($files as $file) {
                    if (!$file->isFile() || \strtolower($file->getExtension()) !== 'php') {
                        continue;
                    }
                    $full = \str_replace('\\', '/', $file->getPathname());
                    if (\str_contains($full, '/vendor/')) {
                        continue;
                    }
                    $rel = $this->relative($full);
                    $found = $this->parse($full);
                    if ($found['methods'] !== []) {
                        $methods[$rel] = $found['methods'];
                    }
                    foreach ($found['classes'] as $name => $line) {
                        $classes[$name] ??= ['file' => $rel, 'line' => $line];
                    }
                }
            } catch (\Throwable) {
                // 目录不可读时宁可少索引，也不让源码查询把整张卡片拖垮。
            }
        }

        return ['methods' => $methods, 'classes' => $classes];
    }

    /**
     * @return array{
     *     methods: list<array{0: string, 1: int, 2: int}>,
     *     classes: array<string, int>
     * }
     */
    private function parse(string $file): array
    {
        $code = @\file_get_contents($file);
        if (!\is_string($code) || $code === '') {
            return ['methods' => [], 'classes' => []];
        }

        $tokens = \PhpToken::tokenize($code);
        $count = \count($tokens);
        $classes = [];
        $method = null;
        $pendingClass = null;
        $pendingMethod = null;
        $depth = 0;
        $out = ['methods' => [], 'classes' => []];

        for ($i = 0; $i < $count; ++$i) {
            $token = $tokens[$i];

            if ($token->is([\T_CLASS, \T_INTERFACE, \T_TRAIT, \T_ENUM])) {
                $prev = $this->prev($tokens, $i);
                if ($prev !== null && $prev->is(\T_DOUBLE_COLON)) {
                    continue;
                }
                $pendingClass = ['name' => null, 'line' => $token->line];
                continue;
            }

            if ($pendingClass !== null && $token->is(\T_STRING) && $pendingClass['name'] === null) {
                $pendingClass['name'] = $token->text;
                continue;
            }

            if ($token->is(\T_FUNCTION)) {
                if ($classes === [] || $method !== null || $pendingMethod !== null) {
                    continue;
                }
                $name = $this->functionName($tokens, $i);
                if ($name !== null) {
                    $pendingMethod = ['name' => $name, 'line' => $token->line];
                }
                continue;
            }

            if ($token->text === '{' || $token->is([\T_CURLY_OPEN, \T_DOLLAR_OPEN_CURLY_BRACES])) {
                ++$depth;
                if ($pendingClass !== null) {
                    if ($pendingClass['name'] !== null) {
                        $classes[] = ['name' => $pendingClass['name'], 'depth' => $depth];
                        $out['classes'][$pendingClass['name']] = $pendingClass['line'];
                    }
                    $pendingClass = null;
                } elseif ($pendingMethod !== null) {
                    $method = ['name' => $pendingMethod['name'], 'line' => $pendingMethod['line'], 'depth' => $depth];
                    $pendingMethod = null;
                }
                continue;
            }

            if ($token->text === '}') {
                if ($method !== null && $depth === $method['depth']) {
                    $class = $classes === [] ? null : $classes[\count($classes) - 1];
                    if ($class !== null) {
                        $out['methods'][] = [$class['name'] . '::' . $method['name'], $method['line'], $token->line];
                    }
                    $method = null;
                }
                if ($classes !== [] && $depth === $classes[\count($classes) - 1]['depth']) {
                    \array_pop($classes);
                }
                --$depth;
                continue;
            }

            if ($pendingMethod !== null && $token->text === ';') {
                $class = $classes === [] ? null : $classes[\count($classes) - 1];
                if ($class !== null) {
                    $out['methods'][] = [
                        $class['name'] . '::' . $pendingMethod['name'],
                        $pendingMethod['line'],
                        $pendingMethod['line'],
                    ];
                }
                $pendingMethod = null;
            }
        }

        return $out;
    }

    private function functionName(array $tokens, int $at): ?string
    {
        $i = $this->nextIndex($tokens, $at + 1);
        if ($i !== null && $tokens[$i]->text === '&') {
            $i = $this->nextIndex($tokens, $i + 1);
        }

        return $i !== null && $tokens[$i]->is(\T_STRING) ? $tokens[$i]->text : null;
    }

    private function prev(array $tokens, int $at): ?\PhpToken
    {
        for ($i = $at - 1; $i >= 0; --$i) {
            if (!$tokens[$i]->isIgnorable()) {
                return $tokens[$i];
            }
        }

        return null;
    }

    private function nextIndex(array $tokens, int $at): ?int
    {
        $count = \count($tokens);
        for ($i = $at; $i < $count; ++$i) {
            if (!$tokens[$i]->isIgnorable()) {
                return $i;
            }
        }

        return null;
    }

    private function relative(string $file): string
    {
        $root = \rtrim(\str_replace('\\', '/', $this->root), '/');
        if (\str_starts_with($file, $root . '/')) {
            return \substr($file, \strlen($root) + 1);
        }

        return $file;
    }

    /** 单行最多回这么多字符：一行几 MB 的 base64 不该把响应撑爆 */
    private const int LINE_MAX = 400;

    /** 只读这么大的文件：超了就是"不该整读进来"，不是"读得慢" */
    private const int BYTES_MAX = 1_048_576;

    /**
     * 读某文件某行附近的一段源码。
     *
     * ## 为什么这里要自己判路径
     *
     * 调用方传进来的 `file` 来自**节点卡的 source 段**，而那个位置是
     * `ReflectionMethod::getFileName()` 的回声 —— 它可能指到仓库外（`vendor/`、
     * 系统级 PHP 扩展、用户临时脚本）。所以：只接受仓库内相对路径，`..` 一律拒，
     * 解析后的真实路径必须仍在 root 之内（挡符号链接），文件必须是普通文件。
     * 少了任何一条，这个接口就等于"读服务器任意文件"。
     *
     * @return array{found: bool, reason?: string, file?: string, line?: int,
     *     from?: int, to?: int, lines?: list<array{n: int, text: string, hit: bool}>}
     */
    public function snippet(string $file, int $line, int $radius = 12): array
    {
        $file = \str_replace('\\', '/', \trim($file));
        if ($file === '' || $line < 1) {
            return ['found' => false, 'reason' => 'bad-request'];
        }
        // 绝对路径与 `..` 都拒：`getFileName()` 给的是绝对路径，调用方该先用
        // `relative()` 转相对；还带着 `..` 就说明这个文件不在仓库里。
        if ($file[0] === '/' || \str_contains($file, '..') || \preg_match('#^[A-Za-z]:#', $file) === 1) {
            return ['found' => false, 'reason' => 'outside-root'];
        }

        $base = \realpath($this->root);
        $real = \realpath($this->root . '/' . $file);
        if ($base === false || $real === false || !\is_file($real)) {
            return ['found' => false, 'reason' => 'not-found'];
        }
        if (!\str_starts_with(\str_replace('\\', '/', $real), \str_replace('\\', '/', $base) . '/')) {
            return ['found' => false, 'reason' => 'outside-root'];
        }
        $size = @\filesize($real);
        if ($size === false || $size > self::BYTES_MAX) {
            return ['found' => false, 'reason' => 'too-large'];
        }

        $all = @\file($real, \FILE_IGNORE_NEW_LINES);
        if ($all === false) {
            return ['found' => false, 'reason' => 'not-found'];
        }
        $total = \count($all);
        if ($line > $total) {
            return ['found' => false, 'reason' => 'line-out-of-range', 'line' => $total];
        }

        $radius = \max(0, \min($radius, 200));
        $from = \max(1, $line - $radius);
        $to = \min($total, $line + $radius);

        $rows = [];
        for ($n = $from; $n <= $to; ++$n) {
            $text = $all[$n - 1];
            if (\strlen($text) > self::LINE_MAX) {
                $text = \substr($text, 0, self::LINE_MAX) . ' …';
            }
            $rows[] = ['n' => $n, 'text' => $text, 'hit' => $n === $line];
        }

        return ['found' => true, 'file' => $file, 'line' => $line, 'from' => $from, 'to' => $to, 'lines' => $rows];
    }
}
