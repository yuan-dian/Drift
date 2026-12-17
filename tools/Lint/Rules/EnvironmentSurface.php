<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Rules;

use Drift\Dev\Lint\Diagnostic;
use Drift\Dev\Lint\Project;
use Drift\Dev\Lint\RepoScope;
use Drift\Dev\Lint\Rule;
use Drift\Dev\Lint\SourceFile;
use Drift\Dev\Lint\SourceQuery;

/**
 * `Environment` 契约 / `AppEnvironment` 实现 / `Application` 门面的签名对账。
 *
 * ★ 同一能力有两三个入口（控件侧接口、实现类、应用侧同名转发），改签名只改一处
 *   不会报错：PHP 只约束「实现类 implements 接口」的类型兼容，不管参数名，也不管
 *   `Application` 上那个同名方法（它不 implements 接口）。两边各写各的，调用方按
 *   另一处签名传参才在运行期炸（与 A187 同形状）。
 * ★ 判据两条：
 *   ① `Environment` 的每个方法在 `AppEnvironment` 有同签名 public 方法（参数名也算 ——
 *      PHP 8 命名参数让名字进契约）；
 *   ② `Environment` ∩ `Application` 的同名方法签名必须一致（应用侧允许只转发子集，
 *      不要求 `Application` 全量实现）。
 * ★ 盲区：改名只改一处会让交集消失而不响；类型里的相对名按原文比、不解析 use 别名。
 */
final class EnvironmentSurface implements Rule, RepoScope
{
    private const CONTRACT = 'Drift\Widget\Environment';
    private const IMPL = 'Drift\App\AppEnvironment';
    private const FACADE = 'Drift\App\Application';

    public function name(): string
    {
        return 'environment-surface';
    }

    public function serves(): string
    {
        return 'A17';
    }

    public function summary(): string
    {
        return 'Environment 契约与 AppEnvironment / Application 同名方法签名必须一致';
    }

    public function check(Project $project): array
    {
        $decls = $this->locate($project);
        $contract = $decls[self::CONTRACT] ?? null;
        if ($contract === null) {
            return [];   // 这个世界没有 Environment 契约（如应用工程）
        }

        $env = $this->signatures($contract['file'], $contract['class']);
        $found = [];

        $impl = $decls[self::IMPL] ?? null;
        if ($impl === null) {
            $found[] = new Diagnostic(
                $this->name(),
                Diagnostic::ERROR,
                $contract['file']->path(),
                $contract['class']['line'],
                \sprintf('找不到 %s —— Environment 契约没有实现类', self::IMPL),
            );
        } else {
            if (!\in_array(self::CONTRACT, $impl['class']['implements'], true)) {
                $found[] = new Diagnostic(
                    $this->name(),
                    Diagnostic::ERROR,
                    $impl['file']->path(),
                    $impl['class']['line'],
                    \sprintf('%s 没有 implements %s', self::IMPL, self::CONTRACT),
                );
            }

            $implSig = $this->signatures($impl['file'], $impl['class']);
            foreach ($env as $key => $method) {
                $actual = $implSig[$key] ?? null;
                if ($actual === null) {
                    $found[] = new Diagnostic(
                        $this->name(),
                        Diagnostic::ERROR,
                        $impl['file']->path(),
                        $impl['class']['line'],
                        \sprintf(
                            '%s 缺 %s::%s()（契约要求实现）',
                            self::IMPL,
                            self::CONTRACT,
                            $method['name'],
                        ),
                    );
                    continue;
                }
                if ($actual['signature'] !== $method['signature']) {
                    $found[] = new Diagnostic(
                        $this->name(),
                        Diagnostic::ERROR,
                        $impl['file']->path(),
                        $actual['line'],
                        \sprintf(
                            '%s::%s() 与 %s 签名不一致：契约 %s / 实现 %s',
                            self::IMPL,
                            $actual['name'],
                            self::CONTRACT,
                            $method['signature'],
                            $actual['signature'],
                        ),
                    );
                }
            }
        }

        $facade = $decls[self::FACADE] ?? null;
        if ($facade !== null) {
            $facadeSig = $this->signatures($facade['file'], $facade['class']);
            foreach ($env as $key => $method) {
                $actual = $facadeSig[$key] ?? null;
                if ($actual === null || $actual['signature'] === $method['signature']) {
                    continue;
                }
                $found[] = new Diagnostic(
                    $this->name(),
                    Diagnostic::ERROR,
                    $facade['file']->path(),
                    $actual['line'],
                    \sprintf(
                        '%s::%s() 与 %s 同名但签名不一致：契约 %s / 门面 %s',
                        self::FACADE,
                        $actual['name'],
                        self::CONTRACT,
                        $method['signature'],
                        $actual['signature'],
                    ),
                );
            }
        }

        return $found;
    }

    /**
     * 三个 FQN 的声明位置（文件 + `SourceQuery::classes()` 条目）。
     *
     * @return array<string, array{file: SourceFile, class: array<string, mixed>}>
     */
    private function locate(Project $project): array
    {
        $wanted = [self::CONTRACT => true, self::IMPL => true, self::FACADE => true];
        $out = [];

        foreach ($project->world() as $file) {
            foreach ($file->classes() as $class) {
                if (isset($wanted[$class['fqn']]) && !isset($out[$class['fqn']])) {
                    $out[$class['fqn']] = ['file' => $file, 'class' => $class];
                }
            }
        }

        return $out;
    }

    /**
     * 类体顶层 public 方法 => 归一化签名（名字、参数表、返回类型）。
     *
     * 归一化只去空白 / 注释：类型与默认值按原文比（当前三处都写全限定名或内建类型）。
     *
     * @param array<string, mixed> $class
     * @return array<string, array{name: string, signature: string, line: int}>
     */
    private function signatures(SourceFile $file, array $class): array
    {
        $tokens = $file->tokens();
        $out = [];
        $end = \min((int) $class['bodyEnd'], \count($tokens) - 1);
        $depth = 0;

        for ($i = (int) $class['bodyStart'] + 1; $i < $end; ++$i) {
            $tok = $tokens[$i];
            if ($tok === '{' || (\is_array($tok) && \in_array($tok[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                ++$depth;
                continue;
            }
            if ($tok === '}') {
                --$depth;
                continue;
            }
            if ($depth !== 0 || !\is_array($tok) || $tok[0] !== T_FUNCTION) {
                continue;
            }
            if (!$this->isPublic($tokens, $i)) {
                continue;
            }

            $nameI = SourceQuery::nextIndex($tokens, $i + 1);
            if ($nameI !== null && $tokens[$nameI] === '&') {
                $nameI = SourceQuery::nextIndex($tokens, $nameI + 1);
            }
            if ($nameI === null || !\is_array($tokens[$nameI]) || $tokens[$nameI][0] !== T_STRING) {
                continue;
            }
            $open = SourceQuery::nextIndex($tokens, $nameI + 1);
            if ($open === null || $tokens[$open] !== '(') {
                continue;
            }
            $close = SourceQuery::matchBracket($tokens, $open);
            if ($close === null) {
                continue;
            }

            $name = $tokens[$nameI][1];
            $params = self::normalize($tokens, $open + 1, $close - 1);
            $tail = $close + 1;
            $returns = '';
            for ($j = $close + 1; $j < $end; ++$j) {
                if ($tokens[$j] === '{' || $tokens[$j] === ';') {
                    $returns = self::normalize($tokens, $tail, $j - 1);
                    break;
                }
            }

            $out[\strtolower($name)] = [
                'name' => $name,
                'signature' => $name . '(' . $params . ')' . $returns,
                'line' => $tok[2],
            ];
        }

        return $out;
    }

    /** @param list<mixed> $tokens */
    private function isPublic(array $tokens, int $functionI): bool
    {
        for ($j = SourceQuery::prevIndex($tokens, $functionI - 1); $j !== null; $j = SourceQuery::prevIndex($tokens, $j - 1)) {
            $tok = $tokens[$j];
            if (!\is_array($tok)) {
                return true;   // 撞到 `;` / `{` / `}` 等边界 ⇒ 没写可见性 = public
            }
            if ($tok[0] === T_PRIVATE || $tok[0] === T_PROTECTED) {
                return false;
            }
            if ($tok[0] === T_PUBLIC) {
                return true;
            }
            if (!\in_array($tok[0], [T_STATIC, T_FINAL, T_ABSTRACT], true)) {
                return true;   // 其他 token 说明边界已到
            }
        }

        return true;
    }

    /** @param list<mixed> $tokens */
    private static function normalize(array $tokens, int $from, int $to): string
    {
        $out = '';
        for ($i = $from; $i <= $to; ++$i) {
            $tok = $tokens[$i];
            if (\is_string($tok)) {
                $out .= $tok;
                continue;
            }
            if (\in_array($tok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $out .= $tok[1];
        }

        return $out;
    }
}
