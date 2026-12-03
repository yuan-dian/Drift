<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Input\KeyEvent;
use Drift\Geometry\FlexAlign;

/**
 * 选项面板的**内容**（`Select` / `ComboBox` 共用）。`OptionPanel` 管外壳，这里管内容。
 *
 * 共用的是四件"看着像细节、改了会漂"的事：三态行与选项行互斥、整行可点、
 * 高亮用 `Primary` 底（键盘与鼠标看到同一个东西）、焦点在行上时按键转发回控件自己。
 *
 * @internal 只给选项类控件用
 */
final class OptionList
{
    /**
     * @param list<Option> $options 要画的选项（`ComboBox` 传**已过滤**的那批）
     * @param int|null $highlight 高亮下标；`null` = 不标高亮
     * @param string $emptyText 选项为 `[]` 时的兜底文案。应用声明了空态就走三态行，
     *        不到这里 —— "没配选项"与"没匹配上"不是一句话
     * @param \Closure(Option): void $onCommit 点中某一行
     * @param \Closure(KeyEvent): bool $onKey 焦点在行上时转发（`true` = 吃掉）
     */
    public static function content(
        array $options,
        OptionStatus $status,
        string $emptyText,
        ?int $highlight,
        \Closure $onCommit,
        \Closure $onKey,
    ): Widget {
        $rows = [];
        $statusRow = $status->row();

        if ($statusRow !== null) {
            $rows[] = $statusRow;
        } else {
            foreach ($options as $index => $option) {
                $rows[] = Button::make($option->label)
                    ->variant($index === $highlight ? ButtonVariant::Primary : ButtonVariant::Flat)
                    ->onPressed(function () use ($option, $onCommit): void {
                        $onCommit($option);
                    });
            }

            if ($rows === []) {
                $rows[] = Text::make($emptyText)->caption();
            }
        }

        // `cross(Stretch)`：面板给内容有界宽 ⇒ 整行可点、高亮横贯。
        return Column::make()
            ->cross(FlexAlign::Stretch)
            ->children($rows)
            // 两个形参写全：AOT 校验实参个数（lint `callback-arity` 守）。
            ->keyboard(function (KeyEvent $event, Element $self) use ($onKey): bool {
                return $onKey($event);
            });
    }
}
