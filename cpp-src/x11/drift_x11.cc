#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <errno.h>
#include <stdint.h>
#include <unistd.h>
#include <fcntl.h>
#include <signal.h>
#include <sys/stat.h>
#include <sys/select.h>
#include <sys/time.h>
#include <time.h>
#include <locale.h>
#include <dlfcn.h>
#include <deque>
#include <string>
#include <unordered_map>
#include <utility>
#include <vector>
#include <phpx.h>

// 跨平台 IO 线程池（core 是平台无关池体）+ Linux 自管道唤醒钩子。
// ★ io_pool.h 在 ../core/（app 工程是 cpp-src/x11 → cpp-src/core；probe 工程是
//   native/ → core/，两边相对位置一致）。io_wake.h 与本文件同目录。
#include "../core/io_pool.h"
#include "io_wake.h"
#include "image_decode.h"
#include "clipboard.h"
#include "system_appearance.h"
#include "a11y.h"

using php::Array;
using php::Bool;
using php::Float;
using php::Int;
using php::String;

extern "C" {
    typedef struct _XDisplay Display;
    typedef struct _XVisualInfo Visual;
    typedef struct _XImage XImage;
    typedef unsigned long Window;
    typedef unsigned long Atom;
    typedef unsigned long GC;
    typedef unsigned long Time;
    typedef unsigned long KeySym;
    typedef int Bool_;
    typedef char *XPointer;   // Xlib.h: XIM 回调的 clientData / callData 类型

    struct XErrorEvent {
        int type;
        Display *display;
        unsigned long serial;
        unsigned char error_code;
        unsigned char request_code;
        unsigned char minor_code;
        unsigned long resourceid;
    };
    typedef int (*XErrorHandler)(Display *, XErrorEvent *);
    XErrorHandler XSetErrorHandler(XErrorHandler handler);

    // Xlib XEvent 是 192 字节的 union；布局是稳定 C ABI。
    union XEvent {
        long pad[24];
        struct { int type; unsigned long serial; Bool_ send_event; Display *display; Window window; } any;
        // ★ 字段与 Xlib.h 逐字节一致：button/motion/key 的 window 后还有 root，configure
        //   还有 event。少写一个 Window ⇒ 之后全部错位 8 字节（真实键盘/鼠标读出 x_root
        //   和 y_root；合成探针若两边同错则看不出来）。
        struct { int type; unsigned long serial; Bool_ send_event; Display *display;
                 Window event, window; int x, y, width, height, border_width;
                 Window above; Bool_ override_redirect; } configure;
        struct { int type; unsigned long serial; Bool_ send_event; Display *display;
                 Window window, root, subwindow; Time time; int x, y, x_root, y_root;
                 unsigned int state, button; Bool_ same_screen; } button;
        struct { int type; unsigned long serial; Bool_ send_event; Display *display;
                 Window window, root, subwindow; Time time; int x, y, x_root, y_root;
                 unsigned int state; char is_hint; Bool_ same_screen; } motion;
        struct { int type; unsigned long serial; Bool_ send_event; Display *display;
                 Window window, root, subwindow; Time time; int x, y, x_root, y_root;
                 unsigned int state; unsigned int keycode; Bool_ same_screen; } key;
        struct { int type; unsigned long serial; Bool_ send_event; Display *display; Window window;
                 Atom message_type; int format; long data[5]; } client;
        struct { int type; unsigned long serial; Bool_ send_event; Display *display; Window window;
                 int mode; int detail; } focus;
        struct { int type; unsigned long serial; Bool_ send_event; Display *display;
                 Window requestor; Atom selection; Atom target; Atom property; Time time; } selection;
    };

    Display *XOpenDisplay(const char *name);
    int XCloseDisplay(Display *d);
    int XConnectionNumber(Display *d);
    Window XDefaultRootWindow(Display *d);
    Visual *XDefaultVisual(Display *d, int screen);
    unsigned int XDefaultDepth(Display *d, int screen);
    Window XCreateSimpleWindow(Display *d, Window parent, int x, int y, unsigned int w, unsigned int h,
                               unsigned int bw, unsigned long border, unsigned long bg);
    int XStoreName(Display *d, Window w, const char *name);
    int XSelectInput(Display *d, Window w, long mask);
    int XMapWindow(Display *d, Window w);
    int XUnmapWindow(Display *d, Window w);
    int XFlush(Display *d);
    int XSync(Display *d, Bool_ discard);
    int XPending(Display *d);
    int XNextEvent(Display *d, XEvent *ev);
    GC XCreateGC(Display *d, Window drawable, unsigned long mask, void *values);
    int XFreeGC(Display *d, GC gc);
    XImage *XCreateImage(Display *d, Visual *visual, unsigned int depth, int format, int offset,
                         char *data, unsigned int w, unsigned int h, int bitmap_pad, int bytes_per_line);
    int XPutImage(Display *d, Window drawable, GC gc, XImage *image, int src_x, int src_y,
                  int dest_x, int dest_y, unsigned int w, unsigned int h);
    int XDestroyWindow(Display *d, Window w);
    int XGetGeometry(Display *d, unsigned long drawable, Window *root, int *x, int *y,
                     unsigned int *w, unsigned int *h, unsigned int *bw, unsigned int *depth);
    Atom XInternAtom(Display *d, const char *name, Bool_ only_if_exists);
    int XSetWMProtocols(Display *d, Window w, Atom *protocols, int count);
    KeySym XKeycodeToKeysym(Display *d, unsigned int keycode, int index);

    // 窗口管理（ICCCM / EWMH）：尺寸提示、几何、状态。Xlib 结构是稳定 C ABI。
    struct XSizeHints {
        long flags;
        int x, y, width, height;
        int min_width, min_height, max_width, max_height;
        int width_inc, height_inc;
        int min_aspect_num, min_aspect_den, max_aspect_num, max_aspect_den;
        int base_width, base_height;
        int win_gravity;
    };
    int XSetWMNormalHints(Display *d, Window w, XSizeHints *hints);
    int XGetWMNormalHints(Display *d, Window w, XSizeHints *hints, long *supplied_return);
    int XMoveResizeWindow(Display *d, Window w, int x, int y, unsigned int width, unsigned int height);
    int XIconifyWindow(Display *d, Window w, int screen_number);
    int XDefaultScreen(Display *d);
    int XSendEvent(Display *d, Window w, Bool_ propagate, long event_mask, XEvent *event_send);
    int XGetWindowProperty(Display *d, Window w, Atom property, long long_offset, long long_length,
                           Bool_ del, Atom req_type, Atom *actual_type_return, int *actual_format_return,
                           unsigned long *nitems_return, unsigned long *bytes_after_return,
                           unsigned char **prop_return);
    int XFree(void *data);

    // XIM：候选窗定位 + 组字（提交串）；预编辑串与候选窗由输入法自绘。
    typedef struct _XIM *XIM;
    typedef struct _XIC *XIC;
    typedef unsigned long XIMStyle;
    typedef void *XVaNestedList;
    typedef int Status;
    struct XPoint { short x, y; };
    struct XRectangle { short x, y; unsigned short width, height; };
    XIM XOpenIM(Display *d, void *rms, char *res_name, char *res_class);
    int XCloseIM(XIM im);
    XIC XCreateIC(XIM im, ...);
    void XDestroyIC(XIC ic);
    int XSetICFocus(XIC ic);
    int XUnsetICFocus(XIC ic);
    int XSetICValues(XIC ic, ...);
    XVaNestedList XVaCreateNestedList(int unused, ...);
    char *XSetLocaleModifiers(const char *modifier_list);
    int XFilterEvent(XEvent *event, Window window);
    int Xutf8LookupString(XIC ic, const XEvent *event, char *buffer_return, int bytes_buffer,
                          KeySym *keysym_return, Status *status_return);

    // XIM 回调风格（客户端自绘预编辑串）：结构布局取自 Xlib.h（x86_64 下固定 ABI）。
    typedef void (*XIMProc)(XIM, void *, void *);
    typedef struct { void *client_data; XIMProc callback; } XIMCallback;
    typedef struct _XIMText {
        unsigned short length;
        void *feedback;
        int encoding_is_wchar;
        union { char *multi_byte; wchar_t *wide_char; } string;
    } XIMText;
    typedef struct {
        int caret;
        int chg_first;
        int chg_length;
        XIMText *text;
    } XIMPreeditDrawCallbackStruct;
    typedef struct {
        int position;
        int direction;
        int style;
    } XIMPreeditCaretCallbackStruct;
    typedef struct { int caret_position; } XIMPreeditStartCallbackStruct;

    // X resource manager：Xft.dpi 是 X11 事实上的缩放比例来源（XSETTINGS 会同步写它）。
    char *XGetDefault(Display *d, const char *program, const char *option);
    // 标准 cursor font：XC_* 是字形编号，XCreateFontCursor 从默认光标字体加载。
    unsigned long XCreateFontCursor(Display *d, unsigned int shape);
    int XDefineCursor(Display *d, Window w, unsigned long cursor);
    int XFreeCursor(Display *d, unsigned long cursor);
    int XQueryPointer(Display *d, Window w, Window *root_return, Window *child_return,
                      int *root_x, int *root_y, int *win_x, int *win_y,
                      unsigned int *mask_return);
    int XChangeProperty(Display *d, Window w, Atom property, Atom type, int format,
                        int mode, const unsigned char *data, int nelements);
    int XQueryTree(Display *d, Window w, Window *root_return, Window *parent_return,
                   Window **children_return, unsigned int *nchildren_return);
    int XMapRaised(Display *d, Window w);
    int XTranslateCoordinates(Display *d, Window src, Window dest, int src_x, int src_y,
                              int *dest_x, int *dest_y, Window *child_return);
    int XConvertSelection(Display *d, Atom selection, Atom target, Atom property,
                          Window requestor, Time time);

    unsigned long pthread_self(void);
}

// EWMH / ICCCM 常量（Xutil.h / Xatom.h 的数值，避免引入整套头）。
static const long X11_PMIN_SIZE = 1L << 4;      // XSizeHints.flags 的 min_width/min_height 有效位
static const long X11_SUBSTRUCTURE_REDIRECT = 1L << 20;
static const long X11_SUBSTRUCTURE_NOTIFY = 1L << 19;
static const unsigned long XA_ATOM_TYPE = 4;     // XGetWindowProperty 的 req_type：XA_ATOM
static const int CLIENT_MESSAGE = 33;            // XEvent.type：ClientMessage
static const int SELECTION_NOTIFY = 31;          // XEvent.type：SelectionNotify（XDND 取 uri-list）
static const int FOCUS_OUT = 10;                 // XEvent.type：FocusOut（失焦，对应 WM_ACTIVATE/WA_INACTIVE）
static const int NOTIFY_NORMAL = 0;              // XFocusChangeEvent.mode：正常切换（排除 Grab/Ungrab 的临时失焦）
static const int NOTIFY_INFERIOR = 2;            // XFocusChangeEvent.detail：焦点移到子窗口（窗口内部控件间移动，不算"用户切走"）
static const long FOCUS_CHANGE_MASK = 1L << 21;  // XSelectInput：FocusChangeMask
static const long WM_STATE_ICONIC = 3;           // ICCCM WM_STATE 的 IconicState
static const int PROP_REPLACE = 0;               // XChangeProperty mode：PropModeReplace
static const int PROP_FORMAT_32 = 32;            // XChangeProperty format：32 位
static const int XA_CARDINAL_TYPE = 6;           // XChangeProperty type：XA_CARDINAL
static const long MOVERESIZE_MOVE = 8;           // EWMH _NET_WM_MOVERESIZE 的 move 操作
static const int BUTTON1_MASK = 1 << 8;          // XEvent.state：Button1Mask（拖动发起键）
static const int BUTTON1 = 1;                    // _NET_WM_MOVERESIZE 的 button 参数

// XC_* 标准光标字形编号（Xcursorfont.h 的稳定数值，避免引入整套头）。
// 与 Drift\Input\CursorShape 的 value 一一对应，改动须两处同步。
static const unsigned int XC_SHAPES[8] = {
    68,   // Default      → left_ptr
    152,  // IBeam        → xterm
    156,  // PointingHand → hand2
    116,  // SizeAll      → fleur
    116,  // SizeNS       → fleur（X 标准字体无专用上下箭头，近似）
    108,  // SizeWE       → sb_h_double_arrow
    150,  // Wait         → watch
    0,    // NotAllowed   → X_cursor
};

// XIM 常量取自 Xlib.h（值是稳定 ABI，避免为几个宏引入整套 X 头）。
static const char *const XNInputStyle = "inputStyle";
static const char *const XNClientWindow = "clientWindow";
static const char *const XNFocusWindow = "focusWindow";
static const char *const XNPreeditAttributes = "preeditAttributes";
static const char *const XNPreeditStartCallback = "preeditStartCallback";
static const char *const XNPreeditDoneCallback = "preeditDoneCallback";
static const char *const XNPreeditDrawCallback = "preeditDrawCallback";
static const char *const XNPreeditCaretCallback = "preeditCaretCallback";
static const char *const XNArea = "area";
static const char *const XNSpotLocation = "spotLocation";
static const XIMStyle XIM_PREEDIT_POSITION = 0x0004L;
static const XIMStyle XIM_PREEDIT_CALLBACKS = 0x0002L;
static const XIMStyle XIM_STATUS_NOTHING = 0x0400L;

// Xutf8LookupString 状态（XBufferOverflow / XLookupChars / XLookupKeySym / XLookupBoth 的稳定数值）。
static const int LOOKUP_OVERFLOW = -1;
static const int LOOKUP_CHARS = 2;
static const int LOOKUP_KEYSYM = 3;
static const int LOOKUP_BOTH = 4;

static Display *g_display = nullptr;
static Atom g_wmDelete = 0;
static XIM g_xim = nullptr;

/** 一个窗口的 XIC：只在正在编辑输入框时存在；spot 缓存避免每帧重发 XIM 协议消息。 */
struct XicSlot
{
    XIC ic = nullptr;
    bool spotSet = false;
    float x = 0.0f;
    float y = 0.0f;
    float h = 0.0f;
    // 回调风格（XIMPreeditCallbacks）：预编辑串由框架画下划线；位置风格时以下字段不用
    bool callbacks = false;
    std::string preedit;         // 当前预编辑串（UTF-8，按 codepoint 增删）
    int caret = 0;               // 组字内光标（codepoint 下标）
    bool preeditDirty = false;   // wait() 要吐一条 ime preedit
    bool wasComposing = false;   // Done 前组字过：下一 KeyPress 带 XLookupChars = 提交
};
static std::unordered_map<Window, XicSlot> g_ics;

static std::string utf8EncodeCodepoint(unsigned long cp)
{
    std::string s;
    if (cp < 0x80) {
        s += (char)cp;
    } else if (cp < 0x800) {
        s += (char)(0xc0 | (cp >> 6));
        s += (char)(0x80 | (cp & 0x3f));
    } else if (cp < 0x10000) {
        s += (char)(0xe0 | (cp >> 12));
        s += (char)(0x80 | ((cp >> 6) & 0x3f));
        s += (char)(0x80 | (cp & 0x3f));
    } else {
        s += (char)(0xf0 | (cp >> 18));
        s += (char)(0x80 | ((cp >> 12) & 0x3f));
        s += (char)(0x80 | ((cp >> 6) & 0x3f));
        s += (char)(0x80 | (cp & 0x3f));
    }
    return s;
}

static int utf8LeadLength(unsigned char lead)
{
    if (lead >= 0xf0) return 4;
    if (lead >= 0xe0) return 3;
    if (lead >= 0xc0) return 2;
    return 1;
}

static std::vector<std::string> utf8SplitCodepoints(const std::string &s)
{
    std::vector<std::string> out;
    size_t i = 0;
    while (i < s.size()) {
        int n = utf8LeadLength((unsigned char)s[i]);
        if (i + (size_t)n > s.size()) {
            n = (int)(s.size() - i);
        }
        out.push_back(s.substr(i, (size_t)n));
        i += (size_t)n;
    }
    return out;
}

/** codepoint 下标 → UTF-8 字节偏移（ImeEvent 的偏移口径） */
static int utf8ByteOffsetForCodepoint(const std::string &s, int index)
{
    if (index <= 0) {
        return 0;
    }
    int count = 0;
    size_t i = 0;
    while (i < s.size() && count < index) {
        int n = utf8LeadLength((unsigned char)s[i]);
        if (i + (size_t)n > s.size()) {
            n = (int)(s.size() - i);
        }
        i += (size_t)n;
        count++;
    }
    return (int)i;
}

static Array imeEventArray(Window win, const char *phase, const std::string &text, int caret, int selection)
{
    Array out;
    out.set("hwnd", (Int)(uintptr_t)win);
    out.set("type", "ime");
    out.set("phase", String(phase));
    out.set("text", String(text));
    out.set("caret", (Int)caret);
    out.set("selection", (Int)selection);
    return out;
}

// XIM 回调只更新槽、发事件留给 wait()：回调在 XFilterEvent 内部同步跑，不能回调 PHP。
static int imePreeditStart(XIM im, XPointer clientData, XPointer callData)
{
    (void)im;
    (void)callData;
    const auto it = g_ics.find((Window)(uintptr_t)clientData);
    if (it == g_ics.end()) {
        return 0;
    }
    XicSlot &slot = it->second;
    slot.preedit.clear();
    slot.caret = 0;
    slot.wasComposing = true;
    return 0;
}

static void imePreeditDone(XIM im, XPointer clientData, XPointer callData)
{
    (void)im;
    (void)callData;
    const auto it = g_ics.find((Window)(uintptr_t)clientData);
    if (it == g_ics.end()) {
        return;
    }
    XicSlot &slot = it->second;
    slot.preedit.clear();
    slot.caret = 0;
    slot.preeditDirty = true;   // 非提交路径（如 ESC 取消）由 wait 吐空 preedit
    slot.wasComposing = true;   // 提交路径：紧随的 KeyPress 带文本时转为 ime commit
}

static void imePreeditDraw(XIM im, XPointer clientData, XPointer callData)
{
    (void)im;
    const auto it = g_ics.find((Window)(uintptr_t)clientData);
    if (it == g_ics.end() || callData == nullptr) {
        return;
    }
    const XIMPreeditDrawCallbackStruct *draw = (const XIMPreeditDrawCallbackStruct *)callData;
    XicSlot &slot = it->second;

    std::vector<std::string> cps = utf8SplitCodepoints(slot.preedit);
    int first = draw->chg_first < 0 ? 0 : draw->chg_first;
    if (first > (int)cps.size()) {
        first = (int)cps.size();
    }
    int last = first + (draw->chg_length > 0 ? draw->chg_length : 0);
    if (last > (int)cps.size()) {
        last = (int)cps.size();
    }

    std::vector<std::string> added;
    if (draw->text != nullptr && draw->text->length > 0) {
        std::string raw;
        if (draw->text->encoding_is_wchar != 0) {
            const wchar_t *w = draw->text->string.wide_char;
            if (w != nullptr) {
                for (int i = 0; i < (int)draw->text->length; i++) {
                    raw += utf8EncodeCodepoint((unsigned long)w[i]);
                }
            }
        } else if (draw->text->string.multi_byte != nullptr) {
            raw.assign(draw->text->string.multi_byte, (size_t)draw->text->length);
        }
        added = utf8SplitCodepoints(raw);
    }

    cps.erase(cps.begin() + first, cps.begin() + last);
    cps.insert(cps.begin() + first, added.begin(), added.end());
    slot.preedit.clear();
    for (const std::string &cp : cps) {
        slot.preedit += cp;
    }
    slot.caret = draw->caret < 0 ? 0 : draw->caret;
    if (slot.caret > (int)cps.size()) {
        slot.caret = (int)cps.size();
    }
    slot.preeditDirty = true;
    slot.wasComposing = true;
}

static void imePreeditCaret(XIM im, XPointer clientData, XPointer callData)
{
    (void)im;
    const auto it = g_ics.find((Window)(uintptr_t)clientData);
    if (it == g_ics.end() || callData == nullptr) {
        return;
    }
    const XIMPreeditCaretCallbackStruct *caret = (const XIMPreeditCaretCallbackStruct *)callData;
    XicSlot &slot = it->second;
    slot.caret = caret->position < 0 ? 0 : caret->position;
    slot.preeditDirty = true;
}

/** 取一条待吐的预编辑串更新；空串 = Done 后无提交（取消）。调用点：wait() 顶部与 XFilterEvent 之后 */
static bool popImePreedit(Array &out)
{
    for (auto &entry : g_ics) {
        XicSlot &slot = entry.second;
        if (!slot.callbacks || !slot.preeditDirty) {
            continue;
        }
        slot.preeditDirty = false;
        if (slot.preedit.empty()) {
            slot.wasComposing = false;
        }
        const int caret = utf8ByteOffsetForCodepoint(slot.preedit, slot.caret);
        out = imeEventArray(entry.first, "preedit", slot.preedit, caret, 0);
        return true;
    }
    return false;
}

// KeyPress 一次要吐两条事件（key 给加速键 / char 给文本），而 XNextEvent
// 一次只返回一条 ⇒ 文本暂存到下一次 wait()。与 Win32 的 WM_KEYDOWN→WM_CHAR
// 同序；ctrl/alt 组合不产生文本（与 WM_CHAR 的行为一致）。XIM 提交串可多字符。
static std::string g_pendingText;

// IO 唤醒与文本同理：一次 wait 只吐一条事件，select 可能同时被真 X 事件和
// 唤醒管道叫醒 ⇒ 真事件优先，唤醒先记在这里，下一轮 wait 吐（与 Win32 的
// consumeWake「真事件 > 唤醒」同序）。管道字节已 drain，标记是唯一的暂存处。
static bool g_wakePending = false;

// 终止信号（A311）：处理函数里不能进 PHP（async-signal-safe），只记原因 + 叫醒
// select 管道；`php_drift_x11_wait()` 在循环顶吐出 `exit-request` 事件，由 PHP 侧
// 询问应用 + 走正常退出收尾（EventLoop → WindowSet::run finally 持久化）。
static volatile sig_atomic_t g_exitSignal = 0;
static bool g_exitSignalHandlers = false;

static void driftX11ExitSignal(int sig)
{
    g_exitSignal = sig;
    drift::x11::ioWakeNotify();
}

static void installExitSignalHandlers()
{
    if (g_exitSignalHandlers) {
        return;
    }
    g_exitSignalHandlers = true;
    struct sigaction sa;
    memset(&sa, 0, sizeof(sa));
    sa.sa_handler = driftX11ExitSignal;
    sigemptyset(&sa.sa_mask);
    sa.sa_flags = 0;   // 不 SA_RESTART：select 被打断也要尽快回到循环顶消费退出标志
    ::sigaction(SIGTERM, &sa, nullptr);
    ::sigaction(SIGINT, &sa, nullptr);
}

// 托盘助手（yad）的事件 FIFO：读端进 select，写端只用于挡住 EOF（没有写端时
// select 会一直报可读，泵会空转）。事件行在桥内排队，wait() 逐条吐给 PHP。
static int g_trayFd = -1;
static int g_trayKeepFd = -1;
static std::string g_trayPath;
static std::string g_trayPartial;
static std::deque<std::string> g_trayLines;

// X11 默认错误处理是 abort；死句柄在关窗竞态里是正常路径，必须吞掉。
static int xErrorHandler(Display *d, XErrorEvent *e)
{
    (void)d;
    fprintf(stderr, "[X11] error code=%d request=%d resource=%lu\n",
            (int)e->error_code, (int)e->request_code, e->resourceid);
    return 0;
}

static Display *display()
{
    if (g_display == nullptr) {
        g_display = XOpenDisplay(nullptr);
        if (g_display != nullptr) {
            XSetErrorHandler(xErrorHandler);
            g_wmDelete = XInternAtom(g_display, "WM_DELETE_WINDOW", 0);
        }
    }
    return g_display;
}

/** 懒建 XIM：没有输入方法的服务器（Xvfb）会返回 null，调用方安静降级。 */
static XIM xim()
{
    if (g_xim == nullptr && g_display != nullptr) {
        // XOpenIM 看进程 locale 与 XMODIFIERS：PHP 进程默认 POSIX locale 下必返 null。
        static bool localeReady = false;
        if (!localeReady) {
            localeReady = true;
            setlocale(LC_CTYPE, "");
            XSetLocaleModifiers("");
        }
        g_xim = XOpenIM(g_display, nullptr, nullptr, nullptr);
    }
    return g_xim;
}

/**
 * KeySym → UTF-8 字节（写进 out，返回字节数；0 = 这个键不产生文本）。
 *
 * ★ 不用 XLookupString：它的输出随进程 locale 变，CI/本地 locale 不同就会
 *   让同一份按键得到不同字节。X11 的 KeySym 对 ASCII/Latin-1 有固定数值，
 *   现代输入法上屏的 Unicode 走 0x01000000 + codepoint —— 直接映射是确定的。
 */
static int utf8FromKeySym(KeySym sym, char *out)
{
    unsigned long cp = 0;
    if (sym >= 0x20 && sym <= 0x7e) {
        cp = (unsigned long)sym;
    } else if (sym >= 0xa0 && sym <= 0xff) {
        cp = (unsigned long)sym;
    } else if (sym >= 0x01000000UL && sym <= 0x0100ffffUL) {
        cp = (unsigned long)(sym - 0x01000000UL);
    } else {
        return 0;
    }
    if (cp < 0x80) {
        out[0] = (char)cp;
        return 1;
    }
    if (cp < 0x800) {
        out[0] = (char)(0xc0 | (cp >> 6));
        out[1] = (char)(0x80 | (cp & 0x3f));
        return 2;
    }
    if (cp < 0x10000) {
        out[0] = (char)(0xe0 | (cp >> 12));
        out[1] = (char)(0x80 | ((cp >> 6) & 0x3f));
        out[2] = (char)(0x80 | (cp & 0x3f));
        return 3;
    }
    out[0] = (char)(0xf0 | (cp >> 18));
    out[1] = (char)(0x80 | ((cp >> 12) & 0x3f));
    out[2] = (char)(0x80 | ((cp >> 6) & 0x3f));
    out[3] = (char)(0x80 | (cp & 0x3f));
    return 4;
}

static const char *keyName(KeySym sym)
{
    static char buf[2] = {0, 0};
    // 字母归一成大写（与 Win32 keyNameFromVk 一致）；KeyChord::make 也会归一，
    // 但桥层先统一能让两平台的事件数组逐字段相同，便于交叉比对。
    if ((sym >= 'a' && sym <= 'z') || (sym >= 'A' && sym <= 'Z')) {
        buf[0] = (char)(sym >= 'a' ? sym - ('a' - 'A') : sym);
        return buf;
    }
    if (sym >= '0' && sym <= '9') {
        buf[0] = (char)sym;
        return buf;
    }
    switch (sym) {
        case 0x0020: return "Space";
        case 0xff0d: return "Enter";
        case 0xff1b: return "Escape";
        case 0xff08: return "Backspace";
        case 0xff09: return "Tab";
        case 0xffff: return "Delete";
        case 0xff51: return "Left";
        case 0xff52: return "Up";
        case 0xff53: return "Right";
        case 0xff54: return "Down";
        case 0xff50: return "Home";
        case 0xff57: return "End";
        case 0xff55: return "PageUp";
        case 0xff56: return "PageDown";
        // XK_F1..F12 连续：0xffbe + (n-1)。
        case 0xffbe: return "F1";  case 0xffbf: return "F2";
        case 0xffc0: return "F3";  case 0xffc1: return "F4";
        case 0xffc2: return "F5";  case 0xffc3: return "F6";
        case 0xffc4: return "F7";  case 0xffc5: return "F8";
        case 0xffc6: return "F9";  case 0xffc7: return "F10";
        case 0xffc8: return "F11"; case 0xffc9: return "F12";
        default: return "";
    }
}

// 非拉丁布局（Cyrillic / 希腊 / 阿拉伯…）下 Ctrl/Alt+字母的 keysym 不是 ASCII，
// keyName(sym) 给空；快捷键按**物理位**匹配（与 Win32 VK / macOS keyCode 同口径），
// 用 X11 标准 keycode 表（evdev keycode + 8）补名 —— 只在 ctrl/alt 组合时启用，
// 普通字符输入仍走 keysym / 文本。
static const char *physicalKeyName(unsigned int keycode)
{
    switch (keycode) {
        case 10: return "1"; case 11: return "2"; case 12: return "3";
        case 13: return "4"; case 14: return "5"; case 15: return "6";
        case 16: return "7"; case 17: return "8"; case 18: return "9";
        case 19: return "0";
        case 24: return "Q"; case 25: return "W"; case 26: return "E";
        case 27: return "R"; case 28: return "T"; case 29: return "Y";
        case 30: return "U"; case 31: return "I"; case 32: return "O";
        case 33: return "P";
        case 38: return "A"; case 39: return "S"; case 40: return "D";
        case 41: return "F"; case 42: return "G"; case 43: return "H";
        case 44: return "J"; case 45: return "K"; case 46: return "L";
        case 52: return "Z"; case 53: return "X"; case 54: return "C";
        case 55: return "V"; case 56: return "B"; case 57: return "N";
        case 58: return "M";
        default: return "";
    }
}

// ── XDND v5：文件拖放（text/uri-list → 路径串） ─────────────────────────────
struct XdndAtoms
{
    Atom enter = 0;
    Atom position = 0;
    Atom leave = 0;
    Atom drop = 0;
    Atom status = 0;
    Atom finished = 0;
    Atom selection = 0;
    Atom uriList = 0;
    Atom actionCopy = 0;
    Atom dropProp = 0;
    Atom typeList = 0;
};

static XdndAtoms g_xdndAtoms;
static bool g_xdndAtomsReady = false;
static Window g_xdndSource = 0;
static Window g_xdndTarget = 0;
static bool g_xdndAccept = false;
static int g_xdndRootX = 0;
static int g_xdndRootY = 0;
static Window g_xdndDropSource = 0;
static Window g_xdndRequestor = 0;

static const XdndAtoms &xdndAtoms()
{
    if (!g_xdndAtomsReady) {
        Display *d = display();
        if (d != nullptr) {
            g_xdndAtoms.enter = XInternAtom(d, "XdndEnter", 0);
            g_xdndAtoms.position = XInternAtom(d, "XdndPosition", 0);
            g_xdndAtoms.leave = XInternAtom(d, "XdndLeave", 0);
            g_xdndAtoms.drop = XInternAtom(d, "XdndDrop", 0);
            g_xdndAtoms.status = XInternAtom(d, "XdndStatus", 0);
            g_xdndAtoms.finished = XInternAtom(d, "XdndFinished", 0);
            g_xdndAtoms.selection = XInternAtom(d, "XdndSelection", 0);
            g_xdndAtoms.uriList = XInternAtom(d, "text/uri-list", 0);
            g_xdndAtoms.actionCopy = XInternAtom(d, "XdndActionCopy", 0);
            g_xdndAtoms.dropProp = XInternAtom(d, "_DRIFT_XDND_DROP", 0);
            g_xdndAtoms.typeList = XInternAtom(d, "XdndTypeList", 0);
            g_xdndAtomsReady = true;
        }
    }
    return g_xdndAtoms;
}

/** 取 format=32 的属性为 long 数组；`type` 传 0 = AnyPropertyType。 */
static bool getLongProperty(Display *d, Window w, Atom prop, Atom type,
                            long *out, int maxCount, int *count)
{
    *count = 0;
    if (d == nullptr || w == 0 || prop == 0) {
        return false;
    }
    Atom actual = 0;
    int fmt = 0;
    unsigned long nitems = 0, after = 0;
    unsigned char *data = nullptr;
    if (XGetWindowProperty(d, w, prop, 0, maxCount, 0, type,
                           &actual, &fmt, &nitems, &after, &data) != 0 || data == nullptr) {
        return false;
    }
    if (fmt != 32) {
        XFree(data);
        return false;
    }
    int n = (int)nitems;
    if (n > maxCount) {
        n = maxCount;
    }
    const long *vals = (const long *)data;
    for (int i = 0; i < n; i++) {
        out[i] = vals[i];
    }
    *count = n;
    XFree(data);
    return true;
}

static void sendXdndMessage(Window target, Atom messageType, Window data0,
                            long a1, long a2, long a3, long a4)
{
    Display *d = display();
    if (d == nullptr || target == 0 || messageType == 0) {
        return;
    }
    XEvent ev = {};
    ev.client.type = CLIENT_MESSAGE;
    ev.client.window = target;
    ev.client.message_type = messageType;
    ev.client.format = 32;
    ev.client.data[0] = (long)data0;
    ev.client.data[1] = a1;
    ev.client.data[2] = a2;
    ev.client.data[3] = a3;
    ev.client.data[4] = a4;
    XSendEvent(d, target, 0, 0, &ev);
    XFlush(d);
}

static long xdndPair(int a, int b)
{
    if (a < 0) a = 0;
    if (a > 0xffff) a = 0xffff;
    if (b < 0) b = 0;
    if (b > 0xffff) b = 0xffff;
    return ((long)a << 16) | (long)b;
}

static bool xdndOffersUriList(Display *d, Window source, const XEvent &ev, const XdndAtoms &atoms)
{
    // 规范：data[1] 高字节是协议版本、bit0 是「源支持超过三种类型」标志，不是属性名；
    // >3 种时完整列表在源窗口的 XdndTypeList 属性（type=XA_ATOM），data[2..4] 仍可能给出前三种。
    if ((ev.client.data[1] & 1L) != 0) {
        long list[128];
        int count = 0;
        if (getLongProperty(d, source, atoms.typeList, XA_ATOM_TYPE, list, 128, &count)) {
            for (int i = 0; i < count; i++) {
                if ((Atom)list[i] == atoms.uriList) {
                    return true;
                }
            }
        }
    }
    for (int i = 2; i <= 4; i++) {
        if (ev.client.data[i] != 0 && (Atom)ev.client.data[i] == atoms.uriList) {
            return true;
        }
    }
    return false;
}

static void handleXdndClientMessage(const XEvent &ev, Display *d)
{
    const XdndAtoms &atoms = xdndAtoms();
    if (ev.client.message_type == 0 || ev.client.message_type == g_wmDelete) {
        return;
    }
    if (ev.client.message_type == atoms.enter) {
        g_xdndSource = (Window)ev.client.data[0];
        g_xdndTarget = ev.client.window;
        g_xdndAccept = xdndOffersUriList(d, g_xdndSource, ev, atoms);
        g_xdndRootX = 0;
        g_xdndRootY = 0;
        return;
    }
    if (ev.client.message_type == atoms.position) {
        if (g_xdndSource == 0 || (Window)ev.client.data[0] != g_xdndSource
            || g_xdndTarget != ev.client.window) {
            return;
        }
        const long pos = ev.client.data[2];
        // ★ 坐标是有符号 16 位：多屏在根原点左侧/上方时为负，`& 0xffff` 直接转 int 会错位。
        g_xdndRootX = (int)(int16_t)((pos >> 16) & 0xffff);
        g_xdndRootY = (int)(int16_t)(pos & 0xffff);

        int rx = 0, ry = 0;
        Window child = 0;
        XTranslateCoordinates(d, ev.client.window, XDefaultRootWindow(d), 0, 0, &rx, &ry, &child);
        Window rootRet;
        int gx = 0, gy = 0;
        unsigned int gw = 0, gh = 0, bw = 0, dep = 0;
        XGetGeometry(d, ev.client.window, &rootRet, &gx, &gy, &gw, &gh, &bw, &dep);
        sendXdndMessage(g_xdndSource, atoms.status, ev.client.window,
                        g_xdndAccept ? 1 : 0,
                        xdndPair(rx, ry), xdndPair((int)gw, (int)gh),
                        g_xdndAccept ? (long)atoms.actionCopy : 0L);
        return;
    }
    if (ev.client.message_type == atoms.leave) {
        if ((Window)ev.client.data[0] == g_xdndSource) {
            g_xdndSource = 0;
            g_xdndTarget = 0;
            g_xdndAccept = false;
        }
        return;
    }
    if (ev.client.message_type == atoms.drop) {
        if (g_xdndSource == 0 || (Window)ev.client.data[0] != g_xdndSource
            || g_xdndTarget != ev.client.window) {
            return;
        }
        g_xdndDropSource = g_xdndSource;
        g_xdndRequestor = ev.client.window;
        if (!g_xdndAccept) {
            sendXdndMessage(g_xdndDropSource, atoms.finished, g_xdndRequestor, 0, 0, 0, 0);
            g_xdndSource = 0;
            g_xdndTarget = 0;
            g_xdndDropSource = 0;
            g_xdndRequestor = 0;
            g_xdndAccept = false;
            return;
        }
        XConvertSelection(d, atoms.selection, atoms.uriList, atoms.dropProp,
                          g_xdndRequestor, (Time)ev.client.data[2]);
        XFlush(d);
    }
}

static int hexValue(char c)
{
    if (c >= '0' && c <= '9') return c - '0';
    if (c >= 'a' && c <= 'f') return c - 'a' + 10;
    if (c >= 'A' && c <= 'F') return c - 'A' + 10;
    return -1;
}

static std::string uriListToPaths(const std::string &raw)
{
    std::string out;
    size_t pos = 0;
    while (pos < raw.size()) {
        size_t end = raw.find('\n', pos);
        if (end == std::string::npos) {
            end = raw.size();
        }
        std::string line = raw.substr(pos, end - pos);
        pos = end + 1;
        if (!line.empty() && line.back() == '\r') {
            line.pop_back();
        }
        if (line.empty() || line[0] == '#' || line.compare(0, 7, "file://") != 0) {
            continue;
        }
        std::string rest = line.substr(7);
        const size_t slash = rest.find('/');
        if (slash == std::string::npos) {
            continue;
        }
        const std::string host = rest.substr(0, slash);
        if (!host.empty() && host != "localhost") {
            continue;   // 远端主机的 URI 不是本机文件
        }
        const std::string path = rest.substr(slash);
        std::string decoded;
        decoded.reserve(path.size());
        for (size_t i = 0; i < path.size(); i++) {
            if (path[i] == '%' && i + 2 < path.size()) {
                const int hi = hexValue(path[i + 1]);
                const int lo = hexValue(path[i + 2]);
                if (hi >= 0 && lo >= 0) {
                    decoded.push_back((char)((hi << 4) | lo));
                    i += 2;
                    continue;
                }
            }
            decoded.push_back(path[i]);
        }
        if (!decoded.empty()) {
            if (!out.empty()) {
                out.push_back('\n');
            }
            out += decoded;
        }
    }
    return out;
}

static Array handleXdndSelection(const XEvent &ev, Display *d)
{
    Array out;
    out.set("type", String("noop"));
    const XdndAtoms &atoms = xdndAtoms();
    if (g_xdndRequestor == 0 || ev.selection.requestor != g_xdndRequestor) {
        return out;
    }

    const Window target = g_xdndRequestor;
    const Window source = g_xdndDropSource;
    const int rootX = g_xdndRootX;
    const int rootY = g_xdndRootY;
    g_xdndRequestor = 0;
    g_xdndDropSource = 0;
    g_xdndSource = 0;
    g_xdndTarget = 0;
    g_xdndAccept = false;

    bool ok = false;
    std::string paths;
    if (ev.selection.property == atoms.dropProp && atoms.dropProp != 0) {
        Atom actual = 0;
        int fmt = 0;
        unsigned long nitems = 0, after = 0;
        unsigned char *data = nullptr;
        if (XGetWindowProperty(d, target, atoms.dropProp, 0, 1L << 20, 1, 0,
                               &actual, &fmt, &nitems, &after, &data) == 0
            && data != nullptr) {
            if (fmt == 8 && nitems > 0) {
                paths = uriListToPaths(std::string((const char *)data, (size_t)nitems));
                ok = true;
            }
            XFree(data);
        }
    }
    if (source != 0) {
        // XDND v5：data[0]=target 窗口、data[1] bit0=是否接受、data[2]=执行的动作。
        sendXdndMessage(source, atoms.finished, target,
                        ok ? 1L : 0L, ok ? (long)atoms.actionCopy : 0L, 0, 0);
    }
    if (!ok) {
        return out;
    }

    int wx = 0, wy = 0;
    Window child = 0;
    XTranslateCoordinates(d, XDefaultRootWindow(d), target, rootX, rootY, &wx, &wy, &child);
    if (wx < 0) wx = 0;
    if (wy < 0) wy = 0;
    out.set("type", String("files-dropped"));
    out.set("hwnd", (Int)(uintptr_t)target);
    out.set("paths", String(paths));
    out.set("x", (Int)wx);
    out.set("y", (Int)wy);
    return out;
}

static Array eventToArray(const XEvent &ev)
{
    Array out;
    out.set("hwnd", (Int)(uintptr_t)ev.any.window);

    switch (ev.any.type) {
        case 22: // ConfigureNotify（X11 事件号；19 是 MapNotify，曾把 map 当 resize 读出脏宽高）
            out.set("type", "resize");
            out.set("w", (Int)ev.configure.width);
            out.set("h", (Int)ev.configure.height);
            break;
        case 4: // ButtonPress
            // X11 把滚轮当按钮 4..7。必须在这里拦下：否则滚轮退化成
            // "指针按下 + 抬起"（产生假点击），且没有任何 ScrollEvent。
            if (ev.button.button >= 4 && ev.button.button <= 7) {
                const int btn = (int)ev.button.button;
                const Bool_ shift = (ev.button.state & 1) != 0;
                out.set("type", "wheel");
                out.set("x", (Int)ev.button.x);
                out.set("y", (Int)ev.button.y);
                if (btn == 4 || btn == 5) {
                    // 前推(4)=看上面、后推(5)=看下面。纵轴取负（用户要求的手感，
                    // 与 Win32 桥一致）；Shift+竖轮=横轮，横轴不取负。
                    const int sign = (btn == 4) ? 1 : -1;
                    if (shift) {
                        out.set("axis", String("horizontal"));
                        out.set("delta", (Int)(sign * 120));
                    } else {
                        out.set("delta", (Int)(-sign * 120));
                    }
                } else {
                    // Button6/7 是横轮（左倾/右倾），横向正向不取负。
                    out.set("axis", String("horizontal"));
                    out.set("delta", (Int)(btn == 6 ? -120 : 120));
                }
                break;
            }
            // 普通按钮： fall through 到 pointer
        case 5: // ButtonRelease
            if (ev.button.button >= 4 && ev.button.button <= 7) {
                out.set("type", "noop");   // 滚轮的 release 不产生 pointer up
                break;
            }
            out.set("type", "pointer");
            out.set("x", (Int)ev.button.x);
            out.set("y", (Int)ev.button.y);
            out.set("button", (Int)ev.button.button);
            out.set("phase", (Int)(ev.any.type == 4 ? 0 : 2));
            out.set("ctrl", (Bool)((ev.button.state & 4) != 0));
            out.set("alt", (Bool)((ev.button.state & 8) != 0));
            out.set("shift", (Bool)((ev.button.state & 1) != 0));
            break;
        case 6: // MotionNotify
            out.set("type", "pointer");
            out.set("x", (Int)ev.motion.x);
            out.set("y", (Int)ev.motion.y);
            out.set("button", (Int)0);
            out.set("phase", (Int)1);
            out.set("ctrl", (Bool)((ev.motion.state & 4) != 0));
            out.set("alt", (Bool)((ev.motion.state & 8) != 0));
            out.set("shift", (Bool)((ev.motion.state & 1) != 0));
            break;
        case 2: { // KeyPress
            const Bool_ ctrl = (ev.key.state & 4) != 0;
            const Bool_ alt = (ev.key.state & 8) != 0;
            const Bool_ shift = (ev.key.state & 1) != 0;

            KeySym sym = 0;
            Status status = 0;
            std::string text;
            auto slot = g_ics.find(ev.key.window);
            if (slot != g_ics.end()) {
                // 有 XIC：键先归输入法（组字中的键已被 XFilterEvent 吞掉）。提交串和
                // 键名都经 Xutf8LookupString 取；XLookupChars 只带文本、不带 keysym。
                char buf[128];
                int n = Xutf8LookupString(slot->second.ic, &ev, buf, (int)sizeof buf, &sym, &status);
                if (status == LOOKUP_OVERFLOW && n > 0) {
                    std::vector<char> big((size_t)n);
                    n = Xutf8LookupString(slot->second.ic, &ev, big.data(), n, &sym, &status);
                    if (n > 0) {
                        text.assign(big.data(), (size_t)n);
                    }
                } else if (n > 0) {
                    text.assign(buf, (size_t)n);
                }
                if (status != LOOKUP_BOTH && status != LOOKUP_KEYSYM) {
                    sym = 0;
                }
            } else {
                // 无 XIC（非编辑态 / 没有输入法服务器）：按键位表确定性映射，不依赖 locale。
                sym = XKeycodeToKeysym(ev.any.display, ev.key.keycode, 0);
                const Bool_ caps = (ev.key.state & 2) != 0;
                const KeySym textSym = (shift != caps)
                    ? XKeycodeToKeysym(ev.any.display, ev.key.keycode, 1) : sym;
                char one[8] = {0};
                const int n = utf8FromKeySym(textSym, one);
                if (n > 0) {
                    text.assign(one, (size_t)n);
                }
            }
            // Ctrl/Alt 组合不产生文本（与 WM_CHAR 一致）：Ctrl+A 只该是加速键，
            // 不该顺手往输入框里插一个 'a'。
            if (ctrl || alt) {
                text.clear();
            }
            // 回调风格下 XIM 组字结束（Done）后的 KeyPress 若带回文本（提交串）⇒
            // 转成 ime commit 事件（XLookupChars 无 keysym；个别 IM 提交返回 Both）。
            if (slot != g_ics.end() && slot->second.callbacks && slot->second.wasComposing
                && (status == LOOKUP_CHARS || status == LOOKUP_BOTH) && !text.empty()) {
                slot->second.wasComposing = false;
                slot->second.preeditDirty = false;
                slot->second.preedit.clear();
                slot->second.caret = 0;
                out.set("type", "ime");
                out.set("phase", "commit");
                out.set("text", String(text));
                out.set("caret", (Int)0);
                out.set("selection", (Int)0);
                break;
            }
            const char *name = sym != 0 ? keyName(sym) : "";
            if (name[0] == '\0' && (ctrl || alt)) {
                name = physicalKeyName(ev.key.keycode);
            }
            if (text.empty() && name[0] == '\0') {
                out.set("type", "noop");
                break;
            }
            if (name[0] == '\0') {
                out.set("type", "char");
                out.set("text", String(text));
                break;
            }
            // 有键名：吐 key；有文本时先暂存，下一次 wait 吐 char（key → char）。
            if (!text.empty()) {
                g_pendingText = text;
            }
            out.set("type", "key");
            out.set("key", String(name));
            out.set("ctrl", ctrl);
            out.set("alt", alt);
            out.set("shift", shift);
            break;
        }
        case 33: // ClientMessage
            if ((Int)ev.client.data[0] == (Int)g_wmDelete) {
                out.set("type", String("close-requested"));
            } else {
                out.set("type", String("noop"));
                handleXdndClientMessage(ev, ev.any.display);
            }
            break;
        case SELECTION_NOTIFY:
            return handleXdndSelection(ev, ev.any.display);
        case 9: { // FocusIn：只恢复 XIC 焦点，不发事件（A15 无消费者不发明语义）
            const auto slot = g_ics.find(ev.focus.window);
            if (slot != g_ics.end()) {
                XSetICFocus(slot->second.ic);
            }
            out.set("type", "noop");
            break;
        }
        case FOCUS_OUT:
            {
                const auto slot = g_ics.find(ev.focus.window);
                if (slot != g_ics.end()) {
                    XUnsetICFocus(slot->second.ic);
                }
            }
            // 窗口失焦 = 用户切走了（Alt+Tab / 点别的应用），对应 Win32 WM_ACTIVATE/WA_INACTIVE。
            // ★ 只发"真的切走"：NotifyInferior(detail=2) 是焦点移到子窗口（窗口内部控件间移动），
            //   Grab/Ungrab(mode!=0) 是菜单 grab 的临时失焦 —— 两者都不是"用户切走"，否则会误收口手势。
            //   与 Win32 用 WM_ACTIVATE 而非 WM_KILLFOCUS 是同一取向。
            // ★ 不发对称的 FocusIn：今天没有消费者需要在激活时做事（A15 无消费者不发明语义）。
            out.set("type", String(
                (ev.focus.mode == NOTIFY_NORMAL && ev.focus.detail != NOTIFY_INFERIOR)
                ? "deactivate" : "noop"));
            break;
        default:
            out.set("type", "noop");
            break;
    }
    return out;
}

Int php_drift_x11_create(String title, Int width, Int height)
{
    Display *d = display();
    if (d == nullptr) return 0;
    Window root = XDefaultRootWindow(d);
    Window win = XCreateSimpleWindow(d, root, 80, 80, (unsigned int)(int)width, (unsigned int)(int)height,
                                     0, 0, 0xffffff);
    if (win == 0) return 0;
    XStoreName(d, win, title.data());
    // EWMH 要求客户端自设 `_NET_WM_PID`：单实例唤起（`_NET_CLIENT_LIST` / `XQueryTree` 两条路）
    // 都按它认窗口；不写 ⇒ 后来者永远找不到已运行的主实例。
    const Atom netWmPid = XInternAtom(d, "_NET_WM_PID", 0);
    if (netWmPid != 0) {
        long pidValue = (long)getpid();
        XChangeProperty(d, win, netWmPid, XA_CARDINAL_TYPE, 32, PROP_REPLACE,
                        (const unsigned char *)&pidValue, 1);
    }
    // 事件掩码按 X11/X.h 的标准位：KeyPress(0)|ButtonPress(2)|ButtonRelease(3)|
    // PointerMotion(6)|Exposure(15)|StructureNotify(17)|FocusChange(21)。
    // ★ FocusChange 是 deactivate 事件的来源：不订阅 ⇒ WM_DELETE_WINDOW 之外，
    //   用户 Alt+Tab 切走时桥收不到 FocusOut，手势收口链路（capture/gesture/drag）会卡住。
    XSelectInput(d, win, (1L << 0) | (1L << 2) | (1L << 3) | (1L << 6) | (1L << 15) | (1L << 17)
                 | FOCUS_CHANGE_MASK);
    // XDND v5：顶层窗口声明可接收文件拖放（版本 5 = 支持 Finished / 动作回执）。
    const Atom xdndAware = XInternAtom(d, "XdndAware", 0);
    if (xdndAware != 0) {
        long version = 5;
        XChangeProperty(d, win, xdndAware, XA_ATOM_TYPE, 32, PROP_REPLACE,
                        (const unsigned char *)&version, 1);
    }
    XMapWindow(d, win);
    if (g_wmDelete != 0) XSetWMProtocols(d, win, &g_wmDelete, 1);
    XFlush(d);
    return (Int)(uintptr_t)win;
}

// 请求 WM 前置；没有 EWMH 时只 XMapRaised，由 WM 决定是否置前。
static void activateX11Window(Display *d, Window win)
{
    const Window root = XDefaultRootWindow(d);
    const Atom active = XInternAtom(d, "_NET_ACTIVE_WINDOW", 0);
    if (active != 0) {
        XEvent ev = {};
        ev.client.type = CLIENT_MESSAGE;
        ev.client.window = win;
        ev.client.message_type = active;
        ev.client.format = 32;
        ev.client.data[0] = 2;   // pager
        ev.client.data[1] = 0;   // CurrentTime
        XSendEvent(d, root, 0, X11_SUBSTRUCTURE_REDIRECT | X11_SUBSTRUCTURE_NOTIFY, &ev);
    }
    XMapRaised(d, win);
    XFlush(d);
}

void php_drift_x11_show(Int hwnd)
{
    Display *d = display();
    if (d != nullptr && hwnd > 0) {
        XMapWindow(d, (Window)(uintptr_t)hwnd);
        XFlush(d);
    }
}

void php_drift_x11_hide(Int hwnd)
{
    Display *d = display();
    if (d != nullptr && hwnd > 0) {
        XUnmapWindow(d, (Window)(uintptr_t)hwnd);
        XFlush(d);
    }
}

void php_drift_x11_focus(Int hwnd)
{
    Display *d = display();
    if (d != nullptr && hwnd > 0) {
        activateX11Window(d, (Window)(uintptr_t)hwnd);
    }
}

void php_drift_x11_destroy(Int hwnd)
{
    driftX11A11yForgetWindow((int)hwnd);
    Display *d = display();
    if (d != nullptr && hwnd > 0) {
        const Window win = (Window)(uintptr_t)hwnd;
        if (g_xdndTarget == win) {
            g_xdndTarget = 0;
            g_xdndSource = 0;
            g_xdndAccept = false;
        }
        if (g_xdndRequestor == win) {
            g_xdndRequestor = 0;
            g_xdndDropSource = 0;
        }
        const auto it = g_ics.find(win);
        if (it != g_ics.end()) {
            XDestroyIC(it->second.ic);
            g_ics.erase(it);
        }
        XDestroyWindow(d, win);
        XSync(d, 0);
    }
}

Bool php_drift_x11_is_alive(Int hwnd)
{
    Display *d = display();
    if (d == nullptr || hwnd <= 0) return false;
    Window root;
    int x, y;
    unsigned int w, h, bw, dep;
    return XGetGeometry(d, (Window)(uintptr_t)hwnd, &root, &x, &y, &w, &h, &bw, &dep) != 0;
}

Array php_drift_x11_client_size(Int hwnd)
{
    Array out;
    Display *d = display();
    if (d == nullptr || hwnd <= 0) return out;
    Window root;
    int x, y;
    unsigned int w, h, bw, dep;
    if (XGetGeometry(d, (Window)(uintptr_t)hwnd, &root, &x, &y, &w, &h, &bw, &dep) == 0) return out;
    out.set("x", (Int)x);
    out.set("y", (Int)y);
    out.set("w", (Int)w);
    out.set("h", (Int)h);
    return out;
}

void php_drift_x11_set_title(Int hwnd, String title)
{
    Display *d = display();
    if (d != nullptr && hwnd > 0) {
        XStoreName(d, (Window)(uintptr_t)hwnd, title.data());
        XFlush(d);
    }
}

void php_drift_x11_set_min_size(Int hwnd, Int w, Int h)
{
    Display *d = display();
    if (d == nullptr || hwnd <= 0) return;
    XSizeHints hints = {};
    long supplied = 0;
    XGetWMNormalHints(d, (Window)(uintptr_t)hwnd, &hints, &supplied);
    if (w > 0) { hints.min_width = (int)w; hints.flags |= X11_PMIN_SIZE; }
    if (h > 0) { hints.min_height = (int)h; hints.flags |= X11_PMIN_SIZE; }
    XSetWMNormalHints(d, (Window)(uintptr_t)hwnd, &hints);
    XFlush(d);
}

void php_drift_x11_place_window(Int hwnd, Float x, Float y, Float w, Float h, Bool maximized)
{
    Display *d = display();
    if (d == nullptr || hwnd <= 0) return;
    if (!(w > 0.0f) || !(h > 0.0f)) return;   // 垃圾尺寸不动窗口（对齐 Win32）
    Window win = (Window)(uintptr_t)hwnd;
    XMoveResizeWindow(d, win, (int)x, (int)y, (unsigned int)w, (unsigned int)h);
    // maximized 是 EWMH 状态（不是几何）—— 单独发 toggle，与 place 的几何解耦。
    if (maximized) {
        Atom state = XInternAtom(d, "_NET_WM_STATE", 0);
        Atom vert = XInternAtom(d, "_NET_WM_STATE_MAXIMIZED_VERT", 0);
        Atom horz = XInternAtom(d, "_NET_WM_STATE_MAXIMIZED_HORZ", 0);
        if (state != 0 && vert != 0 && horz != 0) {
            XEvent ev = {};
            ev.client.type = CLIENT_MESSAGE;
            ev.client.window = win;
            ev.client.message_type = state;
            ev.client.format = 32;
            ev.client.data[0] = 1;              // _NET_WM_STATE_ADD
            ev.client.data[1] = (long)vert;
            ev.client.data[2] = (long)horz;
            ev.client.data[3] = 0;
            ev.client.data[4] = 0;
            XSendEvent(d, XDefaultRootWindow(d), 0,
                       X11_SUBSTRUCTURE_REDIRECT | X11_SUBSTRUCTURE_NOTIFY, &ev);
        }
    }
    XFlush(d);
}

void php_drift_x11_maximize_toggle(Int hwnd)
{
    Display *d = display();
    if (d == nullptr || hwnd <= 0) return;
    Atom state = XInternAtom(d, "_NET_WM_STATE", 0);
    Atom vert = XInternAtom(d, "_NET_WM_STATE_MAXIMIZED_VERT", 0);
    Atom horz = XInternAtom(d, "_NET_WM_STATE_MAXIMIZED_HORZ", 0);
    if (state == 0 || vert == 0 || horz == 0) return;   // WM 不支持 EWMH ⇒ no-op（非错误）
    XEvent ev = {};
    ev.client.type = CLIENT_MESSAGE;
    ev.client.window = (Window)(uintptr_t)hwnd;
    ev.client.message_type = state;
    ev.client.format = 32;
    ev.client.data[0] = 2;                      // _NET_WM_STATE_TOGGLE
    ev.client.data[1] = (long)vert;
    ev.client.data[2] = (long)horz;
    ev.client.data[3] = 0;
    ev.client.data[4] = 0;
    XSendEvent(d, XDefaultRootWindow(d), 0,
               X11_SUBSTRUCTURE_REDIRECT | X11_SUBSTRUCTURE_NOTIFY, &ev);
    XFlush(d);
}

/**
 * 发一条 `_NET_WM_STATE` client message（EWMH 的标准开关）。
 *
 * ★ `action`：0 = remove / 1 = add / 2 = toggle。写操作一律用 add/remove，
 *   不用 toggle —— 重复调用要幂等（toggle 会把"已经是全屏"关掉）。
 * ★ `data[3] = 1` 是 source indication（1 = 应用）。缺这一项时部分 WM 会把请求
 *   当成"用户操作"，在焦点策略上做出不同反应。
 * ★ WM 不支持 EWMH ⇒ atom 为 0，直接 no-op（不是错误：纯 Xlib WM 确实没有这概念）。
 */
static void sendNetWmState(Int hwnd, const char *atomName, int action)
{
    Display *d = display();
    if (d == nullptr || hwnd <= 0) return;
    Atom state = XInternAtom(d, "_NET_WM_STATE", 0);
    Atom target = XInternAtom(d, atomName, 0);
    if (state == 0 || target == 0) return;
    XEvent ev = {};
    ev.client.type = CLIENT_MESSAGE;
    ev.client.window = (Window)(uintptr_t)hwnd;
    ev.client.message_type = state;
    ev.client.format = 32;
    ev.client.data[0] = action;
    ev.client.data[1] = (long)target;
    ev.client.data[2] = 0;
    ev.client.data[3] = 1;
    ev.client.data[4] = 0;
    XSendEvent(d, XDefaultRootWindow(d), 0,
               X11_SUBSTRUCTURE_REDIRECT | X11_SUBSTRUCTURE_NOTIFY, &ev);
    XFlush(d);
}

void php_drift_x11_set_fullscreen(Int hwnd, Bool on)
{
    // 覆盖整块屏 + 压过任务栏由 WM 按 EWMH 处理；框架不自己算几何
    // （多屏 / 面板位置 / 工作区都是 WM 的知识，照抄 Win32 的 rcMonitor 会分叉）。
    sendNetWmState(hwnd, "_NET_WM_STATE_FULLSCREEN", (bool)on ? 1 : 0);
}

void php_drift_x11_set_topmost(Int hwnd, Bool on)
{
    sendNetWmState(hwnd, "_NET_WM_STATE_ABOVE", (bool)on ? 1 : 0);
}

void php_drift_x11_minimize(Int hwnd)
{
    Display *d = display();
    if (d == nullptr || hwnd <= 0) return;
    XIconifyWindow(d, (Window)(uintptr_t)hwnd, XDefaultScreen(d));
    XFlush(d);
}

/** 顶层窗口相对 root 的坐标（客户区原点 ≈ 窗口原点：X11 无 Windows 式外框）。 */
Array php_drift_x11_window_position(Int hwnd)
{
    Array out;
    Display *d = display();
    if (d == nullptr || hwnd <= 0) return out;
    Window root;
    int x, y;
    unsigned int w, h, bw, dep;
    if (XGetGeometry(d, (Window)(uintptr_t)hwnd, &root, &x, &y, &w, &h, &bw, &dep) == 0) return out;
    out.set("x", (Int)x);
    out.set("y", (Int)y);
    return out;
}

/**
 * 窗口状态读回（probe 判据用）：从 X server 读真实属性，不经 PHP 缓存。
 * 返回 min_w/min_h（XSizeHints）、w/h（几何）、max_v/max_h（EWMH）、iconic（WM_STATE）。
 */
Array php_drift_x11_window_state(Int hwnd)
{
    Array out;
    Display *d = display();
    if (d == nullptr || hwnd <= 0) return out;
    Window win = (Window)(uintptr_t)hwnd;

    XSizeHints hints = {};
    long supplied = 0;
    XGetWMNormalHints(d, win, &hints, &supplied);
    out.set("min_w", (Int)((hints.flags & X11_PMIN_SIZE) ? hints.min_width : 0));
    out.set("min_h", (Int)((hints.flags & X11_PMIN_SIZE) ? hints.min_height : 0));

    Window root;
    int x, y;
    unsigned int w, h, bw, dep;
    if (XGetGeometry(d, win, &root, &x, &y, &w, &h, &bw, &dep) != 0) {
        out.set("w", (Int)w);
        out.set("h", (Int)h);
    }

    // _NET_WM_STATE：atom 数组，含 MAXIMIZED_VERT/HORZ 即最大化、含 FULLSCREEN 即全屏。
    Atom state = XInternAtom(d, "_NET_WM_STATE", 0);
    Atom vert = XInternAtom(d, "_NET_WM_STATE_MAXIMIZED_VERT", 0);
    Atom horz = XInternAtom(d, "_NET_WM_STATE_MAXIMIZED_HORZ", 0);
    Atom full = XInternAtom(d, "_NET_WM_STATE_FULLSCREEN", 0);
    Atom above = XInternAtom(d, "_NET_WM_STATE_ABOVE", 0);
    bool maxV = false, maxH = false, isFull = false, isAbove = false;
    if (state != 0) {
        Atom actual = 0;
        int fmt = 0;
        unsigned long nitems = 0, after = 0;
        unsigned char *prop = nullptr;
        if (XGetWindowProperty(d, win, state, 0, 16, 0, XA_ATOM_TYPE,
                               &actual, &fmt, &nitems, &after, &prop) == 0 && prop != nullptr) {
            Atom *atoms = (Atom *)prop;
            for (unsigned long i = 0; i < nitems; i++) {
                if (atoms[i] == vert) maxV = true;
                if (atoms[i] == horz) maxH = true;
                if (atoms[i] == full) isFull = true;
                if (atoms[i] == above) isAbove = true;
            }
            XFree(prop);
        }
    }
    out.set("max_v", Bool(maxV));
    out.set("max_h", Bool(maxH));
    out.set("fullscreen", Bool(isFull));
    out.set("topmost", Bool(isAbove));

    // WM_STATE（ICCCM）：2×32-bit，第一个 long == 3 ⇒ IconicState。
    Atom wmState = XInternAtom(d, "WM_STATE", 0);
    bool iconic = false;
    if (wmState != 0) {
        Atom actual = 0;
        int fmt = 0;
        unsigned long nitems = 0, after = 0;
        unsigned char *prop = nullptr;
        if (XGetWindowProperty(d, win, wmState, 0, 2, 0, wmState,
                               &actual, &fmt, &nitems, &after, &prop) == 0
            && prop != nullptr && nitems >= 1) {
            iconic = (((long *)prop)[0] == WM_STATE_ICONIC);
            XFree(prop);
        }
    }
    out.set("iconic", Bool(iconic));
    return out;
}

// ── 显示器枚举（RandR 1.5 → Xinerama → root 单屏，运行时 dlopen） ──────────
static const unsigned long XA_WINDOW_TYPE = 33;

struct X11MonitorInfo
{
    Atom name;
    Bool_ primary;
    Bool_ automatic;
    int noutput;
    int x, y;
    int width, height;
    int mwidth, mheight;
    void *outputs;
};

struct X11XineramaScreen
{
    int screen_number;
    short x_org;
    short y_org;
    short width;
    short height;
};

// Xrandr.h 的结构布局（ABI 稳定）：只按窗口所在 CRTC 的 mode 估算刷新率。
struct X11RRModeInfo
{
    unsigned long id;
    unsigned int width, height;
    unsigned long dotClock;
    unsigned int hSyncStart, hSyncEnd, hTotal, hSkew;
    unsigned int vSyncStart, vSyncEnd, vTotal;
    char *name;
    unsigned int nameLength;
    unsigned long modeFlags;
};

struct X11RRScreenResources
{
    Time timestamp;
    Time configTimestamp;
    int ncrtc;
    unsigned long *crtcs;
    int noutput;
    unsigned long *outputs;
    int nmode;
    X11RRModeInfo *modes;
};

struct X11RRCrtcInfo
{
    Time timestamp;
    int x, y;
    unsigned int width, height;
    unsigned long mode;
    unsigned short rotation;
    int noutput;
    unsigned long *outputs;
    unsigned short rotations;
    int npossible;
    unsigned long *possible;
};

static double x11MonitorScale()
{
    Display *d = display();
    if (d == nullptr) {
        return 1.0;
    }
    const char *raw = XGetDefault(d, "Xft", "dpi");
    if (raw == nullptr) {
        return 1.0;
    }
    const double dpi = atof(raw);
    return dpi > 0.0 ? dpi / 96.0 : 1.0;
}

struct X11Rect
{
    int x, y, w, h;
};

struct X11MonitorBox
{
    X11Rect bounds;
    bool primary;
};

static void setMonitorRow(Array &out, int slot, const X11Rect &box, const X11Rect &work,
                          float scale, bool primary)
{
    Array row;
    row.set("x", (Int)box.x);
    row.set("y", (Int)box.y);
    row.set("w", (Int)box.w);
    row.set("h", (Int)box.h);
    row.set("wx", (Int)work.x);
    row.set("wy", (Int)work.y);
    row.set("ww", (Int)work.w);
    row.set("wh", (Int)work.h);
    row.set("scale", (Float)scale);
    row.set("primary", Bool(primary));
    out.set((zend_ulong)slot, row);
}

static bool rectsOverlap(const X11Rect &a, const X11Rect &b)
{
    return a.x < b.x + b.w && b.x < a.x + a.w && a.y < b.y + b.h && b.y < a.y + a.h;
}

static X11Rect intersectRect(const X11Rect &a, const X11Rect &b)
{
    const int x0 = a.x > b.x ? a.x : b.x;
    const int y0 = a.y > b.y ? a.y : b.y;
    const int x1 = (a.x + a.w) < (b.x + b.w) ? (a.x + a.w) : (b.x + b.w);
    const int y1 = (a.y + a.h) < (b.y + b.h) ? (a.y + a.h) : (b.y + b.h);
    return {x0, y0, x1 > x0 ? x1 - x0 : 0, y1 > y0 ? y1 - y0 : 0};
}

// 贴屏边的面板矩形从工作区扣掉；中间悬浮的条不是面板，不扣（与 Qt / GTK 同判据）。
static X11Rect subtractStruts(X11Rect work, const std::vector<X11Rect> &struts)
{
    for (const X11Rect &s : struts) {
        if (!rectsOverlap(work, s)) {
            continue;
        }
        if (s.x <= work.x) {
            const int cut = s.x + s.w - work.x;
            work.x = s.x + s.w;
            work.w -= cut;
        } else if (s.x + s.w >= work.x + work.w) {
            work.w = s.x - work.x;
        } else if (s.y <= work.y) {
            const int cut = s.y + s.h - work.y;
            work.y = s.y + s.h;
            work.h -= cut;
        } else if (s.y + s.h >= work.y + work.h) {
            work.h = s.y - work.y;
        }
    }
    if (work.w < 0) work.w = 0;
    if (work.h < 0) work.h = 0;
    return work;
}

// 根子树里带 strut 的窗口（面板 / 任务栏）→ 面板矩形表。
// `_NET_WM_STRUT_PARTIAL` 优先（12 项：左/右/上/下厚度 + 各自 start/end 区间），
// 只有旧版 `_NET_WM_STRUT`（4 项）时按整条边算。
static void collectStruts(Display *d, Window root, int rootW, int rootH, std::vector<X11Rect> &out)
{
    const Atom partial = XInternAtom(d, "_NET_WM_STRUT_PARTIAL", 0);
    const Atom plain = XInternAtom(d, "_NET_WM_STRUT", 0);
    if (partial == 0 && plain == 0) {
        return;
    }
    Window rootRet = 0, parentRet = 0;
    Window *children = nullptr;
    unsigned int count = 0;
    if (XQueryTree(d, root, &rootRet, &parentRet, &children, &count) == 0 || children == nullptr) {
        return;
    }
    for (unsigned int i = 0; i < count; i++) {
        long v[12] = {};
        int n = 0;
        if (partial != 0 && getLongProperty(d, children[i], partial, 0, v, 12, &n) && n >= 12) {
            if (v[0] > 0 && v[5] >= v[4]) {
                out.push_back({0, (int)v[4], (int)v[0], (int)(v[5] - v[4] + 1)});
            }
            if (v[1] > 0 && v[7] >= v[6]) {
                out.push_back({rootW - (int)v[1], (int)v[6], (int)v[1], (int)(v[7] - v[6] + 1)});
            }
            if (v[2] > 0 && v[9] >= v[8]) {
                out.push_back({(int)v[8], 0, (int)(v[9] - v[8] + 1), (int)v[2]});
            }
            if (v[3] > 0 && v[11] >= v[10]) {
                out.push_back({(int)v[10], rootH - (int)v[3], (int)(v[11] - v[10] + 1), (int)v[3]});
            }
            continue;
        }
        if (plain != 0 && getLongProperty(d, children[i], plain, 0, v, 4, &n) && n >= 4) {
            if (v[0] > 0) out.push_back({0, 0, (int)v[0], rootH});
            if (v[1] > 0) out.push_back({rootW - (int)v[1], 0, (int)v[1], rootH});
            if (v[2] > 0) out.push_back({0, 0, rootW, (int)v[2]});
            if (v[3] > 0) out.push_back({0, rootH - (int)v[3], rootW, (int)v[3]});
        }
    }
    XFree(children);
}

// 三条枚举路径唯一的发射口：每块屏都带工作区（strut 逐屏扣，无 strut 退 `_NET_WORKAREA`）。
static void emitMonitors(Array &out, Display *d, Window root, const std::vector<X11MonitorBox> &mons,
                         float scale)
{
    Window rootRet = 0;
    int gx = 0, gy = 0;
    unsigned int gw = 0, gh = 0, bw = 0, dep = 0;
    const bool haveRoot = XGetGeometry(d, root, &rootRet, &gx, &gy, &gw, &gh, &bw, &dep) != 0
        && gw > 0 && gh > 0;
    const int rootW = haveRoot ? (int)gw : 0;
    const int rootH = haveRoot ? (int)gh : 0;

    std::vector<X11Rect> struts;
    X11Rect desktop = {0, 0, rootW, rootH};
    bool haveDesktopWork = false;
    if (haveRoot) {
        collectStruts(d, root, rootW, rootH, struts);
        if (struts.empty()) {
            // `_NET_WORKAREA` 每桌面 4 个值（x, y, w, h），按 `_NET_CURRENT_DESKTOP` 取当前
            // 桌面；读不到桌面号 / 下标越界都退回第 0 个（最多认 64 个桌面）。
            long wa[256] = {};
            int n = 0;
            if (getLongProperty(d, root, XInternAtom(d, "_NET_WORKAREA", 0), 0, wa, 256, &n) && n >= 4) {
                long cur[1] = {};
                int cn = 0;
                int desk = 0;
                if (getLongProperty(d, root, XInternAtom(d, "_NET_CURRENT_DESKTOP", 0), 0, cur, 1, &cn)
                    && cn > 0 && cur[0] > 0 && cur[0] < 64) {
                    desk = (int)cur[0];
                }
                int off = desk * 4;
                if (off + 4 > n) {
                    off = 0;
                }
                if (wa[off + 2] > 0 && wa[off + 3] > 0) {
                    desktop = {(int)wa[off], (int)wa[off + 1], (int)wa[off + 2], (int)wa[off + 3]};
                    haveDesktopWork = true;
                }
            }
        }
    }
    for (size_t i = 0; i < mons.size(); i++) {
        X11Rect work = mons[i].bounds;
        if (!struts.empty()) {
            work = subtractStruts(mons[i].bounds, struts);
        } else if (haveDesktopWork) {
            // `_NET_WORKAREA` 是整个桌面一个矩形：与每屏求交（单屏精确，多屏只在贴边那块生效）。
            work = intersectRect(mons[i].bounds, desktop);
        }
        setMonitorRow(out, (int)i, mons[i].bounds, work, scale, mons[i].primary);
    }
}

Array php_drift_x11_monitors()
{
    Array out;
    Display *d = display();
    if (d == nullptr) {
        return out;
    }
    const Window root = XDefaultRootWindow(d);
    const float scale = (float)x11MonitorScale();
    std::vector<X11MonitorBox> mons;

    using RandrGet = X11MonitorInfo *(*)(Display *, Window, Bool_, int *);
    using RandrFree = void (*)(X11MonitorInfo *);
    static bool randrTried = false;
    static RandrGet randrGet = nullptr;
    static RandrFree randrFree = nullptr;
    if (!randrTried) {
        randrTried = true;
        void *lib = dlopen("libXrandr.so.2", RTLD_LAZY | RTLD_LOCAL);
        if (lib != nullptr) {
            randrGet = (RandrGet)dlsym(lib, "XRRGetMonitors");
            randrFree = (RandrFree)dlsym(lib, "XRRFreeMonitors");
        }
    }
    if (randrGet != nullptr && randrFree != nullptr) {
        int count = 0;
        X11MonitorInfo *raw = randrGet(d, root, 1, &count);
        if (raw != nullptr) {
            if (count > 0) {
                // ★ 无 primary 的服务器（Xvfb / 未设主屏）会让 XRRGetMonitors 全返 false；
                //   调用方靠 `primary` 认主屏，这里兜底把首屏置位（与 Xinerama / root 路径一致）。
                bool hasPrimary = false;
                for (int i = 0; i < count; i++) {
                    if (raw[i].primary != 0) {
                        hasPrimary = true;
                        break;
                    }
                }
                for (int i = 0; i < count; i++) {
                    mons.push_back({{raw[i].x, raw[i].y, raw[i].width, raw[i].height},
                                    raw[i].primary != 0 || (!hasPrimary && i == 0)});
                }
            }
            randrFree(raw);
        }
    }

    using XineramaIsActive = int (*)(Display *);
    using XineramaQuery = X11XineramaScreen *(*)(Display *, int *);
    static bool xineramaTried = false;
    static XineramaIsActive xineramaActive = nullptr;
    static XineramaQuery xineramaQuery = nullptr;
    if (mons.empty() && !xineramaTried) {
        xineramaTried = true;
        void *lib = dlopen("libXinerama.so.1", RTLD_LAZY | RTLD_LOCAL);
        if (lib != nullptr) {
            xineramaActive = (XineramaIsActive)dlsym(lib, "XineramaIsActive");
            xineramaQuery = (XineramaQuery)dlsym(lib, "XineramaQueryScreens");
        }
    }
    if (mons.empty() && xineramaActive != nullptr && xineramaQuery != nullptr && xineramaActive(d) != 0) {
        int count = 0;
        X11XineramaScreen *screens = xineramaQuery(d, &count);
        if (screens != nullptr) {
            if (count > 0) {
                for (int i = 0; i < count; i++) {
                    mons.push_back({{screens[i].x_org, screens[i].y_org, screens[i].width,
                                     screens[i].height}, i == 0});
                }
            }
            XFree(screens);
        }
    }

    if (mons.empty()) {
        Window rootRet = 0;
        int gx = 0, gy = 0;
        unsigned int gw = 0, gh = 0, bw = 0, dep = 0;
        if (XGetGeometry(d, root, &rootRet, &gx, &gy, &gw, &gh, &bw, &dep) != 0 && gw > 0 && gh > 0) {
            mons.push_back({{0, 0, (int)gw, (int)gh}, true});
        }
    }

    emitMonitors(out, d, root, mons, scale);
    return out;
}

static double x11ModeRefresh(const X11RRScreenResources *res, unsigned long modeId)
{
    if (res == nullptr || res->modes == nullptr) {
        return 0.0;
    }
    for (int i = 0; i < res->nmode; i++) {
        const X11RRModeInfo &m = res->modes[i];
        if (m.id != modeId) {
            continue;
        }
        const double denom = (double)m.hTotal * (double)m.vTotal;
        return denom > 0.0 ? (double)m.dotClock * 1000.0 / denom : 0.0;
    }
    return 0.0;
}

Float php_drift_x11_refresh_rate(Int hwnd)
{
    Display *d = display();
    if (d == nullptr || hwnd <= 0) {
        return (Float)0.0;
    }
    using GetResources = X11RRScreenResources *(*)(Display *, Window);
    using FreeResources = void (*)(X11RRScreenResources *);
    using GetCrtcInfo = X11RRCrtcInfo *(*)(Display *, X11RRScreenResources *, unsigned long);
    using FreeCrtcInfo = void (*)(X11RRCrtcInfo *);
    static bool tried = false;
    static GetResources getResources = nullptr;
    static FreeResources freeResources = nullptr;
    static GetCrtcInfo getCrtcInfo = nullptr;
    static FreeCrtcInfo freeCrtcInfo = nullptr;
    if (!tried) {
        tried = true;
        void *lib = dlopen("libXrandr.so.2", RTLD_LAZY | RTLD_LOCAL);
        if (lib != nullptr) {
            getResources = (GetResources)dlsym(lib, "XRRGetScreenResourcesCurrent");
            freeResources = (FreeResources)dlsym(lib, "XRRFreeScreenResources");
            getCrtcInfo = (GetCrtcInfo)dlsym(lib, "XRRGetCrtcInfo");
            freeCrtcInfo = (FreeCrtcInfo)dlsym(lib, "XRRFreeCrtcInfo");
        }
    }
    if (getResources == nullptr || freeResources == nullptr || getCrtcInfo == nullptr
        || freeCrtcInfo == nullptr) {
        return (Float)0.0;
    }

    const Window win = (Window)(uintptr_t)hwnd;
    const Window root = XDefaultRootWindow(d);
    int rx = 0, ry = 0;
    Window child = 0;
    if (!XTranslateCoordinates(d, win, root, 0, 0, &rx, &ry, &child)) {
        return (Float)0.0;
    }
    Window rootRet = 0;
    int gx = 0, gy = 0;
    unsigned int gw = 0, gh = 0, bw = 0, dep = 0;
    if (XGetGeometry(d, win, &rootRet, &gx, &gy, &gw, &gh, &bw, &dep) == 0 || gw == 0 || gh == 0) {
        return (Float)0.0;
    }
    const int px = rx + (int)(gw / 2);
    const int py = ry + (int)(gh / 2);
    X11RRScreenResources *res = getResources(d, root);
    if (res == nullptr) {
        return (Float)0.0;
    }
    double found = 0.0;
    double fallback = 0.0;
    for (int i = 0; i < res->ncrtc; i++) {
        X11RRCrtcInfo *ci = getCrtcInfo(d, res, res->crtcs[i]);
        if (ci == nullptr) {
            continue;
        }
        if (ci->mode != 0) {
            const double hz = x11ModeRefresh(res, ci->mode);
            const bool contains = px >= ci->x && px < ci->x + (int)ci->width
                && py >= ci->y && py < ci->y + (int)ci->height;
            if (hz > 0.0 && contains) {
                found = hz;
                freeCrtcInfo(ci);
                break;
            }
            if (hz > 0.0 && fallback <= 0.0) {
                fallback = hz;
            }
        }
        freeCrtcInfo(ci);
    }
    freeResources(res);
    const double hz = found > 0.0 ? found : fallback;
    return hz > 1.0 ? (Float)hz : (Float)0.0;
}

// ── 单实例唤起：按 pid 找顶层窗口并 `_NET_ACTIVE_WINDOW` 前置 ──────────────
static Window findWindowByPid(Display *d, Window parent, long pid, Atom pidAtom, int depth)
{
    Window root = 0, parentRet = 0;
    Window *children = nullptr;
    unsigned int count = 0;
    if (XQueryTree(d, parent, &root, &parentRet, &children, &count) == 0) {
        return 0;
    }
    Window found = 0;
    for (unsigned int i = 0; i < count && found == 0; i++) {
        const Window win = children[i];
        long value[1];
        int n = 0;
        if (getLongProperty(d, win, pidAtom, XA_CARDINAL_TYPE, value, 1, &n) && n > 0
            && value[0] == pid) {
            found = win;
        } else if (depth < 3) {
            found = findWindowByPid(d, win, pid, pidAtom, depth + 1);
        }
    }
    if (children != nullptr) {
        XFree(children);
    }
    return found;
}

Bool php_drift_x11_instance_activate(Int pid)
{
    Display *d = display();
    if (d == nullptr || pid <= 0) {
        return Bool(false);
    }
    const Window root = XDefaultRootWindow(d);
    const Atom clientList = XInternAtom(d, "_NET_CLIENT_LIST", 0);
    const Atom pidAtom = XInternAtom(d, "_NET_WM_PID", 0);
    const Atom activeAtom = XInternAtom(d, "_NET_ACTIVE_WINDOW", 0);
    if (pidAtom == 0) {
        return Bool(false);
    }

    Window found = 0;
    if (clientList != 0) {
        long wins[4096];
        int count = 0;
        if (getLongProperty(d, root, clientList, XA_WINDOW_TYPE, wins, 4096, &count)) {
            for (int i = 0; i < count && found == 0; i++) {
                const Window win = (Window)wins[i];
                long value[1];
                int n = 0;
                if (getLongProperty(d, win, pidAtom, XA_CARDINAL_TYPE, value, 1, &n)
                    && n > 0 && value[0] == (long)pid) {
                    found = win;
                }
            }
        }
    }
    if (found == 0) {
        found = findWindowByPid(d, root, (long)pid, pidAtom, 0);
    }
    if (found == 0) {
        return Bool(false);
    }

    if (activeAtom != 0) {
        XEvent ev = {};
        ev.client.type = CLIENT_MESSAGE;
        ev.client.window = found;
        ev.client.message_type = activeAtom;
        ev.client.format = 32;
        ev.client.data[0] = 2;   // source indication: pager
        ev.client.data[1] = 0;   // CurrentTime
        ev.client.data[2] = 0;
        ev.client.data[3] = 0;
        ev.client.data[4] = 0;
        XSendEvent(d, root, 0, X11_SUBSTRUCTURE_REDIRECT | X11_SUBSTRUCTURE_NOTIFY, &ev);
    }
    XMapRaised(d, found);
    XFlush(d);
    return Bool(true);
}

static void drainTrayFifo()
{
    if (g_trayFd < 0) {
        return;
    }
    char buf[4096];
    for (;;) {
        ssize_t n = read(g_trayFd, buf, sizeof(buf));
        if (n > 0) {
            g_trayPartial.append(buf, (size_t)n);
            for (;;) {
                size_t at = g_trayPartial.find('\n');
                if (at == std::string::npos) {
                    break;
                }
                std::string line = g_trayPartial.substr(0, at);
                g_trayPartial.erase(0, at + 1);
                if (!line.empty()) {
                    g_trayLines.push_back(line);
                }
            }
            continue;
        }
        if (n == 0 || (errno != EAGAIN && errno != EWOULDBLOCK && errno != EINTR)) {
            return;
        }
        if (errno == EINTR) {
            continue;
        }
        return;
    }
}

static bool popTrayLine(Array &out)
{
    while (!g_trayLines.empty()) {
        std::string line = g_trayLines.front();
        g_trayLines.pop_front();
        if (line == "click") {
            out.set("type", String("tray"));
            out.set("action", String("click"));
            return true;
        }
        if (line.compare(0, 5, "menu:") == 0) {
            char *end = nullptr;
            long id = strtol(line.c_str() + 5, &end, 10);
            if (end != line.c_str() + 5 && *end == '\0' && id >= 0) {
                out.set("type", String("tray-menu"));
                out.set("id", (Int)id);
                return true;
            }
        }
        // 非法行不进应用层：助手协议漂移不能变成野事件。
    }
    return false;
}

static double monotonicNowMs()
{
    struct timespec ts;
    clock_gettime(CLOCK_MONOTONIC, &ts);
    return (double)ts.tv_sec * 1000.0 + (double)ts.tv_nsec / 1e6;
}

/** 壳内已消化的事件（XDND 位置 / 状态、滚轮 release、MapNotify 等）不该交给 PHP。 */
static bool isNoopEvent(Array &evt)
{
    return std::string(evt.get("type").toCString()) == "noop";
}

Array php_drift_x11_wait(Float timeoutMs)
{
    installExitSignalHandlers();
    if (g_exitSignal != 0) {
        g_exitSignal = 0;
        Array out;
        out.set("type", "exit-request");
        return out;
    }

    // 无 vsync 平台"立刻要帧"给 0 会 select(0) 空转（实测 ~300fps 烧 CPU）；
    // 夹到 1ms 级最小等待（与 Win32 的 0.1ms 下限同一道防线）。
    double waitMs = (double) timeoutMs;
    if (waitMs >= 0.0 && waitMs < 1.0) {
        waitMs = 1.0;
    }

    // 整段等待共用一个截止时刻：跳过的 noop 不重置超时（否则事件洪水下
    // wait(ms) 会被拖成无限等待）。
    const double deadlineMs = waitMs >= 0.0 ? monotonicNowMs() + waitMs : -1.0;

    // XSettings 快照轮询：主题变化先于输入事件吐出，让下一帧就能用新配色。
    // poll 自带 250ms 节流；首次调用只建基线，不会在启动瞬间抖一帧。
    if (drift::x11::pollSystemAppearanceChanged()) {
        Array out;
        out.set("type", "theme");
        return out;
    }

    // 上一次 KeyPress 暂存的文本先吐：这样 wait() 的调用方看到的顺序与
    // Windows 一致（key → char），且不会让文本卡在下一个真实事件之后。
    if (!g_pendingText.empty()) {
        Array out;
        out.set("type", "char");
        out.set("text", String(g_pendingText));
        g_pendingText.clear();
        return out;
    }

    drainTrayFifo();
    Array trayOut;
    if (popTrayLine(trayOut)) {
        return trayOut;
    }

    Display *d = display();
    int wakeFd = drift::x11::ioWakeReadFd();
    const int a11yFd = driftX11A11yFd();
    if (d == nullptr && wakeFd < 0 && g_trayFd < 0) {
        Array out;
        out.set("type", "quit");
        return out;
    }

    for (;;) {
        if (g_exitSignal != 0) {
            g_exitSignal = 0;
            Array out;
            out.set("type", "exit-request");
            return out;
        }
        driftX11A11yDispatch();
        {
            Array a11yOut;
            if (driftX11A11yPopEvent(a11yOut)) {
                return a11yOut;
            }
        }

        // IME 预编辑串更新 / Done 后清空（取消）：排在按键事件之前吐
        // （XFilterEvent 触发的回调在下一轮循环顶被取走）。
        {
            Array imeOut;
            if (popImePreedit(imeOut)) {
                return imeOut;
            }
        }

        drainTrayFifo();
        if (popTrayLine(trayOut)) {
            return trayOut;
        }

        // ★ 真事件优先（与 Win32 的「真事件 > 唤醒」同序）：先看 X 队列。
        //   XPending 存在的窗口事件（含注入的键鼠 / 关窗）比 IO 完成更紧急。
        if (d != nullptr && XPending(d) > 0) {
            XEvent ev;
            XNextEvent(d, &ev);
            // XIM：组字中的键归输入法（返回 true = 已消费，不吐事件）；提交串由
            // 随后的 KeyPress 经 Xutf8LookupString 取回。
            if (XFilterEvent(&ev, 0)) {
                continue;
            }
            Array evt = eventToArray(ev);
            // 壳内已消化的事件（XDND 悬停 / 滚轮 release / MapNotify 等）直接跳过：
            // 交给 PHP 会变成一次 Message 唤醒，让事件循环白跑一整帧。
            if (isNoopEvent(evt)) {
                continue;
            }
            return evt;
        }

        // X 队列空了才轮到 IO 唤醒：先 drain 管道（一次消费），再吐 type=wake。
        // g_wakePending 兜住「select 同时报 X 与管道、但上面先返回真事件」那次，
        // 避免那条唤醒被吞掉后结果躺在完成队列里没人取（core 的不变量 ①）。
        if (drift::x11::ioWakeDrain()) {
            g_wakePending = true;
        }
        if (g_wakePending) {
            g_wakePending = false;
            Array out;
            out.set("type", "wake");
            return out;
        }

        // 剩余等待按统一截止时刻算：跳过的 noop 不把整段超时往后推。
        double remainingMs = waitMs;
        if (deadlineMs >= 0.0) {
            remainingMs = deadlineMs - monotonicNowMs();
            if (remainingMs < 0.0) {
                remainingMs = 0.0;
            }
        }

        if (d == nullptr) {
            // 有唤醒管道但没 X display（headless IO 场景）：直接睡在管道上。
            struct timeval tv;
            struct timeval *ptv = nullptr;
            double ms = remainingMs;
            if (ms >= 0.0) {
                tv.tv_sec = (long)(ms / 1000.0);
                tv.tv_usec = (long)((ms - (double)tv.tv_sec * 1000.0) * 1000.0);
                ptv = &tv;
            }
            fd_set fds;
            FD_ZERO(&fds);
            int maxfd = -1;
            if (wakeFd >= 0) {
                FD_SET(wakeFd, &fds);
                maxfd = wakeFd;
            }
            if (g_trayFd >= 0) {
                FD_SET(g_trayFd, &fds);
                if (g_trayFd > maxfd) maxfd = g_trayFd;
            }
            if (a11yFd >= 0) {
                FD_SET(a11yFd, &fds);
                if (a11yFd > maxfd) maxfd = a11yFd;
            }
            if (select(maxfd + 1, &fds, nullptr, nullptr, ptv) <= 0) {
                Array out;
                out.set("type", "timeout");
                return out;
            }
            continue;   // 回循环顶 drain 管道
        }

        // 真正阻塞：select 同时盯 X connection 与唤醒管道。
        struct timeval tv;
        struct timeval *ptv = nullptr;
        double ms = remainingMs;
        if (ms >= 0.0) {
            tv.tv_sec = (long)(ms / 1000.0);
            tv.tv_usec = (long)((ms - (double)tv.tv_sec * 1000.0) * 1000.0);
            ptv = &tv;
        }
        fd_set fds;
        FD_ZERO(&fds);
        int xfd = XConnectionNumber(d);
        FD_SET(xfd, &fds);
        int maxfd = xfd;
        if (wakeFd >= 0) {
            FD_SET(wakeFd, &fds);
            if (wakeFd > maxfd) maxfd = wakeFd;
        }
        if (g_trayFd >= 0) {
            FD_SET(g_trayFd, &fds);
            if (g_trayFd > maxfd) maxfd = g_trayFd;
        }
        if (a11yFd >= 0) {
            FD_SET(a11yFd, &fds);
            if (a11yFd > maxfd) maxfd = a11yFd;
        }
        if (select(maxfd + 1, &fds, nullptr, nullptr, ptv) <= 0) {
            Array out;
            out.set("type", "timeout");
            return out;
        }
        // 回循环顶：XPending 优先，其次 drain 管道。
    }
}

void php_drift_x11_tray_unwatch()
{
    if (g_trayFd >= 0) {
        ::close(g_trayFd);
        g_trayFd = -1;
    }
    if (g_trayKeepFd >= 0) {
        ::close(g_trayKeepFd);
        g_trayKeepFd = -1;
    }
    if (!g_trayPath.empty()) {
        ::unlink(g_trayPath.c_str());
        g_trayPath.clear();
    }
    g_trayPartial.clear();
    g_trayLines.clear();
}

Bool php_drift_x11_tray_watch(String path)
{
    std::string p(path.data(), path.length());
    if (p.empty()) {
        return Bool(false);
    }

    php_drift_x11_tray_unwatch();
    ::unlink(p.c_str());   // 崩溃残留的旧 FIFO 不能复用
    if (::mkfifo(p.c_str(), 0600) != 0) {
        return Bool(false);
    }
    int fd = ::open(p.c_str(), O_RDONLY | O_NONBLOCK);
    if (fd < 0) {
        ::unlink(p.c_str());
        return Bool(false);
    }
    // 保持只写端：没有写端时 select 会把读端一直报成可读，泵会空转。
    int keep = ::open(p.c_str(), O_WRONLY | O_NONBLOCK);
    if (keep < 0) {
        ::close(fd);
        ::unlink(p.c_str());
        return Bool(false);
    }

    g_trayFd = fd;
    g_trayKeepFd = keep;
    g_trayPath = p;
    g_trayPartial.clear();
    g_trayLines.clear();
    return Bool(true);
}

void php_drift_x11_present(Int hwnd, String rgba, Int width, Int height)
{
    Display *d = display();
    int w = (int)width, h = (int)height;
    if (d == nullptr || hwnd <= 0 || w <= 0 || h <= 0) return;

    Window win = (Window)(uintptr_t)hwnd;
    GC gc = XCreateGC(d, win, 0, nullptr);
    char *buf = (char*)malloc((size_t)w * h * 4);
    const unsigned char *src = (const unsigned char*)rgba.data();
    // ★ XImage 的 32bpp 像素是 native 32-bit **0xAARRGGBB**（masks: R=0xff0000 /
    //   G=0xff00 / B=0xff），而 toRgba() 给的是逐字节 RGBA ⇒ R 必须落到 bits 16-23。
    //   旧写法把 src[i*4+2]（B）放到那一位，等于和 Win32 的 BGRA 打包混为一谈 ——
    //   现象是整套配色红蓝互换（青绿 #009688 显示成橄榄 #889600），几何全对但颜色错。
    //   Win32 的 SetDIBitsToDevice 吃 BGRA 字节，两边口径本来就不同，不能照抄。
    for (int i = 0; i < w * h; i++) {
        ((uint32_t*)buf)[i] = 0xff000000u | ((uint32_t)src[i*4] << 16)
                              | ((uint32_t)src[i*4+1] << 8) | src[i*4+2];
    }
    XImage *img = XCreateImage(d, XDefaultVisual(d, 0), XDefaultDepth(d, 0), 2, 0,
                               buf, (unsigned int)w, (unsigned int)h, 32, w * 4);
    if (img != nullptr) {
        XPutImage(d, win, gc, img, 0, 0, 0, 0, (unsigned int)w, (unsigned int)h);
        XFlush(d);
        free(img);
    }
    free(buf);
    XFreeGC(d, gc);
}

// ───────────────────────────────────────── Skia 直贴（零拷贝取像素）──
// ★ 像素指针由 `drift_skia.cc` 零拷取出；它不是 PHP ABI 函数（不进 stub），
//   与 Win32 的 `php_drift_win_present_skia` 同一条约定。
// ★ Skia N32 在小端是 BGRA premul，XImage 32bpp 的 `0xAARRGGBB` 在内存里也是
//   B,G,R,A ⇒ **逐字节同布局**：指针直接交给 `XCreateImage`，不复制、不打包。
//   旧路径的 RGBA→0xAARRGGBB 逐像素循环（百万次/帧）与 4MB PHP 字符串全省掉。
extern "C" bool drift_skia_surface_pixels(
    int canvas,
    const unsigned char **data,
    int *w,
    int *h,
    size_t *rowBytes);

void php_drift_x11_present_skia(Int hwnd, Int canvas)
{
    Display *d = display();
    if (d == nullptr || hwnd <= 0) return;

    const unsigned char *src = nullptr;
    int w = 0;
    int h = 0;
    size_t rowBytes = 0;
    if (!drift_skia_surface_pixels((int)canvas, &src, &w, &h, &rowBytes)) return;
    if (w <= 0 || h <= 0) return;

    Window win = (Window)(uintptr_t)hwnd;
    GC gc = XCreateGC(d, win, 0, nullptr);
    XImage *img = XCreateImage(d, XDefaultVisual(d, 0), XDefaultDepth(d, 0), 2, 0,
                               (char*)src, (unsigned int)w, (unsigned int)h, 32, (int)rowBytes);
    if (img != nullptr) {
        XPutImage(d, win, gc, img, 0, 0, 0, 0, (unsigned int)w, (unsigned int)h);
        XFlush(d);
        // 只释放结构体：`data` 指向 Skia 位图，归画布管（`XDestroyImage` 会 free 它）
        free(img);
    }
    XFreeGC(d, gc);
}

// 局部直贴：XPutImage 原生支持源/目标子矩形，不复制整幅。
void php_drift_x11_present_skia_rect(
    Int hwnd, Int canvas, Int x, Int y, Int w, Int h
)
{
    Display *d = display();
    if (d == nullptr || hwnd <= 0 || w <= 0 || h <= 0) return;

    const unsigned char *src = nullptr;
    int fw = 0;
    int fh = 0;
    size_t rowBytes = 0;
    if (!drift_skia_surface_pixels((int)canvas, &src, &fw, &fh, &rowBytes)) return;

    const int rx0 = x < 0 ? 0 : (x > fw ? fw : (int)x);
    const int ry0 = y < 0 ? 0 : (y > fh ? fh : (int)y);
    const int rx1 = (int)(x + w) < rx0 ? rx0 : ((int)(x + w) > fw ? fw : (int)(x + w));
    const int ry1 = (int)(y + h) < ry0 ? ry0 : ((int)(y + h) > fh ? fh : (int)(y + h));
    if (rx1 <= rx0 || ry1 <= ry0) return;

    Window win = (Window)(uintptr_t)hwnd;
    GC gc = XCreateGC(d, win, 0, nullptr);
    XImage *img = XCreateImage(d, XDefaultVisual(d, 0), XDefaultDepth(d, 0), 2, 0,
                               (char*)src, (unsigned int)fw, (unsigned int)fh, 32, (int)rowBytes);
    if (img != nullptr) {
        XPutImage(d, win, gc, img,
                  rx0, ry0, rx0, ry0,
                  (unsigned int)(rx1 - rx0), (unsigned int)(ry1 - ry0));
        XFlush(d);
        free(img);
    }
    XFreeGC(d, gc);
}

Float php_drift_x11_now_ms()
{
    struct timespec ts;
    clock_gettime(CLOCK_MONOTONIC, &ts);
    return (Float)((double)ts.tv_sec * 1000.0 + (double)ts.tv_nsec / 1e6);
}

String php_drift_x11_config_dir()
{
    // 只返回平台基础目录（$XDG_CONFIG_HOME 或 $HOME/.config）；应用身份由
    // 组合根 / AppPaths 拼入 —— 与 Win32 同一个两层模型。
    const char *base = getenv("XDG_CONFIG_HOME");
    if (base == nullptr || *base == '\0') {
        const char *home = getenv("HOME");
        if (home == nullptr) return String("");
        char path[1024];
        snprintf(path, sizeof(path), "%s/.config", home);
        return String(path);
    }
    return String(base);
}

Array php_drift_x11_ui_languages()
{
    // 按 POSIX 的覆盖顺序取第一个非空来源：`LANGUAGE`（用户显式排序的冒号列表）
    // → `LC_ALL` → `LC_MESSAGES` → `LANG`。不跨来源合并 —— 它们本来就是
    // "后者覆盖前者"的同一份设置，合并只会造出用户没设过的顺序。
    const char *sources[] = {"LANGUAGE", "LC_ALL", "LC_MESSAGES", "LANG"};
    const char *raw = nullptr;
    for (const char *name : sources) {
        const char *value = getenv(name);
        if (value != nullptr && *value != '\0') {
            raw = value;
            break;
        }
    }

    Array out;
    if (raw == nullptr) {
        return out;   // 一个都没设 ⇒ 答不上来（调用方用应用默认）
    }

    // `zh_CN.UTF-8@euro` ⇒ `zh-CN`：去掉 `.codeset` 与 `@modifier`，下划线换连字符。
    size_t slot = 0;
    const char *cursor = raw;
    while (*cursor != '\0') {
        const char *end = cursor;
        while (*end != '\0' && *end != ':') {
            ++end;
        }

        std::string tag(cursor, (size_t)(end - cursor));
        size_t cut = tag.find_first_of(".@");
        if (cut != std::string::npos) {
            tag.resize(cut);
        }
        for (char &c : tag) {
            if (c == '_') {
                c = '-';
            }
        }

        // `C` / `POSIX` 是"没有本地化"，不是一门语言：收进来会让协商去匹配一个
        // 永远没有表的标签，还会把真正的默认语言挤掉。
        if (!tag.empty() && tag != "C" && tag != "POSIX") {
            out.set((zend_ulong)slot++, String(tag));
        }

        cursor = (*end == ':') ? end + 1 : end;
    }

    return out;
}

// ── 核心桥的 X11 实现：池体复用 core/io_pool.cc，唤醒走自管道 ──
// 与 win32/drift_win32.cc 的 ABI 包装对称，唯一差别是唤醒钩子：
//   Win32 = startIoWake()（消息专用窗 + PostMessageW）
//   X11   = startIoPipe()（非阻塞管道 + select 读端）
// 顺序同样不能反：先建唤醒通道，再起 worker（worker 一跑就可能叫醒）。
Int php_drift_thread_id() { return (Int)pthread_self(); }

Int php_drift_io_start(Int threads)
{
    if (!drift::x11::startIoPipe()) {
        return (Int)0;
    }
    // ★ 钩子必须在 core::start 之前装：worker 起来后第一条完成就可能叫醒 UI。
    drift::io::setWakeHook([](void *) { drift::x11::ioWakeNotify(); }, nullptr);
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

String php_drift_io_poll() { return String(drift::io::poll()); }
Int php_drift_io_threads() { return (Int)drift::io::threads(); }
Int php_drift_io_handled() { return (Int)drift::io::handled(); }

Int php_drift_io_stop()
{
    drift::io::stop();              // 先 join 全部 worker
    drift::io::setWakeHook(nullptr, nullptr);
    drift::x11::stopIoPipe();       // 再关管道（顺序反了 = worker 叫醒死管道）
    return (Int)0;
}

// ── 图片解码（Skia codec，与 win32/WIC 同一 ABI 契约）──
// 空数组 = 失败（格式不支持 / 文件损坏是预期内结果，跨边界抛异常要 phpx 翻译层）。
// 正数 maxWidth 收敛到 unsigned；负数/0 都当"原尺寸"。
Array php_drift_image_decode(String path, Int maxWidth)
{
    Array out;
    unsigned int width = 0;
    unsigned int height = 0;
    std::string rgba;
    const unsigned int limit = maxWidth > 0 ? (unsigned int)maxWidth : 0U;

    if (!drift::x11::decodeImageToRgba(
            std::string(path.data(), path.length()), limit, width, height, rgba)) {
        return out;
    }

    out.set("w", (Int)width);
    out.set("h", (Int)height);
    out.set("rgba", String(rgba));
    return out;
}

// ── 剪贴板多格式（与 win32 / macos 同名同契约，平台二选一编入）──
// UTF-8 直达：X11/xclip 原生 UTF-8，没有 Win32 的 UTF-16 转换负担。
// 异步 selection 协议隔离在 clipboard.cc 的 xclip 子进程里，这里只做 ABI 包装。
Array php_drift_x11_clipboard_formats()
{
    Array out;
    zend_ulong index = 0;
    for (const std::string &mime : drift::x11::clipboardFormats()) {
        out.set((zend_ulong)index++, String(mime.c_str()));
    }
    return out;
}

String php_drift_x11_clipboard_read_format(String format)
{
    const std::string fmt(format.data(), format.length());
    return String(drift::x11::clipboardReadFormat(fmt));
}

Bool php_drift_x11_clipboard_write_formats(Array formats)
{
    std::vector<std::pair<std::string, std::string>> list;
    for (const auto &entry : formats) {
        String key = entry.key;
        String value = entry.value;
        list.emplace_back(std::string(key.data(), key.length()), std::string(value.data(), value.length()));
    }
    return (Bool)drift::x11::clipboardWriteFormats(list);
}

// ── 系统外观：亮/暗 + 高对比度两轴，不伪造 X11 不存在的系统色 ──
Array php_drift_x11_system_appearance()
{
    const drift::x11::SystemAppearanceSnapshot s = drift::x11::currentSystemAppearance();
    Array out;
    out.set("dark", Bool(s.dark));
    out.set("high_contrast", Bool(s.highContrast));
    return out;
}

// ── 无障碍：AT-SPI（a11y.cc，dlopen libdbus） ──
void php_drift_x11_a11y_push(Int hwnd, Array nodes)
{
    double ox = 0.0, oy = 0.0, dpr = 1.0;
    Display *d = display();
    if (d != nullptr && hwnd > 0) {
        Window child = 0;
        int rx = 0, ry = 0;
        XTranslateCoordinates(d, (Window)(uintptr_t)hwnd, XDefaultRootWindow(d), 0, 0, &rx, &ry, &child);
        ox = rx;
        oy = ry;
        const char *raw = XGetDefault(d, "Xft", "dpi");
        if (raw != nullptr) {
            const double v = atof(raw);
            if (v > 0.0) {
                dpr = v / 96.0;
            }
        }
    }
    driftX11A11yPush((int)hwnd, nodes, ox, oy, dpr);
}

Bool php_drift_x11_a11y_available()
{
    return driftX11A11yAvailable() ? Bool(true) : Bool(false);
}

void php_drift_x11_a11y_announce(Int hwnd, String message, Bool assertive)
{
    driftX11A11yAnnounce((int)hwnd, std::string(message.data(), message.length()), (bool)assertive);
}

// ── IME：XIM 组字 + 候选窗定位 ──
// 优先 XIMPreeditCallbacks（框架画预编辑串），不支持退 XIMPreeditPosition（输入法自绘）。
// 提交串在 KeyPress 经 Xutf8LookupString 取；XOpenIM 返回 null 时安静 no-op。
void php_drift_x11_ime_set_caret(Int hwnd, Bool visible, Float x, Float y, Float h)
{
    Display *d = display();
    if (d == nullptr || hwnd <= 0) {
        return;
    }
    const Window win = (Window)(uintptr_t)hwnd;
    auto it = g_ics.find(win);
    if (!visible) {
        if (it != g_ics.end()) {
            XDestroyIC(it->second.ic);
            g_ics.erase(it);
        }
        return;
    }

    XIM im = xim();
    if (im == nullptr) {
        return;
    }
    XicSlot *slot = nullptr;
    if (it == g_ics.end()) {
        // 先要回调风格（预编辑串由框架画下划线）；输入法不支持就退回位置风格
        // （系统自绘预编辑串），不假装已接。
        XIMCallback startCb = { (XPointer)(uintptr_t)win, reinterpret_cast<XIMProc>(imePreeditStart) };
        XIMCallback doneCb = { (XPointer)(uintptr_t)win, reinterpret_cast<XIMProc>(imePreeditDone) };
        XIMCallback drawCb = { (XPointer)(uintptr_t)win, reinterpret_cast<XIMProc>(imePreeditDraw) };
        XIMCallback caretCb = { (XPointer)(uintptr_t)win, reinterpret_cast<XIMProc>(imePreeditCaret) };
        XIC ic = nullptr;
        bool callbacks = false;
        XVaNestedList cbAttrs = XVaCreateNestedList(
            0,
            XNPreeditStartCallback, &startCb,
            XNPreeditDoneCallback, &doneCb,
            XNPreeditDrawCallback, &drawCb,
            XNPreeditCaretCallback, &caretCb,
            nullptr);
        if (cbAttrs != nullptr) {
            ic = XCreateIC(im,
                           XNInputStyle, (XIMStyle)(XIM_PREEDIT_CALLBACKS | XIM_STATUS_NOTHING),
                           XNClientWindow, win,
                           XNFocusWindow, win,
                           XNPreeditAttributes, cbAttrs,
                           nullptr);
            XFree(cbAttrs);
            callbacks = ic != nullptr;
        }
        if (ic == nullptr) {
            ic = XCreateIC(im,
                           XNInputStyle, (XIMStyle)(XIM_PREEDIT_POSITION | XIM_STATUS_NOTHING),
                           XNClientWindow, win,
                           XNFocusWindow, win,
                           nullptr);
        }
        if (ic == nullptr) {
            return;   // 两种风格都不支持，留空比乱贴候选窗好
        }
        auto ins = g_ics.emplace(win, XicSlot{});
        ins.first->second.ic = ic;
        ins.first->second.callbacks = callbacks;
        slot = &ins.first->second;
        XSetICFocus(slot->ic);
    } else {
        slot = &it->second;
    }
    if (slot->spotSet && slot->x == x && slot->y == y && slot->h == h) {
        return;   // 每帧重设会重复发 XIM 协议消息
    }
    slot->spotSet = true;
    slot->x = x;
    slot->y = y;
    slot->h = h;

    XRectangle area;
    area.x = (short)x;
    area.y = (short)y;
    area.width = (unsigned short)(h > 1.0 ? h : 1.0);
    area.height = (unsigned short)(h > 1.0 ? h : 1.0);
    XPoint spot;
    spot.x = (short)x;
    spot.y = (short)(y + h);

    XVaNestedList attrs = XVaCreateNestedList(
        0, XNArea, &area, XNSpotLocation, &spot, nullptr);
    if (attrs != nullptr) {
        XSetICValues(slot->ic, XNPreeditAttributes, attrs, nullptr);
        XFree(attrs);
    }
}

// ── DPI：Xft.dpi（X resource）是 X11 事实上的缩放来源 ──
// ★ XSETTINGS 改 dpi 时会同步更新 Xft.dpi，所以读一处即可；这里现读不缓存，
//   用户中途调缩放下一次 scale() 就生效。hwnd 忽略：X11 每屏一值，无 per-monitor。
Float php_drift_x11_dpi(Int hwnd)
{
    (void)hwnd;
    Display *d = display();
    if (d == nullptr) return 96.0f;
    const char *raw = XGetDefault(d, "Xft", "dpi");
    if (raw == nullptr) return 96.0f;
    const double dpi = atof(raw);
    // 0 / 负数 / 垃圾串 ⇒ 96；与 Win32 的 Dpr 兜底同口径（桥报事实，PHP 侧也有一道）。
    return (dpi > 0.0) ? (Float)dpi : 96.0f;
}

// 光标：按 shape 缓存字形，避免每次命中都 XCreateFontCursor + XFreeCursor。
static unsigned long g_cursors[8] = {0};
static bool g_cursorsReady = false;

void php_drift_x11_set_cursor(Int hwnd, Int shape)
{
    Display *d = display();
    if (d == nullptr || hwnd <= 0) return;
    int idx = (int)shape;
    if (idx < 0 || idx >= 8) idx = 0;
    if (!g_cursorsReady) {
        for (int i = 0; i < 8; i++) g_cursors[i] = XCreateFontCursor(d, XC_SHAPES[i]);
        g_cursorsReady = true;
    }
    XDefineCursor(d, (Window)(uintptr_t)hwnd, g_cursors[idx]);
    XFlush(d);
}

// 无边框：写 _MOTIF_WM_HINTS{flags=decorations, decorations=0}，主流 WM 都认。
// Motif hints 是 5 个 long（MWM_HINTS 结构），值 2 表示 decorations 字段有效。
void php_drift_x11_set_frameless(Int hwnd, Int dragHeight)
{
    (void)dragHeight;   // EWMH 没有"拖动带高度"属性，命中由 WM 按整窗判定
    Display *d = display();
    if (d == nullptr || hwnd <= 0) return;
    const Atom motif = XInternAtom(d, "_MOTIF_WM_HINTS", 0);
    if (motif == 0) return;
    long hints[5] = {2L, 0L, 0L, 0L, 0L};   // flags=decorations, decorations=none
    XChangeProperty(d, (Window)(uintptr_t)hwnd, motif, motif,
                    PROP_FORMAT_32, PROP_REPLACE,
                    (const unsigned char *)hints, 5);
    XFlush(d);
}

// 拖拽：EWMH _NET_WM_MOVERESIZE — 发 ClientMessage 给 root，WM 接管交互移动。
// 与 Win32 的 SendMessage(WM_NCLBUTTONDOWN,HTCAPTION) 同用途，都是"交给 OS 拖窗"。
void php_drift_x11_begin_drag(Int hwnd)
{
    Display *d = display();
    if (d == nullptr || hwnd <= 0) return;
    const Window win = (Window)(uintptr_t)hwnd;
    Window root, child;
    int rx, ry, wx, wy;
    unsigned int mask;
    if (XQueryPointer(d, win, &root, &child, &rx, &ry, &wx, &wy, &mask) == 0) return;

    const Atom op = XInternAtom(d, "_NET_WM_MOVERESIZE", 0);
    if (op == 0) return;
    XEvent ev;
    memset(&ev, 0, sizeof(ev));
    ev.client.type = CLIENT_MESSAGE;
    ev.client.window = win;
    ev.client.message_type = op;
    ev.client.format = 32;
    ev.client.data[0] = (long)rx;
    ev.client.data[1] = (long)ry;
    ev.client.data[2] = MOVERESIZE_MOVE;
    ev.client.data[3] = BUTTON1;
    ev.client.data[4] = 1;   // source: application
    XSendEvent(d, root, 0, X11_SUBSTRUCTURE_REDIRECT | X11_SUBSTRUCTURE_NOTIFY, &ev);
    XFlush(d);
}
