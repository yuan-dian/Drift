<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Input\SemanticsRole;
use Drift\Text\TextInputFormatter;
use Drift\Widget\Semantics\SemanticsValueEditable;
use Drift\Widget\Traits\TextInputConfig;

/**
 * 单行输入框。
 *
 * ★ 受控：`value()` 是唯一文本来源，`onChanged()` 是唯一写回出口；
 *   不提供控制器对象。
 * ★ 它自己不是盒：有编辑态 ⇒ `StatefulWidget`，而 `StatefulWidget` 不产盒。
 *   盒由 `TextFieldBox` 造、渲染态由 `TextFieldState` 持。
 * ★ 剪贴板与指针框选由 `Application` 的编辑命令环处理 —— `State` 拿不到平台，
 *   环在加速键之前，门控不满足整族回落（没有剪贴板时它们不是死键）。
 *
 * @api
 */
final class TextField extends StatefulWidget implements SemanticsValueEditable
{
    use TextInputConfig;

    private string $value = '';
    private ?string $label = null;
    private string $placeholder = '';
    private string $error = '';
    private string $helper = '';
    private ?int $maxLength = null;
    private bool $obscure = false;
    private array $formatters = [];
    private ?\Closure $onChanged = null;
    private ?\Closure $onSubmitted = null;

    public function __construct()
    {
        parent::__construct();
        $this->markFocusable();
        $this->semantics(SemanticsRole::TextField);
        // 不声明 `Ctrl+A/Z/Y` 归我：焦点链在加速键之前，编辑键认得就吃、
        // 认不得落给加速键。`claimKeys()` 列不全，也表达不了"只在编辑时抢"。
    }

    /** 唯一入口 —— 必填项由链式给 */
    public static function make(): self
    {
        return new self();
    }

    /**
     * 错误消息（空串 = 无错误）。非空 ⇒ 描边转 `Danger` + 下方红字，并抢占 `helper()` 的位置。
     *
     * ★ 受控：只显示应用给的那句，不自己跑校验（规则属业务状态）。
     */
    public function error(string $message): static
    {
        $this->mutate();
        $this->error = $message;

        return $this;
    }

    /** 辅助说明（空串 = 不显示）；有 `error()` 时让位 */
    public function helper(string $text): static
    {
        $this->mutate();
        $this->helper = $text;

        return $this;
    }

    /** 输入长度上限（码位）；`null` = 不限。只截键盘 / IME / 粘贴，不改外部 `value()` */
    public function maxLength(?int $max): static
    {
        $this->mutate();
        $this->maxLength = $max;

        return $this;
    }

    /**
     * 遮蔽显示（密码框）。只换绘制串，语义 `Value` 仍是原文 —— 读屏 / 自动化
     * 需要真值，屏幕需要圆点，两者不是同一份数据。
     */
    public function obscureText(bool $on = true): static
    {
        $this->mutate();
        $this->obscure = $on;

        return $this;
    }

    public function obscureValue(): bool
    {
        return $this->obscure;
    }

    /**
     * 输入格式化器（按顺序执行）。只作用于用户键入 / 粘贴 / IME 提交，
     * 不改外部 `value()`，也不改撤销栈里的历史文本。
     */
    public function inputFormatters(TextInputFormatter ...$formatters): static
    {
        $this->mutate();
        $this->formatters = \array_values($formatters);

        return $this;
    }

    /** @return list<TextInputFormatter> */
    public function formatters(): array
    {
        return $this->formatters;
    }

    public function errorText(): string
    {
        return $this->error;
    }

    public function helperText(): string
    {
        return $this->helper;
    }

    public function maxLengthValue(): ?int
    {
        return $this->maxLength;
    }

    public function createState(): State
    {
        return new TextFieldState();
    }
}
