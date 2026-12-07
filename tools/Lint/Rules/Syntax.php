<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Rules;

use Drift\Dev\Lint\Diagnostic;
use Drift\Dev\Lint\Project;
use Drift\Dev\Lint\Rule;

/**
 * 输入得先是 PHP。
 *
 * ★ 这不是风格规则，是其余每条规则的**前提**：`token_get_all()` 默认只做词法，
 *   语法错误在 token 层看不见 —— 一个根本不解析的文件会让所有规则在空 token 上
 *   静默跳过，整仓照样报「0 error」。
 * ★ 2026-12-06 真事故：`AsyncView` 里写了 `static fn ($v) use ($r): Widget =>`（箭头
 *   函数不能带 `use`）。`lint` 全绿、`verify --fast` 的 lint 项也绿，直到跑 unit 才
 *   吐 `ParseError`、feature 4 error 1 failure。
 *
 * 判据落在 `SourceFile` 构造期（`TOKEN_PARSE`），这里只把结果转成诊断。
 */
final class Syntax implements Rule
{
    public function name(): string
    {
        return 'syntax';
    }

    public function serves(): string
    {
        return 'G1';
    }

    public function summary(): string
    {
        return '文件必须能解析（token_get_all + TOKEN_PARSE）';
    }

    /** @return list<Diagnostic> */
    public function check(Project $project): array
    {
        $out = [];

        foreach ($project->files() as $file) {
            $error = $file->syntaxError();
            if ($error === null) {
                continue;
            }

            $out[] = new Diagnostic(
                $this->name(),
                Diagnostic::ERROR,
                $file->path(),
                $file->syntaxLine(),
                $error,
            );
        }

        return $out;
    }
}
