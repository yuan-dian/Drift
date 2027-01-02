/**
 * Drift 的 macOS 桥（AppKit + CoreGraphics + ImageIO）。
 *
 * 设计口径与 win32 / x11 两套桥一致：**只做壳该做的四件事** ——
 * 建窗 / 泵事件 / 贴一帧像素 / 单调时钟；界面全部由 PHP 自绘。
 *
 * ★ 句柄不是指针：`int` 是桥内部自增 id，映射到 NSWindow。64 位指针截成 int
 *   在真机上会撞句柄，且 PHP 侧不该看见指针。
 * ★ 事件先转成命名结构再入队，`wait()` 只取不派发（与 X11 同序：真事件 > IO 唤醒）。
 * ★ 渲染走 CPU 软光栅（RasterCanvas）：M1 不链 Skia，避免 macOS 侧还要一份
 *   Skia 预编译包；`present()` 收整块 RGBA，一次跨边界。
 * ★ 坐标口径：ABI 边界一律**物理像素**（与 win32 / x11 同口径）。AppKit 的
 *   `bounds` / `frame` / 事件坐标都是点，故进出各乘或除一次 `backingScaleFactor`。
 * ★ 托盘走 `NSStatusItem + NSMenu`：进程级状态栏项，关窗后仍在；菜单数据来自
 *   PHP 的五键标量数组，选中项按 `id` 回灌，与 Win32 同一套事件协议。
 * ★ 原生对话框（`NSOpenPanel` / `NSSavePanel` / `NSAlert`）、系统通知
 *   （`UNUserNotificationCenter`）、屏幕枚举、单实例唤起与文件拖放都走桥；
 *   NSAccessibility 语义桥已接（代理元素，真机未验）；IME 的 surrounding / 替换范围仍有限。
 */

#include <phpx.h>

#import <AppKit/AppKit.h>
#import <CoreGraphics/CoreGraphics.h>
#import <ImageIO/ImageIO.h>
#import <UserNotifications/UserNotifications.h>
#import <CoreFoundation/CoreFoundation.h>

#include <pthread.h>

#include <chrono>
#include <cctype>
#include <cmath>
#include <cstring>
#include <deque>
#include <string>
#include <unordered_map>
#include <vector>

#include "../core/io_pool.h"
#include "io_wake.h"

// ABI 入口 TU 必须自带本 TU 用到的 php::* 类型（漏 `Variant` 在 macOS 门才是硬错）。
using php::Array;
using php::Bool;
using php::Float;
using php::Int;
using php::String;
using php::Variant;

// ── 事件结构 ───────────────────────────────────────────────────────────────

struct MacEvent
{
    std::string type;
    int hwnd = 0;
    double x = 0.0;
    double y = 0.0;
    int button = 0;
    int phase = 0;
    int delta = 0;
    std::string axis;
    std::string key;
    std::string text;
    std::string paths;
    bool ctrl = false;
    bool control = false;
    bool alt = false;
    bool shift = false;
    int w = 0;
    int h = 0;
    std::string action;
    int id = -1;
    // ime：imePhase = "preedit" / "commit"；caret / selection 是 UTF-8 字节偏移
    // ★ 不能叫 phase：上面指针事件的 int phase 已占这个名字（clang 报 duplicate member）
    std::string imePhase;
    int caret = 0;
    int selection = 0;
    // a11y-*：语义节点 id（long long，与 PHP 侧 Element::$semanticsId 同宽）
    long long a11yId = 0;
    std::string a11yValue;
};

static std::deque<MacEvent> g_events;
static bool g_wakePending = false;

// 应用级终止请求（A311）：applicationShouldTerminate 取消本次终止并投一条事件，
// 由 PHP 询问应用、走正常退出路径；弹出事件后复位（应用拒绝时可再次请求）。
static bool g_exitRequestQueued = false;

// 窗口元数据：全屏还原点与置顶状态；presentationOptions 按窗口数引用计数。
struct MacWindowMeta
{
    bool fullscreen = false;
    bool topmost = false;
    NSRect savedFrame = {};
    NSWindowStyleMask savedStyleMask = 0;
    bool savedZoomed = false;
};

static std::unordered_map<int, MacWindowMeta> g_windowMeta;
static int g_fullscreenWindows = 0;
static NSApplicationPresentationOptions g_savedPresentation = 0;

static void releaseFullscreenSlot()
{
    if (g_fullscreenWindows <= 0) {
        return;
    }
    g_fullscreenWindows--;
    if (g_fullscreenWindows == 0) {
        NSApp.presentationOptions = g_savedPresentation;
    }
}

static void cleanupWindowMeta(int winId)
{
    auto it = g_windowMeta.find(winId);
    if (it == g_windowMeta.end()) {
        return;
    }
    if (it->second.fullscreen) {
        releaseFullscreenSlot();
    }
    g_windowMeta.erase(it);
}

/** 无边框窗口默认不能成为 key/main；全屏与 frameless 都要靠这层覆盖。 */
@interface DriftWindow : NSWindow
@end

@implementation DriftWindow
- (BOOL)canBecomeKeyWindow { return YES; }
- (BOOL)canBecomeMainWindow { return YES; }
@end

// ── 窗口注册表 ─────────────────────────────────────────────────────────────

static NSMutableDictionary<NSNumber *, NSWindow *> *g_windows = nil;
static NSMutableDictionary<NSNumber *, NSNumber *> *g_closeGuard = nil;
// ★ `NSWindow.delegate` 是 weak：代理必须由桥自己持住，否则出了建窗函数就释放，
//   关窗 / 缩放 / 失焦事件全部静默收不到。
static NSMutableDictionary<NSNumber *, id> *g_delegates = nil;
static int g_nextId = 1;

// ── 贴屏持久帧缓冲（Skia 直贴 / 局部损伤，A317）────────────────────────────
// 每窗一份紧致 BGRA premul（与 Skia N32 同布局）：整帧覆盖写全幅，局部帧只覆盖
// 损伤行；`DriftView.image` 直接引用这份缓冲（`CFDataCreateWithBytesNoCopy`
// 不复制）⇒ 局部帧省掉整幅拷贝 + 整窗重画。
// 缓冲随 `DriftView` 的 dealloc 一起丢（先释图再删缓冲，避免图还引用已释放内存）。
struct MacPresentBuffer
{
    std::vector<unsigned char> pixels;
    int w = 0;
    int h = 0;
};

static std::unordered_map<int, MacPresentBuffer> g_presentBuffers;

static CGImageRef createPresentImage(const unsigned char *pixels, int w, int h)
{
    if (pixels == nullptr || w <= 0 || h <= 0) {
        return nullptr;
    }
    const size_t size = (size_t)w * (size_t)h * 4U;
    // 不拷贝：CFData 只引用像素缓冲（`kCFAllocatorNull` 不负责释放），provider 持有它；
    // 缓冲归 `g_presentBuffers` 所有，随 `DriftView` 释放。
    CFDataRef data = CFDataCreateWithBytesNoCopy(
        nullptr,
        (const UInt8 *)pixels,
        (CFIndex)size,
        kCFAllocatorNull
    );
    if (data == nullptr) {
        return nullptr;
    }
    CGDataProviderRef provider = CGDataProviderCreateWithCFData(data);
    CGColorSpaceRef space = CGColorSpaceCreateDeviceRGB();
    CGImageRef image = CGImageCreate(
        (size_t)w,
        (size_t)h,
        8,
        32,
        (size_t)w * 4U,
        space,
        (CGBitmapInfo)(kCGImageAlphaPremultipliedFirst | kCGBitmapByteOrder32Little),
        provider,
        nullptr,
        false,
        kCGRenderingIntentDefault
    );
    CGColorSpaceRelease(space);
    CGDataProviderRelease(provider);
    CFRelease(data);
    return image;
}

static void forgetPresentBuffer(int hwnd)
{
    g_presentBuffers.erase(hwnd);
}

static NSString *toNSString(const String &value)
{
    NSString *result = [[NSString alloc] initWithBytes:value.data()
                                                length:value.length()
                                              encoding:NSUTF8StringEncoding];
    return result == nil ? @"" : result;
}

static void pushEvent(const MacEvent &event)
{
    g_events.push_back(event);
}

// ── 托盘（进程级，关窗后仍在） ───────────────────────────────────────────

struct MacTrayMenuItem
{
    int id = 0;
    std::string label;
    bool enabled = true;
    bool checked = false;
    bool separator = false;
};

static NSStatusItem *g_trayItem = nil;
static NSMenu *g_trayMenu = nil;
static std::vector<MacTrayMenuItem> g_trayItems;
static id g_trayRightMonitor = nil;

static void pushTrayActivation(const char *action)
{
    MacEvent event;
    event.type = "tray";
    event.action = action;
    pushEvent(event);
}

static void pushTrayMenu(int id)
{
    MacEvent event;
    event.type = "tray-menu";
    event.id = id;
    pushEvent(event);
}

@interface DriftTrayTarget : NSObject
- (void)trayActivate:(id)sender;
- (void)traySelect:(NSMenuItem *)sender;
@end

@implementation DriftTrayTarget

- (void)trayActivate:(id)sender
{
    (void)sender;
    // 菜单非空时左键由 AppKit 弹 NSMenu，不再发 click（同 Win32：有菜单就不发 context）。
    if (g_trayMenu != nil) {
        return;
    }
    NSEvent *event = NSApp.currentEvent;
    NSInteger clicks = event == nil ? 1 : event.clickCount;
    if (clicks >= 2) {
        pushTrayActivation("double-click");
    } else {
        pushTrayActivation("click");
    }
}

- (void)traySelect:(NSMenuItem *)sender
{
    pushTrayMenu((int)sender.tag);
}

@end

static DriftTrayTarget *g_trayTarget = nil;

static Array popEvent()
{
    Array out;
    if (g_events.empty()) {
        out.set("type", "noop");
        return out;
    }

    const MacEvent event = g_events.front();
    g_events.pop_front();

    if (event.type == "exit-request") {
        g_exitRequestQueued = false;
    }

    out.set("type", String(event.type.c_str()));
    out.set("hwnd", (Int)event.hwnd);
    if (event.type == "pointer") {
        out.set("x", (Int)(int)event.x);
        out.set("y", (Int)(int)event.y);
        out.set("button", (Int)event.button);
        out.set("phase", (Int)event.phase);
        out.set("ctrl", Bool(event.ctrl));
        out.set("alt", Bool(event.alt));
        out.set("shift", Bool(event.shift));
    } else if (event.type == "wheel") {
        out.set("x", (Int)(int)event.x);
        out.set("y", (Int)(int)event.y);
        out.set("delta", (Int)event.delta);
        out.set("axis", String(event.axis.c_str()));
    } else if (event.type == "key") {
        out.set("key", String(event.key.c_str()));
        out.set("ctrl", Bool(event.ctrl));
        out.set("control", Bool(event.control));
        out.set("alt", Bool(event.alt));
        out.set("shift", Bool(event.shift));
    } else if (event.type == "char") {
        out.set("text", String(event.text.c_str()));
    } else if (event.type == "resize") {
        out.set("w", (Int)event.w);
        out.set("h", (Int)event.h);
    } else if (event.type == "tray") {
        out.set("action", String(event.action.c_str()));
    } else if (event.type == "tray-menu") {
        out.set("id", (Int)event.id);
    } else if (event.type == "files-dropped") {
        out.set("paths", String(event.paths.c_str()));
        out.set("x", (Int)(int)event.x);
        out.set("y", (Int)(int)event.y);
    } else if (event.type == "ime") {
        out.set("phase", String(event.imePhase.c_str()));
        out.set("text", String(event.text.c_str()));
        out.set("caret", (Int)event.caret);
        out.set("selection", (Int)event.selection);
    } else if (event.type.rfind("a11y-", 0) == 0) {
        out.set("id", (Int)event.a11yId);
        if (event.type == "a11y-set-value") {
            out.set("value", String(event.a11yValue.c_str()));
        }
    }

    return out;
}

static void pushImeEvent(int winId, const char *phase, NSString *text, int caret, int selection)
{
    MacEvent out;
    out.type = "ime";
    out.hwnd = winId;
    out.imePhase = phase;
    out.text = text.UTF8String != nullptr ? text.UTF8String : "";
    out.caret = caret;
    out.selection = selection;
    pushEvent(out);
}

// ── 键名（与 Win32 / X11 同一套可读名） ────────────────────────────────────

static const char *keyNameFromCode(unsigned short code)
{
    switch (code) {
        case 0: return "A";   case 1: return "S";   case 2: return "D";
        case 3: return "F";   case 4: return "H";   case 5: return "G";
        case 6: return "Z";   case 7: return "X";   case 8: return "C";
        case 9: return "V";   case 11: return "B";  case 12: return "Q";
        case 13: return "W";  case 14: return "E";  case 15: return "R";
        case 16: return "Y";  case 17: return "T";  case 18: return "1";
        case 19: return "2";  case 20: return "3";  case 21: return "4";
        case 22: return "6";  case 23: return "5";  case 24: return "=";
        case 25: return "9";  case 26: return "7";  case 27: return "-";
        case 28: return "8";  case 29: return "0";  case 30: return "]";
        case 31: return "O";  case 32: return "U";  case 33: return "[";
        case 34: return "I";  case 35: return "P";  case 36: return "Enter";
        case 37: return "L";  case 38: return "J";  case 39: return "'";
        case 40: return "K";  case 41: return ";";  case 42: return "\\";
        case 43: return ",";  case 44: return "/";  case 45: return "N";
        case 46: return "M";  case 47: return ".";  case 48: return "Tab";
        case 49: return "Space"; case 50: return "`"; case 51: return "Backspace";
        case 53: return "Escape"; case 65: return "Delete";
        case 76: return "Enter"; case 96: return "F5"; case 97: return "F6";
        case 98: return "F7";  case 99: return "F3"; case 100: return "F8";
        case 101: return "F9"; case 103: return "F11"; case 109: return "F10";
        case 111: return "F12"; case 115: return "Home"; case 116: return "PageUp";
        case 118: return "F4"; case 119: return "End"; case 121: return "PageDown";
        case 122: return "F1"; case 123: return "Left"; case 124: return "Right";
        case 125: return "Down"; case 126: return "Up";
        default: return "";
    }
}

// 键名优先用当前布局的字符：AppKit 的 keyEquivalent 也按字符匹配，而物理
// keyCode 在 AZERTY / Dvorak 上会把 ⌘Z 认成 ⌘W。功能键走 keyCode 表。
static const char *keyNameFromEvent(NSEvent *event)
{
    static char buf[2] = {0, 0};
    NSString *chars = event.charactersIgnoringModifiers;
    if (chars.length > 0) {
        const unichar c = [chars characterAtIndex:0];
        if (c == ' ') {
            return "Space";
        }
        if (c >= 0x21 && c < 0x7f) {
            buf[0] = (char)((c >= 'a' && c <= 'z') ? c - ('a' - 'A') : c);
            return buf;
        }
    }

    return keyNameFromCode(event.keyCode);
}

// 可打印键在组字中归输入法：先发 key 会让框架误以为用户要提交预编辑串。
static bool isPrintableKeyName(const char *name)
{
    if (name == nullptr) {
        return false;
    }
    if (std::strcmp(name, "Space") == 0) {
        return true;
    }
    const unsigned char c = (unsigned char)name[0];
    return name[1] == '\0' && c >= 0x21 && c <= 0x7e;
}


// ── 无障碍：NSAccessibility 代理元素 ──────────────────────────────────────

@interface DriftA11yElement : NSAccessibilityElement
@property(nonatomic) long long nodeId;
@property(nonatomic) int winId;
@property(nonatomic) int nodeOrder;
@property(nonatomic, copy) NSString *nodeRole;
@property(nonatomic, copy) NSString *nodeSubrole;
@property(nonatomic, copy) NSString *nodeLabel;
@property(nonatomic, copy) NSString *nodeValue;
@property(nonatomic, copy) NSString *nodeHelp;
@property(nonatomic, copy) NSString *nodeIdentifier;
@property(nonatomic) BOOL nodeEnabled;
@property(nonatomic) BOOL nodeFocused;
@property(nonatomic) int nodeSelect;
@property(nonatomic) int nodeExpand;
@property(nonatomic) int nodeLevel;
@property(nonatomic) double nodeMin;
@property(nonatomic) double nodeMax;
@property(nonatomic) BOOL nodeIsRange;
@property(nonatomic) BOOL nodeActionable;
@property(nonatomic) BOOL nodeEditable;
@property(nonatomic, weak) id nodeParent;
@property(nonatomic, copy) NSArray *nodeChildren;
@property(nonatomic) NSRect nodeFrame;
@end

@implementation DriftA11yElement
- (BOOL)isAccessibilityElement { return YES; }
- (NSString *)accessibilityRole { return self.nodeRole; }
- (NSString *)accessibilitySubrole { return self.nodeSubrole; }
- (NSString *)accessibilityLabel { return self.nodeLabel.length > 0 ? self.nodeLabel : nil; }
- (id)accessibilityValue {
    if (self.nodeIsRange) return @(self.nodeValue.doubleValue);
    return self.nodeValue.length > 0 ? self.nodeValue : nil;
}
- (id)accessibilityMinValue { return self.nodeIsRange ? @(self.nodeMin) : nil; }
- (id)accessibilityMaxValue { return self.nodeIsRange ? @(self.nodeMax) : nil; }
- (NSString *)accessibilityHelp { return self.nodeHelp.length > 0 ? self.nodeHelp : nil; }
- (NSString *)accessibilityIdentifier { return self.nodeIdentifier.length > 0 ? self.nodeIdentifier : nil; }
- (BOOL)accessibilityEnabled { return self.nodeEnabled; }
- (BOOL)isAccessibilityFocused { return self.nodeFocused; }
- (NSRect)accessibilityFrame { return self.nodeFrame; }
- (id)accessibilityParent { return self.nodeParent; }
- (NSArray *)accessibilityChildren { return self.nodeChildren != nil ? self.nodeChildren : @[]; }
- (BOOL)accessibilitySelected { return self.nodeSelect == 2; }
- (BOOL)accessibilityExpanded { return self.nodeExpand == 2; }
- (NSInteger)accessibilityDisclosureLevel { return self.nodeLevel; }
- (BOOL)accessibilityPerformPress {
    if (!self.nodeActionable) return NO;
    MacEvent ev;
    ev.type = "a11y-invoke";
    ev.hwnd = self.winId;
    ev.a11yId = self.nodeId;
    pushEvent(ev);
    return YES;
}
- (BOOL)accessibilityPerformShowMenu { return [self accessibilityPerformPress]; }
- (void)setAccessibilityValue:(id)value {
    if (!self.nodeEditable) return;
    NSString *s = [value isKindOfClass:[NSString class]] ? (NSString *)value : [value description];
    MacEvent ev;
    ev.type = "a11y-set-value";
    ev.hwnd = self.winId;
    ev.a11yId = self.nodeId;
    ev.a11yValue = s.UTF8String != nullptr ? s.UTF8String : "";
    pushEvent(ev);
}
@end

// ── 视图：绘制 + 输入 ──────────────────────────────────────────────────────

@interface DriftView : NSView <NSTextInputClient>
@property(nonatomic) int winId;
@property(nonatomic) CGImageRef image;
/** 命中链选中的光标：cursor rect 每次重建都要用它，否则 AppKit 会退回箭头 */
@property(nonatomic, strong) NSCursor *cursorShape;
/** IME 插入符（窗口逻辑点，y 向下）；`firstRectForCharacterRange:` 转屏幕坐标定位候选窗 */
@property(nonatomic) BOOL imeCaretVisible;
@property(nonatomic) CGFloat imeCaretX;
@property(nonatomic) CGFloat imeCaretY;
@property(nonatomic) CGFloat imeCaretH;
/** 输入法当前组字串（非空 = 组字中） */
@property(nonatomic, copy) NSString *markedText;
@property(nonatomic) BOOL composing;
/** NSAccessibility：顶层元素与 id→元素表（push 时整体替换） */
@property(nonatomic, copy) NSArray *a11yRoots;
@property(nonatomic, strong) NSMutableDictionary<NSNumber *, DriftA11yElement *> *a11yElements;
@end

@implementation DriftView

- (BOOL)isAccessibilityElement
{
    return NO;
}

- (NSArray *)accessibilityChildren
{
    return self.a11yRoots != nil ? self.a11yRoots : @[];
}

- (id)accessibilityFocusedUIElement
{
    DriftA11yElement *best = nil;
    for (DriftA11yElement *el in self.a11yElements.allValues) {
        if (el.nodeFocused && (best == nil || el.nodeOrder > best.nodeOrder)) {
            best = el;
        }
    }
    return best != nil ? best : self;
}

- (id)accessibilityHitTest:(NSPoint)point
{
    DriftA11yElement *best = nil;
    for (DriftA11yElement *el in self.a11yElements.allValues) {
        if (NSPointInRect(point, el.nodeFrame) && (best == nil || el.nodeOrder > best.nodeOrder)) {
            best = el;
        }
    }
    return best != nil ? best : self;
}

- (BOOL)acceptsFirstResponder
{
    return YES;
}

- (void)updateTrackingAreas
{
    [super updateTrackingAreas];
    for (NSTrackingArea *existing in [self trackingAreas]) {
        [self removeTrackingArea:existing];
    }

    // 没有 tracking area 就没有 mouseMoved / entered / exited ——
    // hover 高亮、光标切换、离开客户区的收口全指望这三条事件。
    NSTrackingArea *area = [[NSTrackingArea alloc]
        initWithRect:NSZeroRect
             options:(NSTrackingMouseEnteredAndExited |
                      NSTrackingMouseMoved |
                      NSTrackingActiveInKeyWindow |
                      NSTrackingInVisibleRect)
               owner:self
            userInfo:nil];
    [self addTrackingArea:area];
}

- (void)drawRect:(NSRect)dirtyRect
{
    (void) dirtyRect;
    if (_image == NULL) {
        return;
    }

    CGContextRef ctx = [[NSGraphicsContext currentContext] CGContext];
    if (ctx == NULL) {
        return;
    }

    // RGBA 缓冲原点在左上，AppKit 在左下：翻一次 CTM 再画。
    CGContextSaveGState(ctx);
    CGContextTranslateCTM(ctx, 0, self.bounds.size.height);
    CGContextScaleCTM(ctx, 1, -1);
    CGContextDrawImage(ctx, CGRectMake(0, 0, self.bounds.size.width, self.bounds.size.height), _image);
    CGContextRestoreGState(ctx);
}

- (void)dealloc
{
    if (_image != NULL) {
        CGImageRelease(_image);
        _image = NULL;
    }
    // 图已释放，再丢像素缓冲（顺序反了会让图指向已释放内存）
    forgetPresentBuffer(_winId);
}

- (void)resetCursorRects
{
    NSCursor *shape = self.cursorShape != nil ? self.cursorShape : [NSCursor arrowCursor];
    [self addCursorRect:self.bounds cursor:shape];
}

- (void)pushPointer:(NSEvent *)event button:(int)button phase:(int)phase
{
    const NSPoint point = [self convertPoint:event.locationInWindow fromView:nil];
    // 点 → 物理像素（ABI 口径）；y 轴同时从 AppKit 左下翻成 Drift 左上。
    const CGFloat backing = self.window.backingScaleFactor;
    MacEvent out;
    out.type = "pointer";
    out.hwnd = self.winId;
    out.x = point.x * backing;
    out.y = (self.bounds.size.height - point.y) * backing;
    out.button = button;
    out.phase = phase;
    const NSEventModifierFlags flags = event.modifierFlags;
    out.ctrl = (flags & (NSEventModifierFlagCommand | NSEventModifierFlagControl)) != 0;
    out.alt = (flags & NSEventModifierFlagOption) != 0;
    out.shift = (flags & NSEventModifierFlagShift) != 0;
    pushEvent(out);
}

// button：0 = 左 / 1 = 右 / 2 = 中，与 Win32 的 WM_*BUTTON* 同编号。
// phase：0 = down / 1 = move / 2 = up / 3 = leave，与 PointerPhase 同值。
- (void)mouseDown:(NSEvent *)event { [self pushPointer:event button:0 phase:0]; }
- (void)mouseUp:(NSEvent *)event { [self pushPointer:event button:0 phase:2]; }
- (void)rightMouseDown:(NSEvent *)event { [self pushPointer:event button:1 phase:0]; }
- (void)rightMouseUp:(NSEvent *)event { [self pushPointer:event button:1 phase:2]; }
- (void)otherMouseDown:(NSEvent *)event { [self pushPointer:event button:2 phase:0]; }
- (void)otherMouseUp:(NSEvent *)event { [self pushPointer:event button:2 phase:2]; }
- (void)mouseMoved:(NSEvent *)event { [self pushPointer:event button:0 phase:1]; }
- (void)mouseDragged:(NSEvent *)event { [self pushPointer:event button:0 phase:1]; }
- (void)rightMouseDragged:(NSEvent *)event { [self pushPointer:event button:1 phase:1]; }
- (void)otherMouseDragged:(NSEvent *)event { [self pushPointer:event button:2 phase:1]; }
- (void)mouseEntered:(NSEvent *)event { [self pushPointer:event button:0 phase:1]; }
- (void)mouseExited:(NSEvent *)event { [self pushPointer:event button:0 phase:3]; }

- (void)keyDown:(NSEvent *)event
{
    const NSEventModifierFlags flags = event.modifierFlags;
    // ctrl 是「命令位」（⌘）；⌃ 单独上报，给 Emacs 键用（不占命令位）。
    const bool ctrl = (flags & NSEventModifierFlagCommand) != 0;
    const bool control = (flags & NSEventModifierFlagControl) != 0;
    const bool alt = (flags & NSEventModifierFlagOption) != 0;
    const bool shift = (flags & NSEventModifierFlagShift) != 0;

    const bool composing = self.composing || self.markedText.length > 0;
    const char *name = keyNameFromEvent(event);
    if (name[0] != '\0' && (!composing || ctrl || control || !isPrintableKeyName(name))) {
        MacEvent out;
        out.type = "key";
        out.hwnd = self.winId;
        out.key = name;
        out.ctrl = ctrl;
        out.control = control;
        out.alt = alt;
        out.shift = shift;
        pushEvent(out);
    }

    if (ctrl) {
        // ⌘ 是命令修饰键，不产生文本；⌥ 是输入修饰键（`⌥8` = •），继续走输入法链。
        return;
    }

    // 输入法链：普通字符经 insertText 回来，组字走 setMarkedText / unmarkText。
    [self interpretKeyEvents:@[event]];
}

// ── NSTextInputClient（组字 + 候选窗定位） ──────────────────────────────

static int utf8ByteOffset(NSString *text, NSUInteger utf16Index)
{
    if (text == nil || utf16Index == 0) {
        return 0;
    }
    if (utf16Index > text.length) {
        utf16Index = text.length;
    }
    return (int)[[text substringToIndex:utf16Index] lengthOfBytesUsingEncoding:NSUTF8StringEncoding];
}

- (BOOL)hasMarkedText
{
    return self.markedText.length > 0;
}

- (NSRange)markedRange
{
    return self.markedText.length > 0
        ? NSMakeRange(0, self.markedText.length)
        : NSMakeRange(NSNotFound, 0);
}

- (NSRange)selectedRange
{
    // 选区的真值在框架草稿里；这里只服务输入法对组字内光标的查询。
    return NSMakeRange(0, 0);
}

- (NSAttributedString *)attributedSubstringForProposedRange:(NSRange)range
                                                 actualRange:(NSRangePointer)actualRange
{
    (void)range;
    if (actualRange != nullptr) {
        *actualRange = NSMakeRange(NSNotFound, 0);
    }
    return nil;
}

- (void)setMarkedText:(id)string
        selectedRange:(NSRange)selectedRange
     replacementRange:(NSRange)replacementRange
{
    (void)replacementRange;
    NSString *text = [string isKindOfClass:[NSAttributedString class]]
        ? [(NSAttributedString *)string string]
        : ([string isKindOfClass:[NSString class]] ? (NSString *)string : @"");
    self.markedText = text;
    self.composing = text.length > 0;

    const NSUInteger selStart = MIN(selectedRange.location, text.length);
    const NSUInteger selEnd = MIN(selStart + selectedRange.length, text.length);
    const int caret = utf8ByteOffset(text, selEnd);
    const int selection = (int)[[text substringWithRange:NSMakeRange(selStart, selEnd - selStart)]
        lengthOfBytesUsingEncoding:NSUTF8StringEncoding];
    pushImeEvent(self.winId, "preedit", text, caret, selection);
}

- (void)unmarkText
{
    if (self.composing || self.markedText.length > 0) {
        pushImeEvent(self.winId, "preedit", @"", 0, 0);
    }
    self.markedText = @"";
    self.composing = NO;
}

- (void)insertText:(id)string replacementRange:(NSRange)replacementRange
{
    (void)replacementRange;
    NSString *text = [string isKindOfClass:[NSAttributedString class]]
        ? [(NSAttributedString *)string string]
        : ([string isKindOfClass:[NSString class]] ? (NSString *)string : @"");
    const BOOL wasComposing = self.composing || self.markedText.length > 0;
    self.markedText = @"";
    self.composing = NO;
    if (text.length == 0) {
        return;
    }

    const unichar first = [text characterAtIndex:0];
    // 功能键在 0xF700..0xF8FF 私有区；控制字符不产生文本事件（与 Win32 WM_CHAR 同口径）。
    if (first < 0x20 || first == 0x7F || (first >= 0xF700 && first <= 0xF8FF)) {
        return;
    }

    if (wasComposing) {
        pushImeEvent(self.winId, "commit", text, 0, 0);
        return;
    }

    MacEvent out;
    out.type = "char";
    out.hwnd = self.winId;
    out.text = text.UTF8String != nullptr ? text.UTF8String : "";
    pushEvent(out);
}

- (NSArray<NSAttributedStringKey> *)validAttributesForMarkedText
{
    return @[];
}

- (NSRect)firstRectForCharacterRange:(NSRange)range actualRange:(NSRangePointer)actualRange
{
    if (actualRange != nullptr) {
        *actualRange = range;
    }
    if (!self.imeCaretVisible || self.window == nil) {
        return NSZeroRect;
    }
    // Drift 插入符是窗口逻辑点、y 向下；AppKit 视图坐标 y 向上、屏幕原点左下。
    const NSRect viewRect = NSMakeRect(
        self.imeCaretX,
        self.bounds.size.height - self.imeCaretY - self.imeCaretH,
        MAX(1.0, self.imeCaretH * 0.5),
        self.imeCaretH
    );
    const NSRect windowRect = [self convertRect:viewRect toView:nil];
    return [self.window convertRectToScreen:windowRect];
}

- (NSUInteger)characterIndexForPoint:(NSPoint)point
{
    (void)point;
    return 0;
}

- (void)doCommandBySelector:(SEL)selector
{
    // 方向 / 回车 / 删除已由 keyDown 先发 key 事件给框架，这里不二次处理。
    (void)selector;
}

static NSArray<NSString *> *draggedFilePaths(id<NSDraggingInfo> info)
{
    NSPasteboard *pasteboard = info.draggingPasteboard;
    NSArray<NSURL *> *urls = [pasteboard readObjectsForClasses:@[[NSURL class]]
                                                       options:@{NSPasteboardURLReadingFileURLsOnlyKey: @YES}];
    NSMutableArray<NSString *> *paths = [NSMutableArray array];
    for (NSURL *url in urls) {
        if (url.isFileURL && url.path != nil) {
            [paths addObject:url.path];
        }
    }
    return paths;
}

- (NSDragOperation)draggingEntered:(id<NSDraggingInfo>)sender
{
    return draggedFilePaths(sender).count > 0 ? NSDragOperationCopy : NSDragOperationNone;
}

- (NSDragOperation)draggingUpdated:(id<NSDraggingInfo>)sender
{
    return draggedFilePaths(sender).count > 0 ? NSDragOperationCopy : NSDragOperationNone;
}

- (BOOL)prepareForDragOperation:(id<NSDraggingInfo>)sender
{
    return draggedFilePaths(sender).count > 0;
}

- (BOOL)performDragOperation:(id<NSDraggingInfo>)sender
{
    NSArray<NSString *> *paths = draggedFilePaths(sender);
    if (paths.count == 0) {
        return NO;
    }
    NSString *joined = [paths componentsJoinedByString:@"\n"];
    const NSPoint point = [self convertPoint:[sender draggingLocation] fromView:nil];
    const CGFloat backing = self.window.backingScaleFactor;
    MacEvent out;
    out.type = "files-dropped";
    out.hwnd = self.winId;
    out.paths = joined.UTF8String != nullptr ? joined.UTF8String : "";
    out.x = point.x * backing;
    out.y = (self.bounds.size.height - point.y) * backing;
    pushEvent(out);
    return YES;
}

- (void)scrollWheel:(NSEvent *)event
{
    const NSPoint point = [self convertPoint:event.locationInWindow fromView:nil];
    const double dx = event.scrollingDeltaX;
    const double dy = event.scrollingDeltaY;
    // 精确滚动（触控板）以点为单位，传统滚轮以行为单位；统一折成 WHEEL_DELTA 倍数。
    const double step = event.hasPreciseScrollingDeltas ? 12.0 : 120.0;
    const CGFloat backing = self.window.backingScaleFactor;

    MacEvent out;
    out.type = "wheel";
    out.hwnd = self.winId;
    out.x = point.x * backing;
    out.y = (self.bounds.size.height - point.y) * backing;

    // AppKit 的 scrollingDelta 正方向 = 内容上移 = 向上滚，与 Win32 WHEEL_DELTA
    // 正 = 向前滚同向，故不取负。主轴按绝对值大的一根判（一次事件只报一根轴）。
    if (fabs(dy) >= fabs(dx)) {
        out.delta = (int)(dy * step);
        out.axis = "vertical";
    } else {
        out.delta = (int)(dx * step);
        out.axis = "horizontal";
    }

    if (out.delta != 0) {
        pushEvent(out);
    }
}

@end

// ── 窗口代理：关闭 / 尺寸 / 失焦 ───────────────────────────────────────────

@interface DriftWindowDelegate : NSObject <NSWindowDelegate>
@property(nonatomic) int winId;
@end

@implementation DriftWindowDelegate

- (BOOL)windowShouldClose:(NSWindow *)sender
{
    (void) sender;
    // 只在应用声明过"关之前先问我"时上报；没声明就走默认关闭链
    // （与 Win32 的 `drift_win_set_close_guard` 同语义：不 armed ⇒ WM_CLOSE 直接 DestroyWindow）。
    NSNumber *guard = g_closeGuard[@(self.winId)];
    if (guard == nil || !guard.boolValue) {
        return YES;
    }

    MacEvent out;
    out.type = "close-requested";
    out.hwnd = self.winId;
    pushEvent(out);

    return NO;
}

- (void)windowWillClose:(NSNotification *)notification
{
    (void) notification;
    [g_windows removeObjectForKey:@(self.winId)];
    [g_closeGuard removeObjectForKey:@(self.winId)];
    [g_delegates removeObjectForKey:@(self.winId)];
    cleanupWindowMeta(self.winId);

    // 窗口关掉只叫醒循环，不替应用决定退出（零窗口后台循环）：框架据 `isAlive`
    // 摘掉死窗，表空且无后台成员才退。
    MacEvent out;
    out.type = "wake";
    pushEvent(out);
}

- (void)windowDidResize:(NSNotification *)notification
{
    NSWindow *window = notification.object;
    const NSRect bounds = window.contentView.bounds;
    // 表面按物理像素分配（与 Win32 / X11 同口径），故这里乘 backing。
    const CGFloat backing = window.backingScaleFactor;
    MacEvent out;
    out.type = "resize";
    out.hwnd = self.winId;
    out.w = (int)lround(bounds.size.width * backing);
    out.h = (int)lround(bounds.size.height * backing);
    pushEvent(out);
}

- (void)windowDidResignKey:(NSNotification *)notification
{
    (void) notification;
    MacEvent out;
    out.type = "deactivate";
    out.hwnd = self.winId;
    pushEvent(out);
}

@end

// ── 应用级终止代理（A311）──
// `NSApp terminate:`（菜单 Quit / Cmd+Q / 系统注销）先到这里：不能直接放行
// （Cocoa 会绕过 PHP 的收尾与持久化），改成取消 + 投 `exit-request` 事件；
// 由 EventLoop 询问 `Application::onExitRequested()`，同意后主循环返回、进程结束。
@interface DriftAppDelegate : NSObject <NSApplicationDelegate>
@end

@implementation DriftAppDelegate

- (NSApplicationTerminateReply)applicationShouldTerminate:(NSApplication *)sender
{
    (void) sender;
    if (!g_exitRequestQueued) {
        g_exitRequestQueued = true;
        MacEvent event;
        event.type = "exit-request";
        pushEvent(event);
    }
    return NSTerminateCancel;
}

@end

static DriftAppDelegate *g_appDelegate = nil;

// ── 应用初始化 ─────────────────────────────────────────────────────────────

static void installMenu()
{
    NSMenu *menuBar = [[NSMenu alloc] init];
    NSMenuItem *appItem = [[NSMenuItem alloc] init];
    [menuBar addItem:appItem];
    NSApp.mainMenu = menuBar;

    NSMenu *appMenu = [[NSMenu alloc] init];
    NSMenuItem *quit = [[NSMenuItem alloc] initWithTitle:@"Quit Drift"
                                                  action:@selector(terminate:)
                                           keyEquivalent:@"q"];
    [appMenu addItem:quit];
    appItem.submenu = appMenu;
}

static void ensureApp()
{
    static bool initialized = false;
    if (initialized) {
        return;
    }
    initialized = true;

    NSApplication *app = [NSApplication sharedApplication];
    [app setActivationPolicy:NSApplicationActivationPolicyRegular];
    if (g_appDelegate == nil) {
        g_appDelegate = [[DriftAppDelegate alloc] init];
        [app setDelegate:g_appDelegate];
    }
    installMenu();
    [app finishLaunching];

    if (g_windows == nil) {
        g_windows = [[NSMutableDictionary alloc] init];
    }
    if (g_closeGuard == nil) {
        g_closeGuard = [[NSMutableDictionary alloc] init];
    }
    if (g_delegates == nil) {
        g_delegates = [[NSMutableDictionary alloc] init];
    }

    [[NSDistributedNotificationCenter defaultCenter]
        addObserverForName:@"AppleInterfaceThemeChangedNotification"
                    object:nil
                     queue:nil
                usingBlock:^(NSNotification *note) {
                    (void) note;
                    MacEvent out;
                    out.type = "theme";
                    pushEvent(out);
                }];
}

// ── ABI 实现 ───────────────────────────────────────────────────────────────

Int php_drift_macos_create(String title, Int width, Int height)
{
    @autoreleasepool {
        ensureApp();

        const int winId = g_nextId++;
        const NSRect frame = NSMakeRect(0, 0, (CGFloat)width, (CGFloat)height);
        const NSWindowStyleMask style = NSWindowStyleMaskTitled |
                                        NSWindowStyleMaskClosable |
                                        NSWindowStyleMaskMiniaturizable |
                                        NSWindowStyleMaskResizable;

        NSWindow *window = [[DriftWindow alloc] initWithContentRect:frame
                                                          styleMask:style
                                                            backing:NSBackingStoreBuffered
                                                              defer:NO];
        window.releasedWhenClosed = NO;
        window.title = toNSString(title);
        window.acceptsMouseMovedEvents = YES;

        DriftView *view = [[DriftView alloc] initWithFrame:frame];
        view.winId = winId;
        [view registerForDraggedTypes:@[NSPasteboardTypeFileURL]];
        window.contentView = view;

        DriftWindowDelegate *delegate = [[DriftWindowDelegate alloc] init];
        delegate.winId = winId;
        window.delegate = delegate;
        g_delegates[@(winId)] = delegate;

        [window center];
        [window makeFirstResponder:view];

        g_windows[@(winId)] = window;
        g_closeGuard[@(winId)] = @NO;

        return (Int)winId;
    }
}

void php_drift_macos_show(Int hwnd)
{
    @autoreleasepool {
        NSWindow *window = g_windows[@(hwnd)];
        if (window == nil) {
            return;
        }

        [window makeKeyAndOrderFront:nil];
        [NSApp activateIgnoringOtherApps:YES];
    }
}

void php_drift_macos_hide(Int hwnd)
{
    @autoreleasepool {
        NSWindow *window = g_windows[@(hwnd)];
        if (window != nil) {
            [window orderOut:nil];
        }
    }
}

void php_drift_macos_focus(Int hwnd)
{
    @autoreleasepool {
        NSWindow *window = g_windows[@(hwnd)];
        if (window == nil) {
            return;
        }
        [window makeKeyAndOrderFront:nil];
        [NSApp activateIgnoringOtherApps:YES];
    }
}

void php_drift_macos_close(Int hwnd)
{
    MacEvent out;
    out.type = "close-requested";
    out.hwnd = (int)hwnd;
    pushEvent(out);
}

void php_drift_macos_destroy(Int hwnd)
{
    @autoreleasepool {
        NSWindow *window = g_windows[@(hwnd)];
        if (window == nil) {
            return;
        }

        g_closeGuard[@(hwnd)] = @NO;   // 执行关闭不看守卫
        [window close];
    }
}

Bool php_drift_macos_is_alive(Int hwnd)
{
    @autoreleasepool {
        return Bool(g_windows[@(hwnd)] != nil);
    }
}

void php_drift_macos_set_close_guard(Int hwnd, Bool armed)
{
    @autoreleasepool {
        g_closeGuard[@(hwnd)] = @(armed ? YES : NO);
    }
}

Array php_drift_macos_client_size(Int hwnd)
{
    @autoreleasepool {
        Array out;
        NSWindow *window = g_windows[@(hwnd)];
        if (window == nil) {
            out.set("w", (Int)0);
            out.set("h", (Int)0);
            return out;
        }

        const NSRect bounds = window.contentView.bounds;
        const CGFloat backing = window.backingScaleFactor;
        out.set("w", (Int)(int)lround(bounds.size.width * backing));
        out.set("h", (Int)(int)lround(bounds.size.height * backing));
        return out;
    }
}

void php_drift_macos_set_title(Int hwnd, String title)
{
    @autoreleasepool {
        NSWindow *window = g_windows[@(hwnd)];
        if (window != nil) {
            window.title = toNSString(title);
        }
    }
}

void php_drift_macos_set_min_size(Int hwnd, Int w, Int h)
{
    @autoreleasepool {
        NSWindow *window = g_windows[@(hwnd)];
        if (window != nil) {
            // 入参是物理像素（PHP 侧已乘 dpr），NSWindow 的 minSize 是点。
            const CGFloat backing = window.backingScaleFactor;
            window.minSize = NSMakeSize((CGFloat)w / backing, (CGFloat)h / backing);
        }
    }
}

void php_drift_macos_place_window(Int hwnd, Float x, Float y, Float w, Float h, Bool maximized)
{
    @autoreleasepool {
        NSWindow *window = g_windows[@(hwnd)];
        if (window == nil) {
            return;
        }
        // 非正尺寸含 NaN 比较 ⇒ 一律当垃圾输入，不动窗口（与 Win32 §5.4 同口径）。
        if (!(w > 0.0) || !(h > 0.0)) {
            return;
        }

        // 入参是**逻辑客户区**几何（与 Win32 §5.4 同契约），桥内换成点。
        const CGFloat backing = window.backingScaleFactor;
        const CGFloat cw = (CGFloat)w / backing;
        const CGFloat ch = (CGFloat)h / backing;

        // 先定客户区尺寸，再按「客户区左上角落在 (x, y)」摆位置。
        // AppKit 的 frame.origin 是外框**左下角**，客户区顶边 = origin.y + 客户区高。
        [window setContentSize:NSMakeSize(cw, ch)];

        const CGFloat screenHeight = NSScreen.mainScreen.frame.size.height;
        const NSPoint origin = NSMakePoint(
            (CGFloat)x / backing,
            screenHeight - ((CGFloat)y / backing) - ch
        );
        [window setFrameOrigin:origin];

        if (maximized) {
            [window zoom:nil];
        }
    }
}

void php_drift_macos_maximize_toggle(Int hwnd)
{
    @autoreleasepool {
        NSWindow *window = g_windows[@(hwnd)];
        if (window != nil) {
            [window zoom:nil];
        }
    }
}

void php_drift_macos_minimize(Int hwnd)
{
    @autoreleasepool {
        NSWindow *window = g_windows[@(hwnd)];
        if (window != nil) {
            [window miniaturize:nil];
        }
    }
}

Array php_drift_macos_window_position(Int hwnd)
{
    @autoreleasepool {
        Array out;
        NSWindow *window = g_windows[@(hwnd)];
        if (window == nil) {
            return out;
        }

        const NSRect frame = window.frame;
        const CGFloat contentH = window.contentView.bounds.size.height;
        const CGFloat screenHeight = NSScreen.mainScreen.frame.size.height;
        const CGFloat backing = window.backingScaleFactor;
        // 返回**客户区**左上角（与 place_window 同契约，往返自洽），不是外框：
        // 客户区顶边在 AppKit 坐标里是 origin.y + 客户区高。
        out.set("x", (Int)(int)lround(frame.origin.x * backing));
        out.set("y", (Int)(int)lround((screenHeight - frame.origin.y - contentH) * backing));
        out.set("w", (Int)(int)lround(window.contentView.bounds.size.width * backing));
        out.set("h", (Int)(int)lround(contentH * backing));
        return out;
    }
}

Array php_drift_macos_window_state(Int hwnd)
{
    @autoreleasepool {
        Array out;
        NSWindow *window = g_windows[@(hwnd)];
        const auto it = g_windowMeta.find((int)hwnd);
        out.set("maximized", Bool(window != nil && window.isZoomed));
        out.set("fullscreen", Bool(it != g_windowMeta.end() && it->second.fullscreen));
        out.set("topmost", Bool(it != g_windowMeta.end() && it->second.topmost));
        return out;
    }
}

void php_drift_macos_set_fullscreen(Int hwnd, Bool on)
{
    @autoreleasepool {
        NSWindow *window = g_windows[@(hwnd)];
        if (window == nil) {
            return;
        }
        MacWindowMeta &meta = g_windowMeta[(int)hwnd];
        const bool want = (bool)on;
        if (want == meta.fullscreen) {
            return;
        }
        if (want) {
            NSScreen *screen = window.screen ?: NSScreen.mainScreen;
            if (screen == nil) {
                return;
            }
            meta.savedFrame = window.frame;
            meta.savedStyleMask = window.styleMask;
            meta.savedZoomed = window.isZoomed;
            window.styleMask = NSWindowStyleMaskBorderless;
            [window setFrame:screen.frame display:YES animate:NO];
            meta.fullscreen = true;
            if (g_fullscreenWindows == 0) {
                g_savedPresentation = NSApp.presentationOptions;
            }
            g_fullscreenWindows++;
            NSApp.presentationOptions =
                NSApplicationPresentationHideDock | NSApplicationPresentationHideMenuBar;
        } else {
            window.styleMask = meta.savedStyleMask;
            [window setFrame:meta.savedFrame display:YES animate:NO];
            window.level = meta.topmost ? NSFloatingWindowLevel : NSNormalWindowLevel;
            if (meta.savedZoomed && !window.isZoomed) {
                [window zoom:nil];
            }
            meta.fullscreen = false;
            releaseFullscreenSlot();
        }
    }
}

void php_drift_macos_set_topmost(Int hwnd, Bool on)
{
    @autoreleasepool {
        NSWindow *window = g_windows[@(hwnd)];
        if (window == nil) {
            return;
        }
        MacWindowMeta &meta = g_windowMeta[(int)hwnd];
        meta.topmost = (bool)on;
        window.level = meta.topmost ? NSFloatingWindowLevel : NSNormalWindowLevel;
    }
}

Array php_drift_macos_wait(Float timeoutMs)
{
    @autoreleasepool {
        ensureApp();   // 零窗口后台循环：没建过窗也要有 NSApp 才能等事件
        if (!g_events.empty()) {
            return popEvent();
        }

        if (drift::macos::ioWakeDrain()) {
            g_wakePending = true;
        }
        if (g_wakePending) {
            g_wakePending = false;
            Array out;
            out.set("type", "wake");
            return out;
        }

        const double ms = (double)timeoutMs;
        // ★ 无界等待不能用 distantFuture：worker 在 nextEvent 进入等待**之前**
        //   发出 CFRunLoopWakeUp 时唤醒丢失（管道有字节，但没人再叫 runloop），
        //   for(;;) 就永久空转。改成 50ms 一片的有限等待：超时回循环顶，
        //   ioWakeDrain() 下一次必把丢掉的唤醒补上。ms >= 0 语义不变。
        constexpr double pollSliceMs = 50.0;
        for (;;) {
            // 托盘回调 / 菜单动作会把事件压进队列；事件监视器也可能吞掉原 NSEvent，
            // 所以每一轮都要先看队列，不能只在函数入口看一次。
            if (!g_events.empty()) {
                return popEvent();
            }
            NSDate *until = [NSDate dateWithTimeIntervalSinceNow:
                (ms < 0.0 ? pollSliceMs : ms) / 1000.0];
            NSEvent *event = [NSApp nextEventMatchingMask:NSEventMaskAny
                                                untilDate:until
                                                   inMode:NSDefaultRunLoopMode
                                                  dequeue:YES];
            if (event != nil) {
                [NSApp sendEvent:event];
                [NSApp updateWindows];

                if (!g_events.empty()) {
                    return popEvent();
                }
                continue;
            }

            // nil = 超时，或 RunLoop 被 IO 线程叫醒；两者用管道与时钟区分。
            if (drift::macos::ioWakeDrain()) {
                g_wakePending = true;
            }
            if (g_wakePending) {
                g_wakePending = false;
                Array out;
                out.set("type", "wake");
                return out;
            }
            if (ms >= 0.0) {
                Array out;
                out.set("type", "timeout");
                return out;
            }
        }
    }
}

void php_drift_macos_present(Int hwnd, String rgba, Int width, Int height)
{
    @autoreleasepool {
        NSWindow *window = g_windows[@(hwnd)];
        if (window == nil) {
            return;
        }

        DriftView *view = (DriftView *)window.contentView;
        if (![view isKindOfClass:[DriftView class]]) {
            return;
        }

        const int w = (int)width;
        const int h = (int)height;
        if (w <= 0 || h <= 0) {
            return;
        }

        const size_t expected = (size_t)w * (size_t)h * 4U;
        if ((size_t)rgba.length() < expected) {
            return;
        }

        CFDataRef data = CFDataCreate(nullptr, (const UInt8 *)rgba.data(), (CFIndex)expected);
        if (data == nullptr) {
            return;
        }
        CGDataProviderRef provider = CGDataProviderCreateWithCFData(data);
        CGColorSpaceRef space = CGColorSpaceCreateDeviceRGB();
        CGImageRef image = CGImageCreate(
            (size_t)w,
            (size_t)h,
            8,
            32,
            (size_t)w * 4U,
            space,
            (CGBitmapInfo)(kCGImageAlphaLast | kCGBitmapByteOrder32Big),
            provider,
            nullptr,
            false,
            kCGRenderingIntentDefault
        );

        CGColorSpaceRelease(space);
        CGDataProviderRelease(provider);
        CFRelease(data);

        if (image == nullptr) {
            return;
        }

        if (view.image != NULL) {
            CGImageRelease(view.image);
            view.image = NULL;
        }
        // 软光栅自建 CFData 背书的图：顺手丢掉 Skia 持久缓冲（若有），免得旧图/旧缓冲被误用
        forgetPresentBuffer((int)hwnd);
        view.image = image;
        [view setNeedsDisplay:YES];
        [view displayIfNeeded];
    }
}

// ───────────────────────────────────────── Skia 直贴（免 PHP 字符串）──
// ★ 像素指针由 `drift_skia.cc` 零拷取出；与 Win32 / X11 同一条约定（不进 stub）。
// ★ 持久帧缓冲（`g_presentBuffers`）：整帧覆盖全幅，局部帧只覆盖损伤行；
//   `view.image` 直接引用这份缓冲（不复制）—— 省掉 `read_pixels` 的 swizzle、4MB
//   PHP 串，也省掉每帧整幅拷贝与整窗重画（A317）。
// ★ Skia N32 是小端 BGRA premul ⇒ `PremultipliedFirst | 32Little` 直接认这个布局，
//   不需要再转 RGBA（旧的 `AlphaLast | 32Big` 是给逐字节 RGBA 用的）。
extern "C" bool drift_skia_surface_pixels(
    int canvas,
    const unsigned char **data,
    int *w,
    int *h,
    size_t *rowBytes);

/**
 * 把 Skia 表面像素贴到 `view`：`full` = 整幅覆盖 + 整窗重画；否则只覆盖
 * `[dx,dx+dw)×[dy,dy+dh)` 物理像素并只重画该块（越界夹取，夹空时 no-op）。
 * 首次 / 尺寸变化 / 图缺失时自动升级为整帧。`view.image` 复用同一张 CGImage，
 * 只改缓冲内容 —— 必须保持 `view.image` 绑定在 `buf.pixels` 上。
 */
static void presentSkiaPixels(
    DriftView *view,
    const unsigned char *src,
    int fw,
    int fh,
    size_t rowBytes,
    bool full,
    int dx,
    int dy,
    int dw,
    int dh
)
{
    if (src == nullptr || fw <= 0 || fh <= 0 || rowBytes < (size_t)fw * 4U) {
        return;
    }
    MacPresentBuffer &buf = g_presentBuffers[view.winId];
    const size_t need = (size_t)fw * (size_t)fh * 4U;
    const size_t rowPixels = (size_t)fw * 4U;

    if (buf.w != fw || buf.h != fh || buf.pixels.size() != need) {
        // 换缓冲前先放旧图（它引用旧 pixels 的地址）
        if (view.image != NULL) {
            CGImageRelease(view.image);
            view.image = NULL;
        }
        buf.pixels.assign(need, 0);
        buf.w = fw;
        buf.h = fh;
        full = true;   // 新缓冲必须整幅拷
    }
    if (view.image == NULL) {
        // 没有图绑定这份缓冲（图曾创建失败 / 被外部清掉）⇒ 缓冲其余区域不可信，
        // 不能只拷局部，必须整幅重拷后整窗重画。
        full = true;
    }

    int rx0 = 0;
    int ry0 = 0;
    int rx1 = fw;
    int ry1 = fh;
    if (!full) {
        rx0 = dx < 0 ? 0 : (dx > fw ? fw : dx);
        ry0 = dy < 0 ? 0 : (dy > fh ? fh : dy);
        rx1 = dx + dw < rx0 ? rx0 : (dx + dw > fw ? fw : dx + dw);
        ry1 = dy + dh < ry0 ? ry0 : (dy + dh > fh ? fh : dy + dh);
        if (rx1 <= rx0 || ry1 <= ry0) {
            return;   // 夹空：零面积不贴
        }
    }

    if (rx0 == 0 && rx1 == fw) {
        for (int row = ry0; row < ry1; row++) {
            std::memcpy(
                buf.pixels.data() + (size_t)row * rowPixels,
                src + (size_t)row * rowBytes,
                rowPixels
            );
        }
    } else {
        const size_t span = (size_t)(rx1 - rx0) * 4U;
        for (int row = ry0; row < ry1; row++) {
            std::memcpy(
                buf.pixels.data() + (size_t)row * rowPixels + (size_t)rx0 * 4U,
                src + (size_t)row * rowBytes + (size_t)rx0 * 4U,
                span
            );
        }
    }

    if (view.image == NULL) {
        CGImageRef image = createPresentImage(buf.pixels.data(), fw, fh);
        if (image == nullptr) {
            return;
        }
        view.image = image;
        full = true;   // 第一次有图：整窗重画
    }

    if (full) {
        [view setNeedsDisplay:YES];
    } else {
        const NSRect bounds = view.bounds;
        if (bounds.size.width <= 0.0 || bounds.size.height <= 0.0) {
            [view setNeedsDisplay:YES];
        } else {
            // 物理像素 → 视图点（bounds 是点）；AppKit 原点在左下，故翻 y
            const CGFloat sx = (CGFloat)fw / bounds.size.width;
            const CGFloat sy = (CGFloat)fh / bounds.size.height;
            const CGFloat top = (CGFloat)ry0 / sy;
            const CGFloat height = (CGFloat)(ry1 - ry0) / sy;
            const NSRect dirty = NSMakeRect(
                (CGFloat)rx0 / sx,
                bounds.size.height - (top + height),
                (CGFloat)(rx1 - rx0) / sx,
                height
            );
            [view setNeedsDisplayInRect:dirty];
        }
    }
    [view displayIfNeeded];
}

void php_drift_macos_present_skia(Int hwnd, Int canvas)
{
    @autoreleasepool {
        NSWindow *window = g_windows[@(hwnd)];
        if (window == nil) {
            return;
        }

        DriftView *view = (DriftView *)window.contentView;
        if (![view isKindOfClass:[DriftView class]]) {
            return;
        }

        const unsigned char *src = nullptr;
        int w = 0;
        int h = 0;
        size_t rowBytes = 0;
        if (!drift_skia_surface_pixels((int)canvas, &src, &w, &h, &rowBytes)) {
            return;
        }
        if (w <= 0 || h <= 0) {
            return;
        }

        presentSkiaPixels(view, src, w, h, rowBytes, true, 0, 0, w, h);
    }
}

void php_drift_macos_present_skia_rect(Int hwnd, Int canvas, Int x, Int y, Int w, Int h)
{
    @autoreleasepool {
        NSWindow *window = g_windows[@(hwnd)];
        if (window == nil) {
            return;
        }

        DriftView *view = (DriftView *)window.contentView;
        if (![view isKindOfClass:[DriftView class]]) {
            return;
        }

        const unsigned char *src = nullptr;
        int fw = 0;
        int fh = 0;
        size_t rowBytes = 0;
        if (!drift_skia_surface_pixels((int)canvas, &src, &fw, &fh, &rowBytes)) {
            return;
        }
        if (fw <= 0 || fh <= 0 || w <= 0 || h <= 0) {
            return;
        }

        presentSkiaPixels(view, src, fw, fh, rowBytes, false, (int)x, (int)y, (int)w, (int)h);
    }
}

Float php_drift_macos_now_ms()
{
    using clock = std::chrono::steady_clock;
    const auto now = clock::now().time_since_epoch();
    return (Float)std::chrono::duration<double, std::milli>(now).count();
}

String php_drift_macos_config_dir()
{
    @autoreleasepool {
        NSArray<NSString *> *paths = NSSearchPathForDirectoriesInDomains(
            NSApplicationSupportDirectory,
            NSUserDomainMask,
            YES
        );
        NSString *base = paths.firstObject;
        if (base == nil) {
            return String("");
        }
        return String(base.UTF8String);
    }
}

Array php_drift_macos_ui_languages()
{
    @autoreleasepool {
        Array out;
        NSArray<NSString *> *languages = [NSLocale preferredLanguages];
        int index = 0;
        for (NSString *language in languages) {
            out.set((Int)index++, String(language.UTF8String));
        }
        return out;
    }
}

Array php_drift_macos_monitors()
{
    @autoreleasepool {
        Array out;
        ensureApp();
        NSArray<NSScreen *> *screens = [NSScreen screens];
        if (screens == nil || screens.count == 0) {
            return out;
        }
        const CGFloat baseHeight = screens[0].frame.size.height;
        // ★ 全局几何统一按主屏 factor 折算：各屏乘自己的 backing 时，混合缩放（1x + 2x）
        //   下位置与尺寸不在同一空间 ⇒ bounds 互相重叠。`scale` 仍报本屏真实 factor（窗口 DPR 用）。
        const CGFloat globalScale = screens[0].backingScaleFactor;
        int index = 0;
        for (NSScreen *screen in screens) {
            const NSRect frame = screen.frame;
            const NSRect visible = screen.visibleFrame;
            const CGFloat backing = screen.backingScaleFactor;
            Array row;
            row.set("x", (Int)(int)lround(frame.origin.x * globalScale));
            row.set("y", (Int)(int)lround((baseHeight - frame.origin.y - frame.size.height) * globalScale));
            row.set("w", (Int)(int)lround(frame.size.width * globalScale));
            row.set("h", (Int)(int)lround(frame.size.height * globalScale));
            row.set("wx", (Int)(int)lround(visible.origin.x * globalScale));
            row.set("wy", (Int)(int)lround((baseHeight - visible.origin.y - visible.size.height) * globalScale));
            row.set("ww", (Int)(int)lround(visible.size.width * globalScale));
            row.set("wh", (Int)(int)lround(visible.size.height * globalScale));
            row.set("scale", (Float)backing);
            row.set("primary", Bool(index == 0));
            out.set((zend_ulong)index, row);
            index++;
        }
        return out;
    }
}

Float php_drift_macos_refresh_rate(Int hwnd)
{
    @autoreleasepool {
        NSWindow *window = g_windows[@(hwnd)];
        NSScreen *screen = window.screen ?: NSScreen.mainScreen;
        if (screen == nil) {
            return (Float)0.0;
        }
        NSNumber *number = screen.deviceDescription[@"NSScreenNumber"];
        const CGDirectDisplayID display = number != nil
            ? (CGDirectDisplayID)number.unsignedIntValue
            : CGMainDisplayID();
        double hz = 0.0;
        CGDisplayModeRef mode = CGDisplayCopyDisplayMode(display);
        if (mode != nullptr) {
            hz = (double)CGDisplayModeGetRefreshRate(mode);
            CGDisplayModeRelease(mode);
        }
        if (hz <= 1.0) {
            if (@available(macOS 12.0, *)) {
                hz = (double)screen.maximumFramesPerSecond;
            }
        }
        return hz > 1.0 ? (Float)hz : (Float)0.0;
    }
}

static NSArray<NSString *> *allowedTypesFromFilters(const String &filters)
{
    NSString *all = toNSString(filters);
    NSMutableArray<NSString *> *list = [NSMutableArray array];
    for (NSString *line in [all componentsSeparatedByString:@"\n"]) {
        NSString *ext = [line stringByTrimmingCharactersInSet:
                              [NSCharacterSet whitespaceAndNewlineCharacterSet]].lowercaseString;
        if (ext.length > 0 && ![list containsObject:ext]) {
            [list addObject:ext];
        }
    }
    return list.count == 0 ? nil : list;
}

static void applyAllowedTypes(NSSavePanel *panel, const String &filters)
{
    NSArray<NSString *> *types = allowedTypesFromFilters(filters);
    if (types != nil) {
#pragma clang diagnostic push
#pragma clang diagnostic ignored "-Wdeprecated-declarations"
        panel.allowedFileTypes = types;
#pragma clang diagnostic pop
    }
}

String php_drift_macos_open_file(Int hwnd, String title, String filters, String defaultName)
{
    (void)hwnd;
    (void)defaultName;
    @autoreleasepool {
        ensureApp();
        [NSApp activateIgnoringOtherApps:YES];
        NSOpenPanel *panel = [NSOpenPanel openPanel];
        panel.title = toNSString(title);
        panel.canChooseFiles = YES;
        panel.canChooseDirectories = NO;
        panel.allowsMultipleSelection = NO;
        panel.resolvesAliases = YES;
        applyAllowedTypes(panel, filters);
        if ([panel runModal] != NSModalResponseOK) {
            return String("");
        }
        NSString *path = panel.URL.path;
        return path == nil ? String("") : String(path.UTF8String);
    }
}

String php_drift_macos_open_files(Int hwnd, String title, String filters)
{
    (void)hwnd;
    @autoreleasepool {
        ensureApp();
        [NSApp activateIgnoringOtherApps:YES];
        NSOpenPanel *panel = [NSOpenPanel openPanel];
        panel.title = toNSString(title);
        panel.canChooseFiles = YES;
        panel.canChooseDirectories = NO;
        panel.allowsMultipleSelection = YES;
        panel.resolvesAliases = YES;
        applyAllowedTypes(panel, filters);
        if ([panel runModal] != NSModalResponseOK) {
            return String("");
        }
        NSMutableArray<NSString *> *paths = [NSMutableArray array];
        for (NSURL *url in panel.URLs) {
            NSString *path = url.path;
            if (path != nil) {
                [paths addObject:path];
            }
        }
        NSString *joined = [paths componentsJoinedByString:@"\n"];
        return joined.UTF8String == nullptr ? String("") : String(joined.UTF8String);
    }
}

String php_drift_macos_save_file(Int hwnd, String title, String filters, String defaultName)
{
    (void)hwnd;
    @autoreleasepool {
        ensureApp();
        [NSApp activateIgnoringOtherApps:YES];
        NSSavePanel *panel = [NSSavePanel savePanel];
        panel.title = toNSString(title);
        panel.canCreateDirectories = YES;
        if (defaultName.length() > 0) {
            panel.nameFieldStringValue = toNSString(defaultName);
        }
        applyAllowedTypes(panel, filters);
        if ([panel runModal] != NSModalResponseOK) {
            return String("");
        }
        NSString *path = panel.URL.path;
        return path == nil ? String("") : String(path.UTF8String);
    }
}

static NSString *buttonLabelOr(const String &label, NSString *fallback)
{
    NSString *text = toNSString(label);
    return text.length == 0 ? fallback : text;
}

static NSInteger showMacosAlert(const String &title, const String &body, bool confirm,
                                const String &okLabel, const String &yesLabel, const String &noLabel)
{
    ensureApp();
    [NSApp activateIgnoringOtherApps:YES];
    NSAlert *alert = [[NSAlert alloc] init];
    alert.messageText = toNSString(title);
    alert.informativeText = toNSString(body);
    if (!confirm) {
        [alert addButtonWithTitle:buttonLabelOr(okLabel, @"OK")];
        [alert runModal];
        return NSAlertFirstButtonReturn;
    }
    [alert addButtonWithTitle:buttonLabelOr(yesLabel, @"Yes")];
    [alert addButtonWithTitle:buttonLabelOr(noLabel, @"No")];
    return [alert runModal];
}

void php_drift_macos_alert(Int hwnd, String title, String body, String okLabel)
{
    (void)hwnd;
    @autoreleasepool {
        (void)showMacosAlert(title, body, false, okLabel, String(""), String(""));
    }
}

Bool php_drift_macos_confirm(Int hwnd, String title, String body, String yesLabel, String noLabel)
{
    (void)hwnd;
    @autoreleasepool {
        return Bool(showMacosAlert(title, body, true, String(""), yesLabel, noLabel)
                    == NSAlertFirstButtonReturn);
    }
}

Bool php_drift_macos_instance_activate(Int pid)
{
    @autoreleasepool {
        if (pid <= 0) {
            return Bool(false);
        }
        NSRunningApplication *app = [NSRunningApplication
            runningApplicationWithProcessIdentifier:(pid_t)pid];
        if (app == nil) {
            return Bool(false);
        }
        // ★ 判据是「按 pid 认到进程并已请求激活」，不是 `activateWithOptions:` 的返回值：
        //   裸可执行文件（无 bundle）上 AppKit 可能拒绝激活（返回 NO），那不代表
        //   主实例找不到；与 X11 发 `_NET_ACTIVE_WINDOW` 不求窗口管理器回执同口径。
#pragma clang diagnostic push
#pragma clang diagnostic ignored "-Wdeprecated-declarations"
        (void)[app activateWithOptions:
            (NSApplicationActivateIgnoringOtherApps | NSApplicationActivateAllWindows)];
#pragma clang diagnostic pop
        return Bool(true);
    }
}

Float php_drift_macos_dpi(Int hwnd)
{
    @autoreleasepool {
        NSWindow *window = g_windows[@(hwnd)];
        if (window == nil) {
            return (Float)1.0;
        }
        return (Float)window.backingScaleFactor;
    }
}

Array php_drift_macos_system_appearance()
{
    @autoreleasepool {
        ensureApp();   // `NSApp.effectiveAppearance` 要求 NSApplication 已建
        Array out;
        NSAppearance *appearance = NSApp.effectiveAppearance;
        NSString *name = appearance.name;
        const bool dark = [name isEqualToString:NSAppearanceNameDarkAqua] ||
                          [name isEqualToString:NSAppearanceNameVibrantDark];
        const bool highContrast = NSWorkspace.sharedWorkspace.accessibilityDisplayShouldIncreaseContrast;
        out.set("dark", Bool(dark));
        out.set("high_contrast", Bool(highContrast));
        return out;
    }
}

// 系统色：槽号 = `Drift\Platform\SystemColor`（0 WINDOW / 1 WINDOW_TEXT / 2 BUTTON_FACE /
// 3 HOTLIGHT），返回 0xRRGGBB。与 Win32 同形，PHP 侧不按平台分支。
Int php_drift_macos_system_color(Int slot)
{
    @autoreleasepool {
        ensureApp();
        NSColor *color = nil;
        switch ((int)slot) {
            case 0: color = [NSColor windowBackgroundColor]; break;
            case 1: color = [NSColor controlTextColor]; break;
            case 2: color = [NSColor controlBackgroundColor]; break;
            case 3: color = [NSColor controlAccentColor]; break;
            default: return -1;
        }
        // 动态语义色要解析到当前外观的 sRGB 才能取分量（直接读 redComponent 会抛异常）。
        NSColor *rgb = [color colorUsingColorSpace:[NSColorSpace sRGBColorSpace]];
        if (rgb == nil) {
            return -1;
        }
        const int r = (int)lround(rgb.redComponent * 255.0);
        const int g = (int)lround(rgb.greenComponent * 255.0);
        const int b = (int)lround(rgb.blueComponent * 255.0);
        return (Int)((r << 16) | (g << 8) | b);
    }
}

void php_drift_macos_ime_set_caret(Int hwnd, Bool visible, Float x, Float y, Float h)
{
    @autoreleasepool {
        NSWindow *window = g_windows[@(hwnd)];
        if (window == nil) {
            return;
        }
        DriftView *view = (DriftView *)window.contentView;
        if (![view isKindOfClass:[DriftView class]]) {
            return;
        }
        view.imeCaretVisible = visible != 0;
        view.imeCaretX = (CGFloat)x;
        view.imeCaretY = (CGFloat)y;
        view.imeCaretH = (CGFloat)h;
    }
}


struct MacA11yNode
{
    long long id = 0;
    int parent = -1;
    std::string role, name, value, hint, automationId;
    bool enabled = true, focused = false;
    int selectState = 0, expandState = 0, level = 0;
    double x = 0, y = 0, w = 0, h = 0, rangeMin = 0, rangeMax = 0;
};

static NSString *a11yRoleFor(const std::string &role)
{
    if (role == "button") return NSAccessibilityButtonRole;
    if (role == "textfield") return NSAccessibilityTextFieldRole;
    if (role == "combobox") return NSAccessibilityComboBoxRole;
    if (role == "scroll") return NSAccessibilityScrollAreaRole;
    if (role == "table") return NSAccessibilityTableRole;
    if (role == "tree") return NSAccessibilityOutlineRole;
    if (role == "treeitem" || role == "row") return NSAccessibilityRowRole;
    if (role == "dialog") return NSAccessibilityGroupRole;
    if (role == "menubar") return NSAccessibilityMenuBarRole;
    if (role == "menu") return NSAccessibilityMenuRole;
    if (role == "menuitem") return NSAccessibilityMenuItemRole;
    if (role == "separator") return NSAccessibilitySplitterRole;
    if (role == "checkbox" || role == "switch") return NSAccessibilityCheckBoxRole;
    if (role == "radio") return NSAccessibilityRadioButtonRole;
    if (role == "progress") return NSAccessibilityProgressIndicatorRole;
    if (role == "slider") return NSAccessibilitySliderRole;
    return NSAccessibilityGroupRole;
}

static bool a11yActionable(const std::string &role)
{
    return role == "button" || role == "menuitem" || role == "treeitem" || role == "row"
        || role == "checkbox" || role == "radio" || role == "switch"
        || role == "combobox" || role == "menu";
}

void php_drift_macos_a11y_push(Int hwnd, Array nodes)
{
    @autoreleasepool {
        NSWindow *window = g_windows[@(hwnd)];
        if (window == nil) {
            return;
        }
        DriftView *view = (DriftView *)window.contentView;
        if (![view isKindOfClass:[DriftView class]]) {
            return;
        }

        std::vector<MacA11yNode> src;
        const size_t n = nodes.count();
        src.reserve(n);
        for (size_t i = 0; i < n; i++) {
            Variant v = nodes.get((zend_ulong)i);
            if (!v.isArray()) {
                continue;
            }
            Array a = v;
            MacA11yNode nd;
            nd.id = (long long)a.get("id").toInt();
            nd.parent = (int)a.get("parent").toInt();
            nd.role = std::string(a.get("role").toCString());
            nd.name = std::string(a.get("name").toCString());
            nd.value = std::string(a.get("value").toCString());
            nd.hint = std::string(a.get("hint").toCString());
            nd.automationId = std::string(a.get("automationId").toCString());
            nd.enabled = a.get("enabled").toBool();
            nd.focused = a.get("focused").toBool();
            nd.selectState = (int)a.get("selectState").toInt();
            nd.expandState = (int)a.get("expandState").toInt();
            nd.level = (int)a.get("level").toInt();
            nd.x = a.get("x").toFloat();
            nd.y = a.get("y").toFloat();
            nd.w = a.get("w").toFloat();
            nd.h = a.get("h").toFloat();
            nd.rangeMin = a.get("rangeMin").toFloat();
            nd.rangeMax = a.get("rangeMax").toFloat();
            src.push_back(nd);
        }

        NSMutableDictionary<NSNumber *, DriftA11yElement *> *map = [[NSMutableDictionary alloc] init];
        NSMutableArray<DriftA11yElement *> *els = [[NSMutableArray alloc] init];
        const NSRect bounds = view.bounds;
        for (size_t i = 0; i < src.size(); i++) {
            const MacA11yNode &nd = src[i];
            DriftA11yElement *el = [[DriftA11yElement alloc] init];
            el.nodeId = nd.id;
            el.winId = (int)hwnd;
            el.nodeOrder = (int)i;
            el.nodeRole = a11yRoleFor(nd.role);
            el.nodeSubrole = nd.role == "dialog" ? NSAccessibilityDialogSubrole : nil;
            el.nodeLabel = [NSString stringWithUTF8String:nd.name.c_str()] ?: @"";
            el.nodeValue = [NSString stringWithUTF8String:nd.value.c_str()] ?: @"";
            el.nodeHelp = [NSString stringWithUTF8String:nd.hint.c_str()] ?: @"";
            el.nodeIdentifier = [NSString stringWithUTF8String:nd.automationId.c_str()] ?: @"";
            el.nodeEnabled = nd.enabled;
            el.nodeFocused = nd.focused;
            el.nodeSelect = nd.selectState;
            el.nodeExpand = nd.expandState;
            el.nodeLevel = nd.level;
            el.nodeMin = nd.rangeMin;
            el.nodeMax = nd.rangeMax;
            el.nodeIsRange = nd.role == "slider" || nd.role == "progress";
            el.nodeActionable = a11yActionable(nd.role);
            el.nodeEditable = nd.role == "textfield";
            // 逻辑坐标（左上原点）→ 视图坐标（左下原点）→ 屏幕坐标（点）
            NSRect vr = NSMakeRect(nd.x, bounds.size.height - nd.y - nd.h, nd.w, nd.h);
            NSRect wr = [view convertRect:vr toView:nil];
            el.nodeFrame = [window convertRectToScreen:wr];
            [els addObject:el];
            if (nd.id > 0) {
                map[@(nd.id)] = el;
            }
        }

        NSMutableArray<NSMutableArray *> *kidLists = [[NSMutableArray alloc] init];
        for (size_t i = 0; i < src.size(); i++) {
            [kidLists addObject:[[NSMutableArray alloc] init]];
        }
        NSMutableArray<DriftA11yElement *> *roots = [[NSMutableArray alloc] init];
        for (size_t i = 0; i < src.size(); i++) {
            DriftA11yElement *el = (DriftA11yElement *)els[i];
            const int p = src[i].parent;
            if (p >= 0 && p < (int)src.size()) {
                el.nodeParent = els[p];
                [(NSMutableArray *)kidLists[p] addObject:el];
            } else {
                el.nodeParent = view;
                [roots addObject:el];
            }
        }
        for (size_t i = 0; i < src.size(); i++) {
            DriftA11yElement *el = (DriftA11yElement *)els[i];
            el.nodeChildren = [(NSArray *)kidLists[i] copy];
        }

        NSDictionary<NSNumber *, DriftA11yElement *> *old = view.a11yElements;
        bool structural = old == nil || old.count != map.count;
        if (!structural) {
            for (NSNumber *k in map) {
                if (old[k] == nil) {
                    structural = true;
                    break;
                }
            }
        }
        if (structural) {
            view.a11yElements = map;
            view.a11yRoots = [roots copy];
            NSAccessibilityPostNotification(view, NSAccessibilityLayoutChangedNotification);
            return;
        }

        for (NSNumber *k in map) {
            DriftA11yElement *now = map[k];
            DriftA11yElement *was = old[k];
            if (was.nodeFocused != now.nodeFocused) {
                NSAccessibilityPostNotification(now, NSAccessibilityFocusedUIElementChangedNotification);
            }
            if (![was.nodeValue isEqualToString:now.nodeValue]) {
                NSAccessibilityPostNotification(now, NSAccessibilityValueChangedNotification);
            }
            if (![was.nodeLabel isEqualToString:now.nodeLabel]) {
                NSAccessibilityPostNotification(now, NSAccessibilityTitleChangedNotification);
            }
            // AppKit 没有通用的 Enabled/Expanded 通知常量：enabled 走 ValueChanged；
            // 行角色用 RowExpanded/RowCollapsed，其余可展开元素走 ValueChanged。
            if (was.nodeEnabled != now.nodeEnabled) {
                NSAccessibilityPostNotification(now, NSAccessibilityValueChangedNotification);
            }
            if (was.nodeExpand != now.nodeExpand) {
                const bool rowRole = [now.nodeRole isEqualToString:NSAccessibilityRowRole];
                NSAccessibilityPostNotification(now, rowRole
                    ? (now.nodeExpand ? NSAccessibilityRowExpandedNotification : NSAccessibilityRowCollapsedNotification)
                    : NSAccessibilityValueChangedNotification);
            }
            if (was.nodeSelect != now.nodeSelect) {
                id target = now.nodeParent != nil ? now.nodeParent : view;
                NSAccessibilityPostNotification(target, NSAccessibilitySelectedChildrenChangedNotification);
            }
            if (!NSEqualRects(was.nodeFrame, now.nodeFrame)) {
                NSAccessibilityPostNotification(view, NSAccessibilityLayoutChangedNotification);
            }
        }
        view.a11yElements = map;
        view.a11yRoots = [roots copy];
    }
}

void php_drift_macos_a11y_announce(Int hwnd, String message, Bool assertive)
{
    @autoreleasepool {
        NSString *text = toNSString(message);
        if (text.length == 0) {
            return;
        }
        NSWindow *window = g_windows[@(hwnd)];
        if (window == nil) {
            return;
        }
        NSView *view = window.contentView;
        if (view == nil) {
            return;
        }
        // VoiceOver 实时播报：礼貌型（Medium）排队、断言型（High）打断当前朗读。
        NSDictionary *userInfo = @{
            NSAccessibilityAnnouncementKey: text,
            NSAccessibilityPriorityKey: @(assertive ? NSAccessibilityPriorityHigh : NSAccessibilityPriorityMedium),
        };
        NSAccessibilityPostNotificationWithUserInfo(view, NSAccessibilityAnnouncementRequestedNotification, userInfo);
    }
}

void php_drift_macos_set_cursor(Int hwnd, Int shape)
{
    @autoreleasepool {
        NSWindow *window = g_windows[@(hwnd)];
        if (window == nil) {
            return;
        }

        // 编号 = `Drift\Input\CursorShape` 的 value（0 Default / 1 IBeam /
        // 2 PointingHand / 3 SizeAll / 4 SizeNS / 5 SizeWE / 6 Wait / 7 NotAllowed）。
        NSCursor *cursor = [NSCursor arrowCursor];
        switch ((int)shape) {
            case 1: cursor = [NSCursor IBeamCursor]; break;
            case 2: cursor = [NSCursor pointingHandCursor]; break;
            case 3: cursor = [NSCursor openHandCursor]; break;
            case 4: cursor = [NSCursor resizeUpDownCursor]; break;
            case 5: cursor = [NSCursor resizeLeftRightCursor]; break;
            // macOS 没有公开的"转圈"光标 API（busyButClickableCursor 是私有），
            // Wait 回退箭头：形状可见，只是不是转圈 —— 真机核对的已知差异。
            case 6: cursor = [NSCursor arrowCursor]; break;
            case 7: cursor = [NSCursor operationNotAllowedCursor]; break;
            default: break;
        }

        DriftView *view = (DriftView *)window.contentView;
        if ([view isKindOfClass:[DriftView class]]) {
            view.cursorShape = cursor;
            [window invalidateCursorRectsForView:view];
        }
        [cursor set];
    }
}

void php_drift_macos_set_frameless(Int hwnd, Int dragHeight)
{
    @autoreleasepool {
        NSWindow *window = g_windows[@(hwnd)];
        if (window == nil) {
            return;
        }

        // ObjC++ 里枚举不能隐式接 `int`：位运算结果必须显式转回 styleMask。
        if (dragHeight > 0) {
            window.styleMask = (NSWindowStyleMask)(window.styleMask & ~(NSUInteger)NSWindowStyleMaskTitled);
            window.movableByWindowBackground = YES;
        } else {
            window.styleMask = (NSWindowStyleMask)(window.styleMask | NSWindowStyleMaskTitled);
            window.movableByWindowBackground = NO;
        }
    }
}

void php_drift_macos_begin_drag(Int hwnd)
{
    @autoreleasepool {
        NSWindow *window = g_windows[@(hwnd)];
        if (window == nil) {
            return;
        }

        // 与 Win32 的 ReleaseCapture + WM_NCLBUTTONDOWN 同位：把这一次按下交给系统
        // 拖动，而不是把 movableByWindowBackground 常开（那会把整窗的点击都吃掉）。
        NSEvent *event = NSApp.currentEvent;
        if (event != nil) {
            [window performWindowDragWithEvent:event];
        }
    }
}

void php_drift_macos_fatal_box(String title, String body, String okLabel)
{
    @autoreleasepool {
        ensureApp();   // NSAlert 要一个活着的 NSApplication（可能在建窗之前就崩了）
        NSAlert *alert = [[NSAlert alloc] init];
        alert.messageText = toNSString(title);
        alert.informativeText = toNSString(body);
        alert.alertStyle = NSAlertStyleCritical;
        [alert addButtonWithTitle:buttonLabelOr(okLabel, @"OK")];
        [alert runModal];
    }
}

// ── 剪贴板 / 外部打开 ─────────────────────────────────────────────────────

Array php_drift_macos_clipboard_formats()
{
    Array out;
    @autoreleasepool {
        NSArray<NSPasteboardType> *types = [NSPasteboard generalPasteboard].types;
        zend_ulong index = 0;
        if (types != nil && [types containsObject:NSPasteboardTypeString]) {
            out.set((zend_ulong)index++, String("text/plain"));
        }
        if (types != nil && [types containsObject:NSPasteboardTypeHTML]) {
            out.set((zend_ulong)index++, String("text/html"));
        }
    }
    return out;
}

String php_drift_macos_clipboard_read_format(String format)
{
    @autoreleasepool {
        const std::string fmt(format.data(), format.length());
        NSPasteboardType type = nil;
        if (fmt == "text/plain") {
            type = NSPasteboardTypeString;
        } else if (fmt == "text/html") {
            type = NSPasteboardTypeHTML;
        }
        if (type == nil) {
            return String("");
        }
        NSString *value = [[NSPasteboard generalPasteboard] stringForType:type];
        const char *utf8 = value == nil ? nullptr : value.UTF8String;
        if (utf8 == nullptr) {
            return String("");
        }
        return String(utf8);
    }
}

Bool php_drift_macos_clipboard_write_formats(Array formats)
{
    @autoreleasepool {
        std::string text;
        std::string html;
        bool hasText = false;
        bool hasHtml = false;
        for (const auto &entry : formats) {
            String key = entry.key;
            String value = entry.value;
            std::string mime(key.data(), key.length());
            for (char &c : mime) {
                c = (char)std::tolower((unsigned char)c);
            }
            const std::string body(value.data(), value.length());
            if (mime == "text/plain") {
                text = body;
                hasText = true;
            } else if (mime == "text/html") {
                html = body;
                hasHtml = true;
            }
        }
        if (!hasText && !hasHtml) {
            return Bool(false);
        }

        NSPasteboard *pasteboard = [NSPasteboard generalPasteboard];
        // clearContents 只能调一次：每调一次清掉前面刚写的 type。
        [pasteboard clearContents];
        bool wrote = false;
        if (hasText) {
            if ([pasteboard setString:toNSString(String(text)) forType:NSPasteboardTypeString]) {
                wrote = true;
            }
        }
        if (hasHtml) {
            if ([pasteboard setString:toNSString(String(html)) forType:NSPasteboardTypeHTML]) {
                wrote = true;
            }
        }
        return Bool(wrote);
    }
}

Bool php_drift_macos_open_url(String url)
{
    @autoreleasepool {
        NSString *value = toNSString(url);
        if (value.length == 0) {
            return Bool(false);
        }
        NSURL *target = [NSURL URLWithString:value];
        if (target == nil) {
            return Bool(false);
        }

        // 同步返回成功与否：这是与 X11 `xdg-open` 后台派发的实质差别 ——
        // 那边只能证明"交给了系统"，这里拿得到系统的拒绝（无处理程序）。
#pragma clang diagnostic push
#pragma clang diagnostic ignored "-Wdeprecated-declarations"
        const BOOL ok = [NSWorkspace.sharedWorkspace openURL:target];
#pragma clang diagnostic pop
        return Bool(ok != NO);
    }
}

// ── 平台无关核心（与 win32 / x11 同名同契约） ─────────────────────────────

Int php_drift_thread_id()
{
    return (Int)pthread_self();
}

Int php_drift_io_start(Int threads)
{
    if (!drift::macos::startIoPipe()) {
        return (Int)0;
    }
    drift::io::setWakeHook([](void *) { drift::macos::ioWakeNotify(); }, nullptr);
    return (Int)drift::io::start((int)threads);
}

Bool php_drift_io_submit(Int id, String handler, Int intArg, String strArg)
{
    return (Bool)drift::io::submit(
        (int)id,
        std::string(handler.data(), handler.length()),
        (int)intArg,
        std::string(strArg.data(), strArg.length())
    );
}

String php_drift_io_poll()
{
    return String(drift::io::poll());
}

Int php_drift_io_threads()
{
    return (Int)drift::io::threads();
}

Int php_drift_io_handled()
{
    return (Int)drift::io::handled();
}

Int php_drift_io_stop()
{
    drift::io::stop();
    drift::io::setWakeHook(nullptr, nullptr);
    drift::macos::stopIoPipe();
    return (Int)0;
}

// ── 托盘（NSStatusItem / NSMenu） ─────────────────────────────────────────

/** 从已登记的五键数据重建 NSMenu；图标 remove / install 后菜单仍在（同 Win32 / Qt）。 */
static NSMenu *buildTrayMenu()
{
    if (g_trayItems.empty()) {
        return nil;
    }
    if (g_trayTarget == nil) {
        g_trayTarget = [[DriftTrayTarget alloc] init];
    }

    NSMenu *menu = [[NSMenu alloc] initWithTitle:@""];
    // 默认 autoenablesItems=YES 会按 target/action 覆盖 entry.enabled，禁用项又变可点。
    menu.autoenablesItems = NO;
    for (size_t i = 0; i < g_trayItems.size(); i++) {
        const MacTrayMenuItem &item = g_trayItems[i];
        if (item.separator) {
            [menu addItem:[NSMenuItem separatorItem]];
            continue;
        }
        NSMenuItem *entry = [[NSMenuItem alloc]
            initWithTitle:toNSString(String(item.label))
                   action:@selector(traySelect:)
            keyEquivalent:@""];
        entry.target = g_trayTarget;
        entry.tag = (NSInteger)item.id;
        entry.enabled = item.enabled;
        entry.state = item.checked ? NSControlStateValueOn : NSControlStateValueOff;
        [menu addItem:entry];
    }
    return menu;
}

static NSImage *trayImage(const std::string &icon)
{
    NSString *name = NSImageNameApplicationIcon;
    if (icon == "info") {
        name = NSImageNameInfo;
    } else if (icon == "warn" || icon == "error") {
        name = NSImageNameCaution;
    }
    NSImage *image = [NSImage imageNamed:name] ?: [NSImage imageNamed:NSImageNameApplicationIcon];
    // 状态栏按模板图渲染（跟随浅色 / 深色外观），不用应用彩色图标。
    [image setTemplate:YES];
    return image;
}

Bool php_drift_macos_tray_install(String tooltip, String icon)
{
    @autoreleasepool {
        ensureApp();
        if (g_trayItem == nil) {
            g_trayItem = [[NSStatusBar systemStatusBar]
                statusItemWithLength:NSVariableStatusItemLength];
        }
        if (g_trayItem == nil) {
            return Bool(false);
        }
        if (g_trayTarget == nil) {
            g_trayTarget = [[DriftTrayTarget alloc] init];
        }

        NSStatusBarButton *button = g_trayItem.button;
        button.image = trayImage(std::string(icon.data(), icon.length()));
        button.toolTip = toNSString(tooltip);
        button.target = g_trayTarget;
        button.action = @selector(trayActivate:);
        g_trayMenu = buildTrayMenu();
        g_trayItem.menu = g_trayMenu;

        if (g_trayRightMonitor == nil) {
            g_trayRightMonitor = [NSEvent addLocalMonitorForEventsMatchingMask:NSEventMaskRightMouseDown
                                                                       handler:^NSEvent *(NSEvent *event) {
                NSWindow *statusWindow = g_trayItem.button.window;
                if (statusWindow == nil || event.window != statusWindow) {
                    return event;
                }
                // 右键也弹同一份原生菜单；没有菜单时回到 context 激活。
                // 吞掉原事件，wait() 每轮先查队列，不会被这一吞卡住。
                if (g_trayMenu != nil) {
                    [g_trayItem popUpStatusItemMenu:g_trayMenu];
                } else {
                    pushTrayActivation("context");
                }
                return (NSEvent *)nil;
            }];
        }

        return Bool(true);
    }
}

void php_drift_macos_tray_remove()
{
    @autoreleasepool {
        if (g_trayRightMonitor != nil) {
            [NSEvent removeMonitor:g_trayRightMonitor];
            g_trayRightMonitor = nil;
        }
        if (g_trayItem != nil) {
            [[NSStatusBar systemStatusBar] removeStatusItem:g_trayItem];
            g_trayItem = nil;
        }
        // 菜单数据不跟着图标走：重装后菜单仍在（同 Win32 / Qt）。
        g_trayMenu = nil;
    }
}

Bool php_drift_macos_tray_set_menu(Array items)
{
    @autoreleasepool {
        if (g_trayTarget == nil) {
            g_trayTarget = [[DriftTrayTarget alloc] init];
        }
        std::vector<MacTrayMenuItem> next;
        size_t n = items.count();
        next.reserve(n);
        for (size_t i = 0; i < n; i++) {
            Variant v = items.get((zend_ulong)i);
            if (!v.isArray()) {
                continue;
            }
            Array a = v;
            MacTrayMenuItem item;
            item.id = (int)a.get("id").toInt();
            item.label = std::string(a.get("label").toCString());
            item.enabled = a.get("enabled").toBool();
            item.checked = a.get("checked").toBool();
            item.separator = a.get("separator").toBool();
            next.push_back(item);
        }

        g_trayItems.swap(next);
        g_trayMenu = buildTrayMenu();
        if (g_trayItem != nil) {
            g_trayItem.menu = g_trayMenu;
        }

        return Bool(true);
    }
}

// ── 系统通知（UNUserNotificationCenter） ─────────────────────────────────

static id g_notifyDelegate = nil;

@interface DriftNotifyDelegate : NSObject <UNUserNotificationCenterDelegate>
@end

@implementation DriftNotifyDelegate
- (void)userNotificationCenter:(UNUserNotificationCenter *)center
       willPresentNotification:(UNNotification *)notification
         withCompletionHandler:(void (^)(UNNotificationPresentationOptions))completionHandler
{
    (void)center;
    (void)notification;
    completionHandler(UNNotificationPresentationOptionBanner | UNNotificationPresentationOptionList);
}
@end

Bool php_drift_macos_notify(String title, String body, String icon)
{
    (void)icon;
    @autoreleasepool {
        NSString *bundleId = NSBundle.mainBundle.bundleIdentifier;
        if (bundleId == nil || bundleId.length == 0) {
            return Bool(false);
        }
        if (NSClassFromString(@"UNUserNotificationCenter") == nil) {
            return Bool(false);
        }

        UNUserNotificationCenter *center = [UNUserNotificationCenter currentNotificationCenter];
        if (g_notifyDelegate == nil) {
            g_notifyDelegate = [[DriftNotifyDelegate alloc] init];
            center.delegate = (DriftNotifyDelegate *)g_notifyDelegate;
        }

        UNMutableNotificationContent *content = [[UNMutableNotificationContent alloc] init];
        content.title = toNSString(title);
        content.body = toNSString(body);
        content.sound = [UNNotificationSound defaultSound];
        NSString *identifier = [[NSUUID UUID] UUIDString];
        UNNotificationRequest *request = [UNNotificationRequest requestWithIdentifier:identifier
                                                                              content:content
                                                                              trigger:nil];

        [center getNotificationSettingsWithCompletionHandler:^(UNNotificationSettings *settings) {
            if (settings.authorizationStatus == UNAuthorizationStatusNotDetermined) {
                [center requestAuthorizationWithOptions:(UNAuthorizationOptionAlert | UNAuthorizationOptionSound)
                                      completionHandler:^(BOOL granted, NSError *error) {
                    (void)error;
                    if (granted) {
                        [center addNotificationRequest:request withCompletionHandler:nil];
                    }
                }];
            } else if (settings.authorizationStatus == UNAuthorizationStatusAuthorized
                       || settings.authorizationStatus == UNAuthorizationStatusProvisional) {
                [center addNotificationRequest:request withCompletionHandler:nil];
            }
        }];
        return Bool(true);
    }
}

// ── 图片解码（ImageIO → RGBA） ────────────────────────────────────────────

Array php_drift_image_decode(String path, Int maxWidth)
{
    @autoreleasepool {
        Array out;

        NSString *file = toNSString(path);
        NSURL *url = [NSURL fileURLWithPath:file];
        CGImageSourceRef source = CGImageSourceCreateWithURL((__bridge CFURLRef)url, nullptr);
        if (source == nullptr) {
            return out;
        }

        CGImageRef image = CGImageSourceCreateImageAtIndex(source, 0, nullptr);
        CFRelease(source);
        if (image == nullptr) {
            return out;
        }

        size_t width = CGImageGetWidth(image);
        size_t height = CGImageGetHeight(image);
        if (width == 0 || height == 0) {
            CGImageRelease(image);
            return out;
        }

        if (maxWidth > 0 && (size_t)maxWidth < width) {
            height = height * (size_t)maxWidth / width;
            width = (size_t)maxWidth;
            if (height == 0) {
                height = 1;
            }
        }

        std::vector<unsigned char> buffer(width * height * 4U, 0);
        CGColorSpaceRef space = CGColorSpaceCreateDeviceRGB();
        CGContextRef context = CGBitmapContextCreate(
            buffer.data(),
            width,
            height,
            8,
            width * 4U,
            space,
            (uint32_t)(kCGImageAlphaPremultipliedLast | kCGBitmapByteOrder32Big)
        );
        CGColorSpaceRelease(space);

        if (context == nullptr) {
            CGImageRelease(image);
            return out;
        }

        CGContextDrawImage(context, CGRectMake(0, 0, (CGFloat)width, (CGFloat)height), image);
        CGContextRelease(context);
        CGImageRelease(image);

        out.set("w", (Int)width);
        out.set("h", (Int)height);
        out.set("rgba", String(std::string((const char *)buffer.data(), buffer.size())));
        return out;
    }
}
