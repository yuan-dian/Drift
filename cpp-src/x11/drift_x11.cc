#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <errno.h>
#include <stdint.h>
#include <unistd.h>
#include <fcntl.h>
#include <sys/stat.h>
#include <sys/select.h>
#include <sys/time.h>
#include <time.h>
#include <deque>
#include <string>
#include <unordered_map>
#include <phpx.h>

// 跨平台 IO 线程池（core 是平台无关池体）+ Linux 自管道唤醒钩子。
// ★ io_pool.h 在 ../core/（app 工程是 cpp-src/x11 → cpp-src/core；probe 工程是
//   native/ → core/，两边相对位置一致）。io_wake.h 与本文件同目录。
#include "../core/io_pool.h"
#include "io_wake.h"
#include "image_decode.h"
#include "clipboard.h"
#include "system_appearance.h"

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
        struct { int type; unsigned long serial; Bool_ send_event; Display *display; Window window;
                 int x, y, width, height, border_width; Window above; Bool_ override_redirect; } configure;
        struct { int type; unsigned long serial; Bool_ send_event; Display *display; Window window;
                 Window subwindow; Time time; int x, y, x_root, y_root; unsigned int state, button; Bool_ same_screen; } button;
        struct { int type; unsigned long serial; Bool_ send_event; Display *display; Window window;
                 Window subwindow; Time time; int x, y, x_root, y_root; unsigned int state; char is_hint; Bool_ same_screen; } motion;
        struct { int type; unsigned long serial; Bool_ send_event; Display *display; Window window;
                 Window subwindow; Time time; int x, y, x_root, y_root; unsigned int state, keycode; Bool_ same_screen; } key;
        struct { int type; unsigned long serial; Bool_ send_event; Display *display; Window window;
                 Atom message_type; int format; long data[5]; } client;
        struct { int type; unsigned long serial; Bool_ send_event; Display *display; Window window;
                 int mode; int detail; } focus;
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

    // XIM：只做"候选窗贴插入符"这一件事。组合文字事件框架层还没有 ImeEvent，
    // 这里不假装实现输入，只把 EventLoop 已经算好的矩形交给 XIM 的 spot location。
    typedef struct _XIM *XIM;
    typedef struct _XIC *XIC;
    typedef unsigned long XIMStyle;
    typedef void *XVaNestedList;
    struct XPoint { short x, y; };
    struct XRectangle { short x, y; unsigned short width, height; };
    XIM XOpenIM(Display *d, void *rms, char *res_name, char *res_class);
    int XCloseIM(XIM im);
    XIC XCreateIC(XIM im, ...);
    void XDestroyIC(XIC ic);
    int XSetICFocus(XIC ic);
    int XSetICValues(XIC ic, ...);
    XVaNestedList XVaCreateNestedList(int unused, ...);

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

    unsigned long pthread_self(void);
}

// EWMH / ICCCM 常量（Xutil.h / Xatom.h 的数值，避免引入整套头）。
static const long X11_PMIN_SIZE = 1L << 4;      // XSizeHints.flags 的 min_width/min_height 有效位
static const long X11_SUBSTRUCTURE_REDIRECT = 1L << 20;
static const long X11_SUBSTRUCTURE_NOTIFY = 1L << 19;
static const unsigned long XA_ATOM_TYPE = 4;     // XGetWindowProperty 的 req_type：XA_ATOM
static const int CLIENT_MESSAGE = 33;            // XEvent.type：ClientMessage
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
static const char *const XNArea = "area";
static const char *const XNSpotLocation = "spotLocation";
static const XIMStyle XIM_PREEDIT_POSITION = 0x0004L;
static const XIMStyle XIM_STATUS_NOTHING = 0x0400L;

static Display *g_display = nullptr;
static Atom g_wmDelete = 0;
static XIM g_xim = nullptr;
static std::unordered_map<Window, XIC> g_ics;

// KeyPress 一次要吐两条事件（key 给加速键 / char 给文本），而 XNextEvent
// 一次只返回一条 ⇒ 文本暂存到下一次 wait()。与 Win32 的 WM_KEYDOWN→WM_CHAR
// 同序；ctrl/alt 组合不产生文本（与 WM_CHAR 的行为一致）。
static char g_pendingChar[8] = {0};

// IO 唤醒与文本同理：一次 wait 只吐一条事件，select 可能同时被真 X 事件和
// 唤醒管道叫醒 ⇒ 真事件优先，唤醒先记在这里，下一轮 wait 吐（与 Win32 的
// consumeWake「真事件 > 唤醒」同序）。管道字节已 drain，标记是唯一的暂存处。
static bool g_wakePending = false;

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

static Array eventToArray(const XEvent &ev)
{
    Array out;
    out.set("hwnd", (Int)(uintptr_t)ev.any.window);

    switch (ev.any.type) {
        case 19: // ConfigureNotify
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
            const KeySym sym = XKeycodeToKeysym(ev.any.display, ev.key.keycode, 0);
            const char *name = keyName(sym);
            const Bool_ ctrl = (ev.key.state & 4) != 0;
            const Bool_ alt = (ev.key.state & 8) != 0;
            const Bool_ shift = (ev.key.state & 1) != 0;
            char text[8] = {0};
            // Ctrl/Alt 组合不产生文本（与 WM_CHAR 一致）：Ctrl+A 只该是加速键，
            // 不该顺手往输入框里插一个 'a'。
            const int len = (ctrl || alt) ? 0 : utf8FromKeySym(sym, text);

            // 有文本 + 有键名（如 'a'）：先吐 key，文本暂存给下一次 wait，
            // 与 Windows 的 WM_KEYDOWN → WM_CHAR 同序。只有文本（标点 / 非 Latin）
            // 没有键名时直接吐 char。
            if (len > 0 && name[0] == '\0') {
                out.set("type", "char");
                out.set("text", String(text));
                break;
            }
            if (len > 0) {
                memcpy(g_pendingChar, text, (size_t) len + 1);
            }
            if (name[0] != '\0') {
                out.set("type", "key");
                out.set("key", String(name));
                out.set("ctrl", ctrl);
                out.set("alt", alt);
                out.set("shift", shift);
            } else {
                out.set("type", "noop");
            }
            break;
        }
        case 33: // ClientMessage
            out.set("type", String((Int)ev.client.data[0] == (Int)g_wmDelete ? "close-requested" : "noop"));
            break;
        case FOCUS_OUT:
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
    // 事件掩码按 X11/X.h 的标准位：KeyPress(0)|ButtonPress(2)|ButtonRelease(3)|
    // PointerMotion(6)|Exposure(15)|StructureNotify(17)|FocusChange(21)。
    // ★ FocusChange 是 deactivate 事件的来源：不订阅 ⇒ WM_DELETE_WINDOW 之外，
    //   用户 Alt+Tab 切走时桥收不到 FocusOut，手势收口链路（capture/gesture/drag）会卡住。
    XSelectInput(d, win, (1L << 0) | (1L << 2) | (1L << 3) | (1L << 6) | (1L << 15) | (1L << 17)
                 | FOCUS_CHANGE_MASK);
    XMapWindow(d, win);
    if (g_wmDelete != 0) XSetWMProtocols(d, win, &g_wmDelete, 1);
    XFlush(d);
    return (Int)(uintptr_t)win;
}

void php_drift_x11_show(Int hwnd)
{
    Display *d = display();
    if (d != nullptr && hwnd > 0) {
        XMapWindow(d, (Window)(uintptr_t)hwnd);
        XFlush(d);
    }
}

void php_drift_x11_destroy(Int hwnd)
{
    Display *d = display();
    if (d != nullptr && hwnd > 0) {
        const Window win = (Window)(uintptr_t)hwnd;
        const auto it = g_ics.find(win);
        if (it != g_ics.end()) {
            XDestroyIC(it->second);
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
    bool maxV = false, maxH = false, isFull = false;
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
            }
            XFree(prop);
        }
    }
    out.set("max_v", Bool(maxV));
    out.set("max_h", Bool(maxH));
    out.set("fullscreen", Bool(isFull));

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

Array php_drift_x11_wait(Float timeoutMs)
{
    // 无 vsync 平台"立刻要帧"给 0 会 select(0) 空转（实测 ~300fps 烧 CPU）；
    // 夹到 1ms 级最小等待（与 Win32 的 0.1ms 下限同一道防线）。
    double waitMs = (double) timeoutMs;
    if (waitMs >= 0.0 && waitMs < 1.0) {
        waitMs = 1.0;
    }

    // XSettings 快照轮询：主题变化先于输入事件吐出，让下一帧就能用新配色。
    // poll 自带 250ms 节流；首次调用只建基线，不会在启动瞬间抖一帧。
    if (drift::x11::pollSystemAppearanceChanged()) {
        Array out;
        out.set("type", "theme");
        return out;
    }

    // 上一次 KeyPress 暂存的文本先吐：这样 wait() 的调用方看到的顺序与
    // Windows 一致（key → char），且不会让文本卡在下一个真实事件之后。
    if (g_pendingChar[0] != '\0') {
        Array out;
        out.set("type", "char");
        out.set("text", String(g_pendingChar));
        g_pendingChar[0] = '\0';
        return out;
    }

    drainTrayFifo();
    Array trayOut;
    if (popTrayLine(trayOut)) {
        return trayOut;
    }

    Display *d = display();
    int wakeFd = drift::x11::ioWakeReadFd();
    if (d == nullptr && wakeFd < 0 && g_trayFd < 0) {
        Array out;
        out.set("type", "quit");
        return out;
    }

    for (;;) {
        drainTrayFifo();
        if (popTrayLine(trayOut)) {
            return trayOut;
        }

        // ★ 真事件优先（与 Win32 的「真事件 > 唤醒」同序）：先看 X 队列。
        //   XPending 存在的窗口事件（含注入的键鼠 / 关窗）比 IO 完成更紧急。
        if (d != nullptr && XPending(d) > 0) {
            XEvent ev;
            XNextEvent(d, &ev);
            return eventToArray(ev);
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

        if (d == nullptr) {
            // 有唤醒管道但没 X display（headless IO 场景）：直接睡在管道上。
            struct timeval tv;
            struct timeval *ptv = nullptr;
            double ms = waitMs;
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
        double ms = waitMs;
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

// ── 剪贴板纯文本三件套（与 win32 同名同契约，平台二选一编入）──
// UTF-8 直达：X11/xclip 原生 UTF-8，没有 Win32 的 UTF-16 转换负担。
// 异步 selection 协议隔离在 clipboard.cc 的 xclip 子进程里，这里只做 ABI 包装。
String php_drift_x11_clipboard_read_text()
{
    return String(drift::x11::clipboardReadText());
}

void php_drift_x11_clipboard_write_text(String text)
{
    drift::x11::clipboardWriteText(std::string(text.data(), text.length()));
}

Bool php_drift_x11_clipboard_has_text()
{
    return (Bool)drift::x11::clipboardHasText();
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

// ── IME 插入符定位（XIM spot location）──
// ★ 仅定位候选窗：框架层还没有 ImeEvent，组合文字/预编辑串不在这里处理。
//   Xvfb 无输入方法时 XOpenIM 返回 null ⇒ 安静 no-op，不能因为没 IM 就崩。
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
            XDestroyIC(it->second);
            g_ics.erase(it);
        }
        return;
    }

    XIM im = xim();
    if (im == nullptr) {
        return;
    }
    if (it == g_ics.end()) {
        XIC ic = XCreateIC(im,
                           XNInputStyle, (XIMStyle)(XIM_PREEDIT_POSITION | XIM_STATUS_NOTHING),
                           XNClientWindow, win,
                           XNFocusWindow, win,
                           nullptr);
        if (ic == nullptr) {
            return;   // 这个 IM 不支持 position 风格，留空比乱贴候选窗好
        }
        it = g_ics.emplace(win, ic).first;
    }
    XSetICFocus(it->second);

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
        XSetICValues(it->second, XNPreeditAttributes, attrs, nullptr);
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
