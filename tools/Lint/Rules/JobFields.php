<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Rules;

use Drift\Dev\Lint\Diagnostic;
use Drift\Dev\Lint\Project;
use Drift\Dev\Lint\Rule;
use Drift\Dev\Lint\SourceFile;
use Drift\Dev\Lint\SourceQuery;

/**
 * `JobArgs::FIELDS` 必须逐项等于构造器参数名（G2）。
 *
 * ★ 为什么需要这条：`FIELDS` 是构造器参数表的**手抄镜像**，而 `fromArgs()` 按
 *   **位置**填参数（`new self(...$values)`，AOT 下按名还原零验证）。抄错一位的
 *   症状是"参数错位但类型都对" —— 运行期静默错值，没有任何东西会响。
 *   现有唯一守卫是 `JobArgs` 的反射测试，它只覆盖**声明了的** Job：新写的 Job
 *   在第一次跨进程派发前完全没人看。
 * ★ 为什么不用反射：AOT 下不可用（`JobArgs.php` 已写明），所以名单只能手写；
 *   能自动的是**校验**这一半。
 * ★ 报错带**正确的字面量**：这条规则的产出是"抄这一行"，不是"你抄错了"。
 */
final class JobFields implements Rule
{
    private const TRAIT = 'Drift\\App\\JobArgs';

    public function name(): string
    {
        return 'job-fields';
    }

    public function serves(): string
    {
        return 'G2';
    }

    public function summary(): string
    {
        return 'JobArgs 的 FIELDS 必须等于构造器参数名且同序 —— fromArgs 按位置填，抄错即静默错值';
    }

    public function check(Project $project): array
    {
        $found = [];
        foreach ($project->files() as $file) {
            foreach ($file->classes() as $class) {
                if (!\in_array(self::TRAIT, $class['traits'], true)) {
                    continue;
                }

                $line = $class['line'];
                $declared = self::fieldsOf($file, $class);
                $want = $class['ctorParams'];

                if ($declared === null) {
                    $found[] = new Diagnostic(
                        $this->name(),
                        Diagnostic::ERROR,
                        $file->path(),
                        $line,
                        $class['name'] . ' 用了 JobArgs 却没有 `private const array FIELDS = ' . self::literal($want) . ';`'
                        . ' —— trait 读 self::FIELDS 会 Fatal',
                    );
                    continue;
                }

                if ($declared['names'] === $want) {
                    continue;
                }

                $found[] = new Diagnostic(
                    $this->name(),
                    Diagnostic::ERROR,
                    $file->path(),
                    $declared['line'],
                    $class['name'] . ' 的 FIELDS 与构造器参数不一致 —— 应为 ' . self::literal($want)
                    . '，现在是 ' . self::literal($declared['names'])
                    . '（fromArgs 按位置填，错位即静默错值）',
                );
            }
        }

        return $found;
    }

    /** @param list<string> $names */
    private static function literal(array $names): string
    {
        return '[' . implode(', ', array_map(static fn (string $n): string => "'" . $n . "'", $names)) . ']';
    }

    /**
     * 读 `FIELDS` 的字面量数组。
     *
     * @param array<string, mixed> $class
     * @return null|array{names: list<string>, line: int} `null` = 没声明，或值不是字面量数组（不猜）
     */
    private static function fieldsOf(SourceFile $file, array $class): ?array
    {
        $tokens = $file->tokens();

        for ($i = $class['bodyStart']; $i < $class['bodyEnd']; ++$i) {
            $tok = $tokens[$i];
            if (!\is_array($tok) || $tok[0] !== T_CONST) {
                continue;
            }

            // 常量名是 `=` 之前**最后一个** T_STRING：`const array FIELDS` 里 `array` 也是 T_STRING
            $name = null;
            $eqI = null;
            for ($k = $i + 1; $k < $class['bodyEnd']; ++$k) {
                $t = $tokens[$k];
                if (\is_array($t) && $t[0] === T_STRING) {
                    $name = $t[1];
                    continue;
                }
                if ($t === '=') {
                    $eqI = $k;
                    break;
                }
                if ($t === ';') {
                    break;
                }
            }

            if ($eqI === null || $name === null || strtoupper($name) !== 'FIELDS') {
                continue;
            }

            $openI = SourceQuery::nextIndex($tokens, $eqI + 1);
            if ($openI === null || $tokens[$openI] !== '[') {
                return null; // 引用了常量 / 函数返回值 —— 静态读不到，不猜
            }
            $closeI = SourceQuery::matchBracket($tokens, $openI);
            if ($closeI === null) {
                return null;
            }

            $names = [];
            for ($k = $openI + 1; $k < $closeI; ++$k) {
                $t = $tokens[$k];
                if (\is_array($t) && $t[0] === T_CONSTANT_ENCAPSED_STRING) {
                    $names[] = substr($t[1], 1, -1);
                }
            }

            return ['names' => $names, 'line' => $tok[2]];
        }

        return null;
    }
}
