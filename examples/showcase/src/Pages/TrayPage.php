<?php
declare(strict_types=1);

namespace App\Showcase\Pages;

use Drift\Widget\Page;
use App\Showcase\Pages\Base\ShowcasePage;
use Drift\Geometry\EdgeInsets;
use Drift\Routing\NavItem;
use Drift\Widget\BuildContext;
use Drift\Widget\Button;
use Drift\Widget\ButtonVariant;
use Drift\Widget\Card;
use Drift\Widget\Column;
use Drift\Widget\Environment;
use Drift\Widget\IconName;
use Drift\Widget\ScrollView;
use Drift\Widget\Snackbar;
use Drift\Widget\Text;
use Drift\Widget\TrayMenuItem;
use Drift\Widget\Widget;
use Drift\Widget\Wrap;

/**
 * 托盘与系统通知 —— `Tray` / `Notifier` 两个壳服务的唯一消费者。
 *
 * ★ 点击托盘图标由 `Application::onTrayActivated()` 收到事件（应用内弹一条
 *   Snackbar）：托盘是应用级的，事件不进命中链。
 * ★ 右键菜单走 `Environment::setTrayMenu()`：设了菜单后右键弹系统原生菜单，
 *   选中项调对应 `onSelect`（不再发 `context` 事件）；清空后回到 `context`。
 * ★ 两个端口分开：X11 上托盘（yad）与通知（notify-send）是两个助手；Win32 的
 *   通知气泡挂在托盘图标上，未装图标时由壳自动补一个默认图标。
 */
final class TrayPage extends ShowcasePage
{
    public static function route(): NavItem
    {
        return new NavItem(
            'tray',
            '托盘与系统通知',
            IconName::Bell,
            self::class,
            null,
        );
    }

    private string $trayStatus = '未操作';

    private string $notifyStatus = '尚未发送';

    private string $menuStatus = '未设置（右键仍发 context 激活事件）';

    private bool $quiet = false;

    public function __construct(private readonly Environment $env)
    {
    }

    public function build(BuildContext $ctx): Widget
    {
        return Card::make(ScrollView::make($this->body()))->paddingAll(0.0);
    }

    private function body(): Widget
    {
        return Column::make()->spacing(12.0)->padding(EdgeInsets::all(20.0))->children([
            Text::make('托盘与系统通知')->title(),
            Text::make('壳服务：托盘图标（`Tray`）+ 系统通知（`Notifier`）。'
                . '点击托盘图标会走事件队列回到 `Application::onTrayActivated()`，'
                . '应用内随即弹一条 Snackbar。')->caption(),

            $this->sectionBar('① 托盘图标 · Shell_NotifyIconW'),
            Card::make(Column::make()->spacing(10.0)->children([
                Wrap::make()->runSpacing(8.0)->spacing(8.0)->children([
                    Button::make('安装托盘（app）')
                        ->variant(ButtonVariant::Primary)
                        ->onPressed(fn () => $this->installTray('app')),
                    Button::make('安装托盘（info）')
                        ->variant(ButtonVariant::Flat)
                        ->onPressed(fn () => $this->installTray('info')),
                    Button::make('移除托盘')
                        ->variant(ButtonVariant::Flat)
                        ->onPressed(fn () => $this->removeTray()),
                ]),
                Text::make('最近一次结果：' . $this->trayStatus),
            ]))->paddingAll(12.0),

            $this->sectionBar('② 系统通知 · Notify'),
            Card::make(Column::make()->spacing(10.0)->children([
                Wrap::make()->runSpacing(8.0)->spacing(8.0)->children([
                    Button::make('发送 info 通知')
                        ->variant(ButtonVariant::Primary)
                        ->onPressed(fn () => $this->sendNotification('info')),
                    Button::make('发送 warn 通知')
                        ->variant(ButtonVariant::Flat)
                        ->onPressed(fn () => $this->sendNotification('warn')),
                    Button::make('发送 error 通知')
                        ->variant(ButtonVariant::Flat)
                        ->onPressed(fn () => $this->sendNotification('error')),
                ]),
                Text::make('最近一次结果：' . $this->notifyStatus),
            ]))->paddingAll(12.0),

            $this->sectionBar('③ 托盘右键菜单 · Environment::setTrayMenu'),
            Card::make(Column::make()->spacing(10.0)->children([
                Wrap::make()->runSpacing(8.0)->spacing(8.0)->children([
                    Button::make('设置托盘菜单')
                        ->variant(ButtonVariant::Primary)
                        ->onPressed(fn () => $this->applyTrayMenu()),
                    Button::make('清除托盘菜单')
                        ->variant(ButtonVariant::Flat)
                        ->onPressed(fn () => $this->clearTrayMenu()),
                ]),
                Text::make('最近一次结果：' . $this->menuStatus),
            ]))->paddingAll(12.0),

            Text::make('平台差异：X11 的通知走 `notify-send`（与 yad 托盘独立，不在时 '
                . '`notifier()` 为 null）；Win32 的气泡挂在托盘图标上，未装托盘时会先自动补一个'
                . '默认图标；macOS 两者仍是 null（M1 不做）。')->caption(),
        ]);
    }

    private function installTray(string $icon): void
    {
        $ok = $this->env->installTray('Drift 示例台', $icon);
        $this->setState(function () use ($icon, $ok): void {
            $this->trayStatus = $ok ? '已安装 / 更新（' . $icon . '）' : '安装失败（平台没有托盘服务或系统拒绝）';
        });
    }

    private function removeTray(): void
    {
        $this->env->removeTray();
        $this->setState(function (): void {
            $this->trayStatus = '已移除（幂等）';
        });
    }

    private function sendNotification(string $icon): void
    {
        $ok = $this->env->notify('Drift 示例台', '这是一条系统通知（' . $icon . '）', $icon);
        $this->setState(function () use ($icon, $ok): void {
            $this->notifyStatus = $ok ? '系统已受理（' . $icon . '）' : '未发出（平台没有通知服务或系统拒绝）';
        });
    }

    private function applyTrayMenu(): void
    {
        $ok = $this->env->setTrayMenu($this->menuItems());
        $this->setState(function () use ($ok): void {
            $this->menuStatus = $ok
                ? '已设置（右键托盘：显示提示 / 安静模式 / 发送通知 / 移除托盘）'
                : '设置失败（平台没有托盘菜单能力）';
        });
    }

    private function clearTrayMenu(): void
    {
        $ok = $this->env->setTrayMenu([]);
        $this->setState(function () use ($ok): void {
            $this->menuStatus = $ok ? '已清除（右键回到 context 激活事件）' : '清除失败';
        });
    }

    /** 安静模式切换后重设菜单，让勾选状态跟着变 */
    private function toggleQuiet(): void
    {
        $this->quiet = !$this->quiet;
        $this->applyTrayMenu();
    }

    /** @return list<TrayMenuItem> */
    private function menuItems(): array
    {
        return [
            TrayMenuItem::make('显示提示')->onSelect(function (): void {
                $this->env->showSnackbar(Snackbar::make('来自托盘菜单：显示提示'));
            }),
            TrayMenuItem::make('安静模式')->checked($this->quiet)->onSelect(fn () => $this->toggleQuiet()),
            TrayMenuItem::separator(),
            TrayMenuItem::make('发送 info 通知')->onSelect(fn () => $this->sendNotification('info')),
            TrayMenuItem::make('移除托盘')->onSelect(fn () => $this->removeTray()),
        ];
    }

    private function sectionBar(string $title): Widget
    {
        return Text::make($title)->heading();
    }
}
