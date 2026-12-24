<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Platform;

use Drift\Dev\Smoke\App\EditApplication;
use Drift\Dev\Smoke\App\FakeClipboard;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Platform\Clipboard;
use Drift\Platform\Macos\MacosClipboard;
use Drift\Platform\Win32\Win32Clipboard;
use Drift\Platform\X11\X11Clipboard;
use Drift\Widget\Table\Table;

/**
 * 多格式剪贴板：端口形状（formats/has/read/write）、门面投影、表格 TSV→HTML，
 * 以及三端桥接线锚点。
 *
 * ★ 三端 PHP 实现经 `tools/fakes/*` 的内存替身驱动；真桥行为（CF_HTML header、
 *   `NSPasteboardTypeHTML`、xclip text/html）由源码锚点 + 平台探针兜住。
 */
final class ClipboardFormatTest extends SmokeTestCase
{
    private function fresh(): void
    {
        \winLoopReset();
        \x11FakeReset();
        \macosFakeReset();
    }

    public function testWin32ClipboardRoundTripsMultipleFormats(): void
    {
        $this->fresh();
        $clip = new Win32Clipboard();
        check('剪贴板 · Win32 初始为空', $clip->formats() === [] && !$clip->has(Clipboard::TEXT) && $clip->read(Clipboard::TEXT) === '');

        check(
            '剪贴板 · Win32 一次写纯文本 + HTML ⇒ true 且两格式都可读',
            $clip->write([Clipboard::TEXT => '你好', Clipboard::HTML => '<b>你好</b>']) === true
                && $clip->formats() === [Clipboard::TEXT, Clipboard::HTML]
                && $clip->has('TEXT/PLAIN')   // 大小写不敏感
                && $clip->read(Clipboard::TEXT) === '你好'
                && $clip->read(Clipboard::HTML) === '<b>你好</b>',
            \json_encode($clip->formats()),
        );

        check(
            '剪贴板 · Win32 覆盖写只给 HTML ⇒ 纯文本被清掉（一次复制覆盖旧内容）',
            $clip->write([Clipboard::HTML => '<i>h</i>']) === true
                && $clip->formats() === [Clipboard::HTML]
                && $clip->read(Clipboard::TEXT) === ''
                && $clip->read(Clipboard::HTML) === '<i>h</i>',
        );

        check(
            '剪贴板 · Win32 不认识的格式全忽略 ⇒ false 且旧内容保留',
            $clip->write(['image/png' => 'raw']) === false && $clip->read(Clipboard::HTML) === '<i>h</i>',
        );
        check('剪贴板 · Win32 空数组 ⇒ false', $clip->write([]) === false);

        check(
            '剪贴板 · Win32 写空串 ⇒ 格式仍在、read 空串（空内容不是没有）',
            $clip->write([Clipboard::TEXT => '']) === true
                && $clip->formats() === [Clipboard::TEXT]
                && $clip->has(Clipboard::TEXT) === true
                && $clip->read(Clipboard::TEXT) === '',
            \json_encode($clip->formats()),
        );

        $this->flushChecks();
    }

    public function testMacosClipboardRoundTripsMultipleFormats(): void
    {
        $this->fresh();
        $clip = new MacosClipboard();

        check(
            '剪贴板 · macOS 双写 ⇒ 两格式都可读并可枚举',
            $clip->write([Clipboard::TEXT => 't', Clipboard::HTML => '<b>m</b>']) === true
                && $clip->formats() === [Clipboard::TEXT, Clipboard::HTML]
                && $clip->has(Clipboard::HTML)
                && $clip->read(Clipboard::TEXT) === 't'
                && $clip->read(Clipboard::HTML) === '<b>m</b>',
        );
        check(
            '剪贴板 · macOS 未知格式 ⇒ 读空串、has false',
            $clip->has('image/png') === false && $clip->read('image/png') === '',
        );
        check(
            '剪贴板 · macOS 写空 HTML ⇒ 格式仍在、read 空串（空内容不是没有）',
            $clip->write([Clipboard::HTML => '']) === true
                && $clip->formats() === [Clipboard::HTML]
                && $clip->has(Clipboard::HTML) === true
                && $clip->read(Clipboard::HTML) === '',
        );

        $this->flushChecks();
    }

    public function testX11ClipboardWritesOnlyPlainText(): void
    {
        $this->fresh();
        $clip = new X11Clipboard();

        check(
            '剪贴板 · X11 双写 ⇒ 只落地 text/plain（xclip 单 target 退化）',
            $clip->write([Clipboard::TEXT => 'p', Clipboard::HTML => '<b>x</b>']) === true
                && $clip->formats() === [Clipboard::TEXT]
                && $clip->read(Clipboard::TEXT) === 'p'
                && $clip->read(Clipboard::HTML) === '',
        );
        check(
            '剪贴板 · X11 只给 HTML ⇒ false（写不进）',
            $clip->write([Clipboard::HTML => '<b>x</b>']) === false && $clip->read(Clipboard::TEXT) === 'p',
        );
        check(
            '剪贴板 · X11 写空串 ⇒ true 且格式仍在（空内容不是没有）',
            $clip->write([Clipboard::TEXT => '']) === true
                && $clip->formats() === [Clipboard::TEXT]
                && $clip->has(Clipboard::TEXT) === true
                && $clip->read(Clipboard::TEXT) === '',
        );
        // 外部 owner 提供 text/html（xclip 只是 requestor）：枚举与按格式读都要通。
        $GLOBALS['DRIFT_FAKE_X11_CLIPBOARD'] = [Clipboard::TEXT => 'p', Clipboard::HTML => '<b>ext</b>'];
        check(
            '剪贴板 · X11 读外部 owner 的 text/html（TARGETS 含两格式）',
            $clip->formats() === [Clipboard::TEXT, Clipboard::HTML]
                && $clip->has(Clipboard::HTML)
                && $clip->read(Clipboard::HTML) === '<b>ext</b>'
                && $clip->read(Clipboard::TEXT) === 'p',
            \json_encode($clip->formats()),
        );

        $this->flushChecks();
    }

    public function testEnvironmentFacadeProjectsFormatsAsValues(): void
    {
        $clip = new FakeClipboard();
        $app = new EditApplication();
        $app->clip = $clip;
        $env = $app->environment();

        check(
            '剪贴板 · 门面 setClipboard 联合写两格式 ⇒ 两端读回一致',
            $env->setClipboard([Clipboard::TEXT => 'plain', Clipboard::HTML => '<b>html</b>']) === true
                && $env->clipboardRead(Clipboard::HTML) === '<b>html</b>'
                && $env->clipboardText() === 'plain'
                && $env->hasClipboardText() === true
                && \in_array(Clipboard::TEXT, $env->clipboardFormats(), true)
                && \in_array(Clipboard::HTML, $env->clipboardFormats(), true),
        );
        check(
            '剪贴板 · 门面 clipboardRead 无该格式 ⇒ null（不是空串）',
            $env->clipboardRead('image/png') === null,
        );
        $env->setClipboardText('只有纯文本');
        check(
            '剪贴板 · 门面 setClipboardText 覆盖先前多格式 ⇒ HTML 消失',
            $env->clipboardText() === '只有纯文本'
                && $env->clipboardRead(Clipboard::HTML) === null
                && $env->clipboardFormats() === [Clipboard::TEXT],
        );
        check(
            '剪贴板 · 门面写空纯文本 ⇒ clipboardRead 空串而非 null（空内容不是没有）',
            $env->setClipboard([Clipboard::TEXT => '']) === true
                && $env->clipboardRead(Clipboard::TEXT) === ''
                && $env->hasClipboardText() === true
                && $env->clipboardFormats() === [Clipboard::TEXT],
        );

        $this->flushChecks();
    }

    public function testTableTsvToHtmlEscapesCells(): void
    {
        check(
            '剪贴板 · Table::tsvToHtml 行列成表',
            Table::tsvToHtml("甲\t乙\n丙\t丁")
                === '<table><tr><td>甲</td><td>乙</td></tr><tr><td>丙</td><td>丁</td></tr></table>',
        );
        check(
            '剪贴板 · Table::tsvToHtml 转义 HTML 特殊字符并归一 CRLF',
            Table::tsvToHtml("a<b\tc&\r\n\"q\"")
                === '<table><tr><td>a&lt;b</td><td>c&amp;</td></tr><tr><td>&quot;q&quot;</td></tr></table>',
        );
        check('剪贴板 · Table::tsvToHtml 空串 ⇒ 空串', Table::tsvToHtml('') === '');
        check(
            '剪贴板 · Table::tsvToHtml 尾随换行不产生幽灵行、孤立 CR 当换行',
            Table::tsvToHtml("甲\t乙\r\n丙\t丁\r\n")
                === '<table><tr><td>甲</td><td>乙</td></tr><tr><td>丙</td><td>丁</td></tr></table>'
                && Table::tsvToHtml("a\rb")
                    === '<table><tr><td>a</td></tr><tr><td>b</td></tr></table>'
                && Table::tsvToHtml("\n") === '',
        );

        $this->flushChecks();
    }

    public function testBridgeStubsAndImplementationsAreWired(): void
    {
        $root = \dirname(__DIR__, 3);
        $win32Stub = (string) \file_get_contents($root . '/cpp-src/win32/drift_win32.stub.php');
        $macStub = (string) \file_get_contents($root . '/cpp-src/macos/drift_macos.stub.php');
        $x11Stub = (string) \file_get_contents($root . '/cpp-src/x11/drift_x11.stub.php');
        $win32Cc = (string) \file_get_contents($root . '/cpp-src/win32/clipboard.cc');
        $macMm = (string) \file_get_contents($root . '/cpp-src/macos/drift_macos.mm');
        $x11Cc = (string) \file_get_contents($root . '/cpp-src/x11/clipboard.cc');

        $anchors = [
            [$win32Stub, 'function drift_win_clipboard_formats(): array', 'win32 stub 缺 formats'],
            [$win32Stub, 'function drift_win_clipboard_read_format(string $format): string', 'win32 stub 缺 read_format'],
            [$win32Stub, 'function drift_win_clipboard_write_formats(array $formats): bool', 'win32 stub 缺 write_formats'],
            [$macStub, 'function drift_macos_clipboard_formats(): array', 'macOS stub 缺 formats'],
            [$macStub, 'function drift_macos_clipboard_read_format(string $format): string', 'macOS stub 缺 read_format'],
            [$macStub, 'function drift_macos_clipboard_write_formats(array $formats): bool', 'macOS stub 缺 write_formats'],
            [$x11Stub, 'function drift_x11_clipboard_formats(): array', 'X11 stub 缺 formats'],
            [$x11Stub, 'function drift_x11_clipboard_read_format(string $format): string', 'X11 stub 缺 read_format'],
            [$x11Stub, 'function drift_x11_clipboard_write_formats(array $formats): bool', 'X11 stub 缺 write_formats'],
            // Win32：注册 HTML Format + CF_HTML 头字段 + 片段解析
            [$win32Cc, 'RegisterClipboardFormatW(L"HTML Format")', 'Win32 没注册 HTML Format 剪贴板格式'],
            [$win32Cc, 'StartFragment:%010llu', 'Win32 写 CF_HTML 缺 StartFragment 偏移头'],
            [$win32Cc, 'EndFragment:%010llu', 'Win32 写 CF_HTML 缺 EndFragment 偏移头'],
            [$win32Cc, '"StartFragment:"', 'Win32 读 CF_HTML 没按 StartFragment 剥头'],
            // macOS：NSPasteboardTypeHTML
            [$macMm, 'NSPasteboardTypeHTML', 'macOS 没接 NSPasteboardTypeHTML'],
            // X11：读 text/html target + 文本 target 白名单 + 写透传 xclip 退出码
            [$x11Cc, 'targetListed(targets, "text/html")', 'X11 读没接 text/html target'],
            [$x11Cc, 'kTextTargets', 'X11 文本 target 白名单缺失'],
            [$x11Cc, 'firstTextTarget(clipboardTargets())', 'X11 读没按 TARGETS 选 target'],
            [$x11Cc, 'return runXclip(argv, text, nullptr, kClipTimeoutMs) == 0', 'X11 写没透传 xclip 退出码'],
        ];
        $missing = [];
        foreach ($anchors as [$text, $needle, $label]) {
            if (!\str_contains($text, $needle)) {
                $missing[] = $label . '（' . $needle . '）';
            }
        }
        check('剪贴板 · 三端桥与 stub 接线锚点齐全', $missing === [], \implode('; ', $missing));

        $this->flushChecks();
    }
}
