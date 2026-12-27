<?php
declare(strict_types=1);

namespace App\Showcase\Routes;

/**
 * AOT 导航清单，由 `php tools/gen-route-manifest.php <app>` 生成。
 * 新增页先写 `public static function route(): NavItem` 再跑生成器；
 * 手工改会在 `verify` 的 sceneset step 报红。
 *
 * @internal 静态可达入口 + 量具专用
 */
final class RouteManifest
{
    /** @var list<class-string> */
    public const array CLASSES = [
        \App\Showcase\Pages\LayoutPage::class,
        \App\Showcase\Pages\TextPage::class,
        \App\Showcase\Pages\ButtonsPage::class,
        \App\Showcase\Pages\FormPage::class,
        \App\Showcase\Pages\ListPage::class,
        \App\Showcase\Pages\BigListPage::class,
        \App\Showcase\Pages\CustomPaintPage::class,
        \App\Showcase\Pages\FeedbackPage::class,
        \App\Showcase\Pages\MotionPage::class,
        \App\Showcase\Pages\ReactivePage::class,
        \App\Showcase\Pages\SegmentedPage::class,
        \App\Showcase\Pages\ImagePage::class,
        \App\Showcase\Pages\SliderPage::class,
        \App\Showcase\Pages\TooltipPage::class,
        \App\Showcase\Pages\SnackbarPage::class,
        \App\Showcase\Pages\SelectPage::class,
        \App\Showcase\Pages\ComboBoxPage::class,
        \App\Showcase\Pages\GridPage::class,
        \App\Showcase\Pages\AspectPage::class,
        \App\Showcase\Pages\RichTextPage::class,
        \App\Showcase\Pages\LogPage::class,
        \App\Showcase\Pages\IconPage::class,
        \App\Showcase\Pages\GlassPage::class,
        \App\Showcase\Pages\TablePage::class,
        \App\Showcase\Pages\TreePage::class,
        \App\Showcase\Pages\CalendarPage::class,
        \App\Showcase\Pages\PickerPage::class,
        \App\Showcase\Pages\DisabledPage::class,
        \App\Showcase\Pages\TransformPage::class,
        \App\Showcase\Pages\AlignPage::class,
        \App\Showcase\Pages\DialogPage::class,
        \App\Showcase\Pages\DropPage::class,
        \App\Showcase\Pages\AsyncTablePage::class,
        \App\Showcase\Pages\LoadMorePage::class,
        \App\Showcase\Pages\ConcurrentFetchPage::class,
        \App\Showcase\Pages\TrayPage::class,
    ];

    /** @return list<\Drift\Routing\NavItem> */
    public static function entries(): array
    {
        return [
            \App\Showcase\Pages\LayoutPage::route(),
            \App\Showcase\Pages\TextPage::route(),
            \App\Showcase\Pages\ButtonsPage::route(),
            \App\Showcase\Pages\FormPage::route(),
            \App\Showcase\Pages\ListPage::route(),
            \App\Showcase\Pages\BigListPage::route(),
            \App\Showcase\Pages\CustomPaintPage::route(),
            \App\Showcase\Pages\FeedbackPage::route(),
            \App\Showcase\Pages\MotionPage::route(),
            \App\Showcase\Pages\ReactivePage::route(),
            \App\Showcase\Pages\SegmentedPage::route(),
            \App\Showcase\Pages\ImagePage::route(),
            \App\Showcase\Pages\SliderPage::route(),
            \App\Showcase\Pages\TooltipPage::route(),
            \App\Showcase\Pages\SnackbarPage::route(),
            \App\Showcase\Pages\SelectPage::route(),
            \App\Showcase\Pages\ComboBoxPage::route(),
            \App\Showcase\Pages\GridPage::route(),
            \App\Showcase\Pages\AspectPage::route(),
            \App\Showcase\Pages\RichTextPage::route(),
            \App\Showcase\Pages\LogPage::route(),
            \App\Showcase\Pages\IconPage::route(),
            \App\Showcase\Pages\GlassPage::route(),
            \App\Showcase\Pages\TablePage::route(),
            \App\Showcase\Pages\TreePage::route(),
            \App\Showcase\Pages\CalendarPage::route(),
            \App\Showcase\Pages\PickerPage::route(),
            \App\Showcase\Pages\DisabledPage::route(),
            \App\Showcase\Pages\TransformPage::route(),
            \App\Showcase\Pages\AlignPage::route(),
            \App\Showcase\Pages\DialogPage::route(),
            \App\Showcase\Pages\DropPage::route(),
            \App\Showcase\Pages\AsyncTablePage::route(),
            \App\Showcase\Pages\LoadMorePage::route(),
            \App\Showcase\Pages\ConcurrentFetchPage::route(),
            \App\Showcase\Pages\TrayPage::route(),
        ];
    }
}
