<?php
declare(strict_types=1);

/**
 * @internal 夹具：**故意不解析** —— 箭头函数不能带 `use`（自动捕获）。
 *
 * 本文件不该被任何东西 `require`；它只喂 `syntax` 规则。其余规则在
 * `SourceFile` 构造期就因 `ParseError` 拿到空 token 而静默跳过 —— 那正是这条规则存在的理由。
 *
 * 这个形状不是编的：2026-12-06 在 `AsyncView` 里原样写过一次，lint 全绿，
 * 直到跑 unit 才吐 `ParseError`。
 */
static fn (int $x) use ($y): int => $x;
