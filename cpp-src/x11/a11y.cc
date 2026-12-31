#include "a11y.h"

#include <dlfcn.h>
#include <cstdint>
#include <cstdio>
#include <cstdlib>
#include <cstring>
#include <deque>
#include <string>
#include <unordered_map>
#include <vector>

// ── libdbus 最小 ABI 声明（公开稳定布局；只用到的方法与结构） ──────────────

typedef int dbus_bool_t;
typedef uint32_t dbus_uint32_t;
typedef int32_t dbus_int32_t;
typedef int16_t dbus_int16_t;

struct DBusConnection;
struct DBusMessage;

struct DBusErrorBuf
{
    const char *name;
    const char *message;
    unsigned char pad[240];
};

struct DBusMessageIter
{
    void *dummy1;
    void *dummy2;
    dbus_uint32_t dummy3;
    int dummy4, dummy5, dummy6, dummy7, dummy8, dummy9, dummy10, dummy11;
    int pad1, pad2;
    void *pad3;
};

struct DBusObjectPathVTable
{
    void (*unregister_function)(DBusConnection *, void *);
    int (*message_function)(DBusConnection *, DBusMessage *, void *);
    void (*pad1)(void *);
    void (*pad2)(void *);
    void (*pad3)(void *);
    void (*pad4)(void *);
};

namespace {

void *g_lib = nullptr;
void (*p_error_init)(DBusErrorBuf *) = nullptr;
void (*p_error_free)(DBusErrorBuf *) = nullptr;
DBusConnection *(*p_bus_get_private)(int, DBusErrorBuf *) = nullptr;
DBusConnection *(*p_conn_open_private)(const char *, DBusErrorBuf *) = nullptr;
dbus_bool_t (*p_bus_register)(DBusConnection *, DBusErrorBuf *) = nullptr;
const char *(*p_get_unique_name)(DBusConnection *) = nullptr;
void (*p_set_exit_on_disconnect)(DBusConnection *, dbus_bool_t) = nullptr;
dbus_bool_t (*p_read_write_dispatch)(DBusConnection *, int) = nullptr;
dbus_bool_t (*p_get_unix_fd)(DBusConnection *, int *) = nullptr;
dbus_bool_t (*p_send)(DBusConnection *, DBusMessage *, dbus_uint32_t *) = nullptr;
void (*p_flush)(DBusConnection *) = nullptr;
dbus_bool_t (*p_register_path)(DBusConnection *, const char *, const DBusObjectPathVTable *, void *) = nullptr;
dbus_bool_t (*p_unregister_path)(DBusConnection *, const char *) = nullptr;
void (*p_conn_unref)(DBusConnection *) = nullptr;
void (*p_conn_close)(DBusConnection *) = nullptr;
DBusMessage *(*p_new_method_call)(const char *, const char *, const char *, const char *) = nullptr;
DBusMessage *(*p_new_method_return)(DBusMessage *) = nullptr;
DBusMessage *(*p_new_signal)(const char *, const char *, const char *) = nullptr;
DBusMessage *(*p_new_error)(DBusMessage *, const char *, const char *) = nullptr;
const char *(*p_msg_iface)(DBusMessage *) = nullptr;
const char *(*p_msg_member)(DBusMessage *) = nullptr;
dbus_bool_t (*p_iter_init)(DBusMessage *, DBusMessageIter *) = nullptr;
int (*p_iter_arg_type)(DBusMessageIter *) = nullptr;
void (*p_iter_get_basic)(DBusMessageIter *, void *) = nullptr;
dbus_bool_t (*p_iter_next)(DBusMessageIter *) = nullptr;
void (*p_iter_recurse)(DBusMessageIter *, DBusMessageIter *) = nullptr;
void (*p_iter_init_append)(DBusMessage *, DBusMessageIter *) = nullptr;
dbus_bool_t (*p_iter_append_basic)(DBusMessageIter *, int, const void *) = nullptr;
dbus_bool_t (*p_iter_open_container)(DBusMessageIter *, int, const char *, DBusMessageIter *) = nullptr;
dbus_bool_t (*p_iter_close_container)(DBusMessageIter *, DBusMessageIter *) = nullptr;
DBusMessage *(*p_send_with_reply)(DBusConnection *, DBusMessage *, int, DBusErrorBuf *) = nullptr;
void (*p_msg_unref)(DBusMessage *) = nullptr;

bool loadLib()
{
    if (g_lib != nullptr) {
        return true;
    }
    void *h = dlopen("libdbus-1.so.3", RTLD_NOW | RTLD_LOCAL);
    if (h == nullptr) {
        h = dlopen("libdbus-1.so", RTLD_NOW | RTLD_LOCAL);
    }
    if (h == nullptr) {
        return false;
    }
#define DRIFT_DBUS_SYM(var, name) \
    var = reinterpret_cast<decltype(var)>(dlsym(h, #name)); \
    if (var == nullptr) { \
        return false; \
    }
    DRIFT_DBUS_SYM(p_error_init, dbus_error_init)
    DRIFT_DBUS_SYM(p_error_free, dbus_error_free)
    DRIFT_DBUS_SYM(p_bus_get_private, dbus_bus_get_private)
    DRIFT_DBUS_SYM(p_conn_open_private, dbus_connection_open_private)
    DRIFT_DBUS_SYM(p_bus_register, dbus_bus_register)
    DRIFT_DBUS_SYM(p_get_unique_name, dbus_bus_get_unique_name)
    DRIFT_DBUS_SYM(p_set_exit_on_disconnect, dbus_connection_set_exit_on_disconnect)
    DRIFT_DBUS_SYM(p_read_write_dispatch, dbus_connection_read_write_dispatch)
    DRIFT_DBUS_SYM(p_get_unix_fd, dbus_connection_get_unix_fd)
    DRIFT_DBUS_SYM(p_send, dbus_connection_send)
    DRIFT_DBUS_SYM(p_flush, dbus_connection_flush)
    DRIFT_DBUS_SYM(p_register_path, dbus_connection_register_object_path)
    DRIFT_DBUS_SYM(p_unregister_path, dbus_connection_unregister_object_path)
    DRIFT_DBUS_SYM(p_conn_unref, dbus_connection_unref)
    DRIFT_DBUS_SYM(p_conn_close, dbus_connection_close)
    DRIFT_DBUS_SYM(p_new_method_call, dbus_message_new_method_call)
    DRIFT_DBUS_SYM(p_new_method_return, dbus_message_new_method_return)
    DRIFT_DBUS_SYM(p_new_signal, dbus_message_new_signal)
    DRIFT_DBUS_SYM(p_new_error, dbus_message_new_error)
    DRIFT_DBUS_SYM(p_msg_iface, dbus_message_get_interface)
    DRIFT_DBUS_SYM(p_msg_member, dbus_message_get_member)
    DRIFT_DBUS_SYM(p_iter_init, dbus_message_iter_init)
    DRIFT_DBUS_SYM(p_iter_arg_type, dbus_message_iter_get_arg_type)
    DRIFT_DBUS_SYM(p_iter_get_basic, dbus_message_iter_get_basic)
    DRIFT_DBUS_SYM(p_iter_next, dbus_message_iter_next)
    DRIFT_DBUS_SYM(p_iter_recurse, dbus_message_iter_recurse)
    DRIFT_DBUS_SYM(p_iter_init_append, dbus_message_iter_init_append)
    DRIFT_DBUS_SYM(p_iter_append_basic, dbus_message_iter_append_basic)
    DRIFT_DBUS_SYM(p_iter_open_container, dbus_message_iter_open_container)
    DRIFT_DBUS_SYM(p_iter_close_container, dbus_message_iter_close_container)
    DRIFT_DBUS_SYM(p_send_with_reply, dbus_connection_send_with_reply_and_block)
    DRIFT_DBUS_SYM(p_msg_unref, dbus_message_unref)
#undef DRIFT_DBUS_SYM
    g_lib = h;
    return true;
}

DBusConnection *g_conn = nullptr;
bool g_tried = false;
std::string g_name;

struct A11yNode
{
    long long id = 0;
    long long parent = -1;
    int winHwnd = 0;
    std::string role, name, value, hint, automationId;
    bool enabled = true, focused = false, focusable = false;
    int selectState = 0, expandState = 0, level = 0;
    double x = 0, y = 0, w = 0, h = 0, rangeMin = 0, rangeMax = 0;
    double originX = 0, originY = 0, dpr = 1.0;
};

std::unordered_map<long long, A11yNode> g_nodes;
std::vector<int> g_windows;
std::unordered_map<long long, std::vector<long long>> g_children;

struct PendingA11y
{
    std::string type;
    long long id = 0;
    int hwnd = 0;
    std::string value;
};
std::deque<PendingA11y> g_events;

int onMessage(DBusConnection *conn, DBusMessage *msg, void *data);

const DBusObjectPathVTable *vtable()
{
    static DBusObjectPathVTable vt = {nullptr, &onMessage, nullptr, nullptr, nullptr, nullptr};
    return &vt;
}

std::string nodePath(long long id)
{
    char buf[64];
    if (id == 0) {
        return "/org/drift/a11y";
    }
    if (id < 0) {
        std::snprintf(buf, sizeof(buf), "/org/drift/a11y/w/%d", (int)(-id));
        return buf;
    }
    std::snprintf(buf, sizeof(buf), "/org/drift/a11y/n/%lld", id);
    return buf;
}

const A11yNode *findNode(long long id)
{
    const auto it = g_nodes.find(id);
    return it == g_nodes.end() ? nullptr : &it->second;
}

std::vector<long long> childrenOf(long long id)
{
    const auto it = g_children.find(id);
    return it == g_children.end() ? std::vector<long long>{} : it->second;
}

int atspiRole(const std::string &role)
{
    if (role == "button") return 43;
    if (role == "textfield") return 79;
    if (role == "combobox") return 11;
    if (role == "scroll") return 49;
    if (role == "table") return 55;
    if (role == "tree") return 65;
    if (role == "treeitem") return 91;
    if (role == "row") return 90;
    if (role == "dialog") return 16;
    if (role == "menubar") return 34;
    if (role == "menu") return 33;
    if (role == "menuitem") return 35;
    if (role == "separator") return 50;
    if (role == "checkbox") return 7;
    if (role == "radio") return 44;
    if (role == "switch") return 62;
    if (role == "progress") return 42;
    if (role == "slider") return 51;
    return 39;
}

const char *atspiRoleName(int role)
{
    switch (role) {
        case 43: return "push button";
        case 79: return "entry";
        case 11: return "combo box";
        case 49: return "scroll pane";
        case 55: return "table";
        case 65: return "tree";
        case 91: return "tree item";
        case 90: return "table row";
        case 16: return "dialog";
        case 34: return "menu bar";
        case 33: return "menu";
        case 35: return "menu item";
        case 50: return "separator";
        case 7: return "check box";
        case 44: return "radio button";
        case 62: return "toggle button";
        case 42: return "progress bar";
        case 51: return "slider";
        case 23: return "frame";
        case 75: return "application";
        default: return "panel";
    }
}

bool actionable(const std::string &role)
{
    return role == "button" || role == "menuitem" || role == "treeitem" || role == "row"
        || role == "checkbox" || role == "radio" || role == "switch"
        || role == "combobox" || role == "menu";
}

int roleOf(long long id)
{
    if (id == 0) return 75;
    if (id < 0) return 23;
    const A11yNode *n = findNode(id);
    return n != nullptr ? atspiRole(n->role) : 39;
}

std::string nameOf(long long id)
{
    if (id <= 0) return "";
    const A11yNode *n = findNode(id);
    return n != nullptr ? n->name : "";
}

std::string hintOf(long long id)
{
    if (id <= 0) return "";
    const A11yNode *n = findNode(id);
    return n != nullptr ? n->hint : "";
}

std::string automationIdOf(long long id)
{
    if (id <= 0) return "";
    const A11yNode *n = findNode(id);
    return n != nullptr ? n->automationId : "";
}

long long parentOf(long long id)
{
    if (id == 0) return 0;
    if (id < 0) return 0;
    const A11yNode *n = findNode(id);
    return n != nullptr ? n->parent : -1;
}

int indexInParent(long long id)
{
    if (id == 0) return 0;
    const long long parent = parentOf(id);
    const std::vector<long long> kids = childrenOf(parent);
    int idx = 0;
    for (const long long k : kids) {
        if (k == id) {
            return idx;
        }
        ++idx;
    }
    return 0;
}

void extentsOf(long long id, int coordType, int out[4])
{
    out[0] = out[1] = out[2] = out[3] = 0;
    if (id <= 0) {
        return;
    }
    const A11yNode *n = findNode(id);
    if (n == nullptr) {
        return;
    }
    double x = n->x * n->dpr;
    double y = n->y * n->dpr;
    const double w = n->w * n->dpr;
    const double h = n->h * n->dpr;
    if (coordType == 0) {
        x += n->originX;
        y += n->originY;
    } else if (coordType == 2 && n->parent > 0) {
        const A11yNode *p = findNode(n->parent);
        if (p != nullptr) {
            x -= p->x * p->dpr;
            y -= p->y * p->dpr;
        }
    }
    out[0] = (int)x;
    out[1] = (int)y;
    out[2] = (int)w;
    out[3] = (int)h;
}

dbus_uint32_t stateBits(const A11yNode *n)
{
    if (n == nullptr) {
        return 0;
    }
    dbus_uint32_t w = 0;
    if (n->enabled) {
        w |= (1u << 8) | (1u << 24);
    }
    if (n->focusable) w |= 1u << 11;
    if (n->focused) w |= 1u << 12;
    if (n->selectState != 0) {
        w |= 1u << 22;
        if (n->selectState == 2) w |= 1u << 23;
    }
    if (n->expandState != 0) {
        w |= 1u << 9;
        if (n->expandState == 2) w |= 1u << 10;
    }
    if ((n->role == "checkbox" || n->role == "radio" || n->role == "switch") && n->selectState == 2) {
        w |= 1u << 4;
    }
    w |= (1u << 25) | (1u << 30);
    if (n->role == "textfield") w |= 1u << 7;
    return w;
}

void appendStr(DBusMessageIter *it, const char *s)
{
    p_iter_append_basic(it, 's', &s);
}

void appendPath(DBusMessageIter *it, const char *s)
{
    p_iter_append_basic(it, 'o', &s);
}

void appendI32(DBusMessageIter *it, int v)
{
    const dbus_int32_t x = v;
    p_iter_append_basic(it, 'i', &x);
}

void appendI16(DBusMessageIter *it, int v)
{
    const dbus_int16_t x = (dbus_int16_t)v;
    p_iter_append_basic(it, 'n', &x);
}

void appendU32(DBusMessageIter *it, unsigned v)
{
    const dbus_uint32_t x = v;
    p_iter_append_basic(it, 'u', &x);
}

void appendBool(DBusMessageIter *it, bool v)
{
    const dbus_bool_t x = v ? 1 : 0;
    p_iter_append_basic(it, 'b', &x);
}

void appendDouble(DBusMessageIter *it, double v)
{
    p_iter_append_basic(it, 'd', &v);
}

void appendRef(DBusMessageIter *it, const std::string &name, long long id)
{
    DBusMessageIter st;
    p_iter_open_container(it, 'r', nullptr, &st);
    appendStr(&st, name.c_str());
    appendPath(&st, nodePath(id).c_str());
    p_iter_close_container(it, &st);
}

/** AT-SPI 空对象引用（Component.xml 约定 `"/org/a11y/atspi/null"`），仍是 `(so)` 结构体。 */
void appendNullRef(DBusMessageIter *it)
{
    DBusMessageIter st;
    p_iter_open_container(it, 'r', nullptr, &st);
    appendStr(&st, "");
    appendPath(&st, "/org/a11y/atspi/null");
    p_iter_close_container(it, &st);
}

void appendVariantStr(DBusMessageIter *it, const char *s)
{
    DBusMessageIter v;
    p_iter_open_container(it, 'v', "s", &v);
    appendStr(&v, s);
    p_iter_close_container(it, &v);
}

void appendVariantI32(DBusMessageIter *it, int x)
{
    DBusMessageIter v;
    p_iter_open_container(it, 'v', "i", &v);
    appendI32(&v, x);
    p_iter_close_container(it, &v);
}

void appendVariantU32(DBusMessageIter *it, unsigned x)
{
    DBusMessageIter v;
    p_iter_open_container(it, 'v', "u", &v);
    appendU32(&v, x);
    p_iter_close_container(it, &v);
}

void appendVariantDouble(DBusMessageIter *it, double x)
{
    DBusMessageIter v;
    p_iter_open_container(it, 'v', "d", &v);
    appendDouble(&v, x);
    p_iter_close_container(it, &v);
}

void appendVariantRef(DBusMessageIter *it, const std::string &name, long long id)
{
    DBusMessageIter v;
    p_iter_open_container(it, 'v', "(so)", &v);
    appendRef(&v, name, id);
    p_iter_close_container(it, &v);
}

void sendReply(DBusConnection *conn, DBusMessage *reply)
{
    if (reply == nullptr) {
        return;
    }
    p_send(conn, reply, nullptr);
    p_flush(conn);
    p_msg_unref(reply);
}

bool readStr(DBusMessageIter *it, std::string &out)
{
    if (p_iter_arg_type(it) != 's') {
        return false;
    }
    const char *s = nullptr;
    p_iter_get_basic(it, &s);
    out = s != nullptr ? s : "";
    return true;
}

bool readI32(DBusMessageIter *it, int &out)
{
    if (p_iter_arg_type(it) != 'i') {
        return false;
    }
    p_iter_get_basic(it, &out);
    return true;
}

bool readU32(DBusMessageIter *it, unsigned &out)
{
    if (p_iter_arg_type(it) != 'u') {
        return false;
    }
    dbus_uint32_t v = 0;
    p_iter_get_basic(it, &v);
    out = v;
    return true;
}

void queueEvent(const char *type, long long id, const std::string &value)
{
    const A11yNode *n = findNode(id);
    PendingA11y e;
    e.type = type;
    e.id = id;
    e.hwnd = n != nullptr ? n->winHwnd : 0;
    e.value = value;
    g_events.push_back(e);
}

void emitEvent(long long id, const char *eventName, const char *detail, int detail1, const char *variantStr)
{
    if (g_conn == nullptr) {
        return;
    }
    DBusMessage *sig = p_new_signal(nodePath(id).c_str(), "org.a11y.atspi.Event.Object", eventName);
    if (sig == nullptr) {
        return;
    }
    DBusMessageIter it;
    p_iter_init_append(sig, &it);
    appendStr(&it, detail);
    appendI32(&it, detail1);
    appendI32(&it, 0);
    appendVariantStr(&it, variantStr);
    DBusMessageIter dict;
    p_iter_open_container(&it, 'a', "{sv}", &dict);
    p_iter_close_container(&it, &dict);
    p_send(g_conn, sig, nullptr);
    p_flush(g_conn);
    p_msg_unref(sig);
}

bool ensureConnected()
{
    if (g_conn != nullptr) {
        return true;
    }
    if (g_tried) {
        return false;
    }
    g_tried = true;
    if (!loadLib()) {
        return false;
    }

    DBusErrorBuf err;
    p_error_init(&err);
    DBusConnection *session = p_bus_get_private(0, &err);
    if (session == nullptr) {
        return false;
    }
    p_set_exit_on_disconnect(session, 0);

    std::string address;
    DBusMessage *m = p_new_method_call("org.a11y.Bus", "/org/a11y/bus", "org.a11y.Bus", "GetAddress");
    DBusMessage *r = m != nullptr ? p_send_with_reply(session, m, 2000, &err) : nullptr;
    if (m != nullptr) {
        p_msg_unref(m);
    }
    if (r != nullptr) {
        DBusMessageIter it;
        if (p_iter_init(r, &it) && p_iter_arg_type(&it) == 's') {
            const char *s = nullptr;
            p_iter_get_basic(&it, &s);
            if (s != nullptr) {
                address = s;
            }
        }
        p_msg_unref(r);
    }
    // `dbus_bus_get_private` 返回私有连接：必须先 close 再 unref，否则 libdbus
    // 在最后一个引用被丢弃时判定"连接未关闭"并 abort（退出码 -6）。
    p_conn_close(session);
    p_conn_unref(session);
    if (address.empty()) {
        return false;
    }

    DBusConnection *conn = p_conn_open_private(address.c_str(), &err);
    if (conn == nullptr) {
        return false;
    }
    p_set_exit_on_disconnect(conn, 0);
    if (!p_bus_register(conn, &err)) {
        p_conn_close(conn);
        p_conn_unref(conn);
        return false;
    }
    g_conn = conn;
    const char *unique = p_get_unique_name(conn);
    g_name = unique != nullptr ? unique : "";
    p_register_path(conn, nodePath(0).c_str(), vtable(), (void *)0);

    // 应用根 Embed 到 AT-SPI 注册表（registry root 是 socket）。
    DBusMessage *embed = p_new_method_call(
        "org.a11y.atspi.Registry", "/org/a11y/atspi/accessible/root",
        "org.a11y.atspi.Socket", "Embed");
    if (embed != nullptr) {
        DBusMessageIter it;
        p_iter_init_append(embed, &it);
        appendRef(&it, g_name, 0);
        p_send(conn, embed, nullptr);
        p_flush(conn);
        p_msg_unref(embed);
    }
    return true;
}

void sendPropertyGet(DBusConnection *conn, DBusMessage *msg, long long id, const std::string &iface, const std::string &prop)
{
    DBusMessage *reply = p_new_method_return(msg);
    DBusMessageIter out;
    p_iter_init_append(reply, &out);
    if (iface == "org.a11y.atspi.Accessible") {
        if (prop == "Name") {
            appendVariantStr(&out, nameOf(id).c_str());
        } else if (prop == "Description" || prop == "HelpText") {
            appendVariantStr(&out, hintOf(id).c_str());
        } else if (prop == "Parent") {
            appendVariantRef(&out, g_name, parentOf(id));
        } else if (prop == "ChildCount") {
            appendVariantI32(&out, (int)childrenOf(id).size());
        } else if (prop == "AccessibleId") {
            appendVariantStr(&out, automationIdOf(id).c_str());
        } else if (prop == "Locale") {
            appendVariantStr(&out, "");
        } else if (prop == "version") {
            appendVariantU32(&out, 1);
        } else {
            appendVariantStr(&out, "");
        }
    } else if (iface == "org.a11y.atspi.Action") {
        const A11yNode *n = id > 0 ? findNode(id) : nullptr;
        if (prop == "NActions") {
            appendVariantI32(&out, (n != nullptr && actionable(n->role)) ? 1 : 0);
        } else if (prop == "version") {
            appendVariantU32(&out, 1);
        } else {
            appendVariantI32(&out, 0);
        }
    } else if (iface == "org.a11y.atspi.Value") {
        const A11yNode *n = id > 0 ? findNode(id) : nullptr;
        if (prop == "CurrentValue") {
            appendVariantDouble(&out, n != nullptr ? std::strtod(n->value.c_str(), nullptr) : 0.0);
        } else if (prop == "MinimumValue") {
            appendVariantDouble(&out, n != nullptr ? n->rangeMin : 0.0);
        } else if (prop == "MaximumValue") {
            appendVariantDouble(&out, n != nullptr ? n->rangeMax : 0.0);
        } else if (prop == "MinimumIncrement") {
            appendVariantDouble(&out, 1.0);
        } else if (prop == "Text") {
            appendVariantStr(&out, n != nullptr ? n->value.c_str() : "");
        } else if (prop == "version") {
            appendVariantU32(&out, 1);
        } else {
            appendVariantDouble(&out, 0.0);
        }
    } else {
        appendVariantStr(&out, "");
    }
    sendReply(conn, reply);
}

void sendPropertyGetAll(DBusConnection *conn, DBusMessage *msg, long long id, const std::string &iface)
{
    DBusMessage *reply = p_new_method_return(msg);
    DBusMessageIter out;
    p_iter_init_append(reply, &out);
    DBusMessageIter dict;
    p_iter_open_container(&out, 'a', "{sv}", &dict);
    auto entry = [&dict](const char *key, auto &&emit) {
        DBusMessageIter e;
        p_iter_open_container(&dict, 'e', nullptr, &e);
        appendStr(&e, key);
        emit(&e);
        p_iter_close_container(&dict, &e);
    };
    if (iface == "org.a11y.atspi.Accessible") {
        const std::string name = nameOf(id);
        const std::string hint = hintOf(id);
        const std::string aid = automationIdOf(id);
        const long long parent = parentOf(id);
        const int count = (int)childrenOf(id).size();
        entry("Name", [&name](DBusMessageIter *e) { appendVariantStr(e, name.c_str()); });
        entry("Description", [&hint](DBusMessageIter *e) { appendVariantStr(e, hint.c_str()); });
        entry("HelpText", [&hint](DBusMessageIter *e) { appendVariantStr(e, hint.c_str()); });
        entry("AccessibleId", [&aid](DBusMessageIter *e) { appendVariantStr(e, aid.c_str()); });
        entry("Locale", [](DBusMessageIter *e) { appendVariantStr(e, ""); });
        entry("ChildCount", [count](DBusMessageIter *e) { appendVariantI32(e, count); });
        entry("Parent", [parent](DBusMessageIter *e) { appendVariantRef(e, g_name, parent); });
        entry("version", [](DBusMessageIter *e) { appendVariantU32(e, 1); });
    } else if (iface == "org.a11y.atspi.Action") {
        const A11yNode *n = id > 0 ? findNode(id) : nullptr;
        const int actions = (n != nullptr && actionable(n->role)) ? 1 : 0;
        entry("NActions", [actions](DBusMessageIter *e) { appendVariantI32(e, actions); });
        entry("version", [](DBusMessageIter *e) { appendVariantU32(e, 1); });
    } else if (iface == "org.a11y.atspi.Value") {
        const A11yNode *n = id > 0 ? findNode(id) : nullptr;
        const double cur = n != nullptr ? std::strtod(n->value.c_str(), nullptr) : 0.0;
        const double lo = n != nullptr ? n->rangeMin : 0.0;
        const double hi = n != nullptr ? n->rangeMax : 0.0;
        const std::string text = n != nullptr ? n->value : "";
        entry("CurrentValue", [cur](DBusMessageIter *e) { appendVariantDouble(e, cur); });
        entry("MinimumValue", [lo](DBusMessageIter *e) { appendVariantDouble(e, lo); });
        entry("MaximumValue", [hi](DBusMessageIter *e) { appendVariantDouble(e, hi); });
        entry("MinimumIncrement", [](DBusMessageIter *e) { appendVariantDouble(e, 1.0); });
        entry("Text", [&text](DBusMessageIter *e) { appendVariantStr(e, text.c_str()); });
        entry("version", [](DBusMessageIter *e) { appendVariantU32(e, 1); });
    }
    p_iter_close_container(&out, &dict);
    sendReply(conn, reply);
}

void sendAccessibleReply(DBusConnection *conn, DBusMessage *msg, long long id, const std::string &member)
{
    if (member == "GetChildAtIndex") {
        DBusMessageIter it;
        int idx = -1;
        if (p_iter_init(msg, &it)) {
            readI32(&it, idx);
        }
        const std::vector<long long> kids = childrenOf(id);
        DBusMessage *reply = p_new_method_return(msg);
        DBusMessageIter out;
        p_iter_init_append(reply, &out);
        if (idx >= 0 && idx < (int)kids.size()) {
            appendRef(&out, g_name, kids[idx]);
        } else {
            appendNullRef(&out);
        }
        sendReply(conn, reply);
        return;
    }
    if (member == "GetChildren") {
        DBusMessage *reply = p_new_method_return(msg);
        DBusMessageIter out;
        p_iter_init_append(reply, &out);
        DBusMessageIter arr;
        p_iter_open_container(&out, 'a', "(so)", &arr);
        for (const long long kid : childrenOf(id)) {
            appendRef(&arr, g_name, kid);
        }
        p_iter_close_container(&out, &arr);
        sendReply(conn, reply);
        return;
    }
    if (member == "GetRole") {
        DBusMessage *reply = p_new_method_return(msg);
        DBusMessageIter out;
        p_iter_init_append(reply, &out);
        appendU32(&out, (unsigned)roleOf(id));
        sendReply(conn, reply);
        return;
    }
    if (member == "GetRoleName" || member == "GetLocalizedRoleName") {
        DBusMessage *reply = p_new_method_return(msg);
        DBusMessageIter out;
        p_iter_init_append(reply, &out);
        appendStr(&out, atspiRoleName(roleOf(id)));
        sendReply(conn, reply);
        return;
    }
    if (member == "GetState") {
        const A11yNode *n = id > 0 ? findNode(id) : nullptr;
        DBusMessage *reply = p_new_method_return(msg);
        DBusMessageIter out;
        p_iter_init_append(reply, &out);
        DBusMessageIter arr;
        p_iter_open_container(&out, 'a', "u", &arr);
        appendU32(&arr, stateBits(n));
        appendU32(&arr, 0);
        p_iter_close_container(&out, &arr);
        sendReply(conn, reply);
        return;
    }
    if (member == "GetAttributes") {
        DBusMessage *reply = p_new_method_return(msg);
        DBusMessageIter out;
        p_iter_init_append(reply, &out);
        DBusMessageIter arr;
        p_iter_open_container(&out, 'a', "{ss}", &arr);
        p_iter_close_container(&out, &arr);
        sendReply(conn, reply);
        return;
    }
    if (member == "GetApplication") {
        DBusMessage *reply = p_new_method_return(msg);
        DBusMessageIter out;
        p_iter_init_append(reply, &out);
        appendRef(&out, g_name, 0);
        sendReply(conn, reply);
        return;
    }
    if (member == "GetInterfaces") {
        DBusMessage *reply = p_new_method_return(msg);
        DBusMessageIter out;
        p_iter_init_append(reply, &out);
        DBusMessageIter arr;
        p_iter_open_container(&out, 'a', "s", &arr);
        appendStr(&arr, "org.a11y.atspi.Accessible");
        appendStr(&arr, "org.a11y.atspi.Component");
        const A11yNode *n = id > 0 ? findNode(id) : nullptr;
        if (n != nullptr && actionable(n->role)) {
            appendStr(&arr, "org.a11y.atspi.Action");
        }
        if (n != nullptr && (n->role == "textfield" || n->role == "slider" || n->role == "progress")) {
            appendStr(&arr, "org.a11y.atspi.Value");
        }
        p_iter_close_container(&out, &arr);
        sendReply(conn, reply);
        return;
    }
    if (member == "GetIndexInParent") {
        DBusMessage *reply = p_new_method_return(msg);
        DBusMessageIter out;
        p_iter_init_append(reply, &out);
        appendI32(&out, indexInParent(id));
        sendReply(conn, reply);
        return;
    }
    if (member == "GetRelationSet") {
        DBusMessage *reply = p_new_method_return(msg);
        DBusMessageIter out;
        p_iter_init_append(reply, &out);
        DBusMessageIter arr;
        p_iter_open_container(&out, 'a', "(ua(so))", &arr);
        p_iter_close_container(&out, &arr);
        sendReply(conn, reply);
        return;
    }
    DBusMessage *err = p_new_error(msg, "org.freedesktop.DBus.Error.UnknownMethod", "unknown method");
    sendReply(conn, err);
}

void sendComponentReply(DBusConnection *conn, DBusMessage *msg, long long id, const std::string &member)
{
    if (member == "GetExtents") {
        DBusMessageIter it;
        unsigned coord = 0;
        if (p_iter_init(msg, &it)) {
            readU32(&it, coord);
        }
        int ext[4];
        extentsOf(id, (int)coord, ext);
        DBusMessage *reply = p_new_method_return(msg);
        DBusMessageIter out;
        p_iter_init_append(reply, &out);
        // ★ 出参是单个 `(iiii)` 结构体（Component.xml），平铺四个 i 会被客户端判签名错。
        DBusMessageIter st;
        p_iter_open_container(&out, 'r', nullptr, &st);
        appendI32(&st, ext[0]);
        appendI32(&st, ext[1]);
        appendI32(&st, ext[2]);
        appendI32(&st, ext[3]);
        p_iter_close_container(&out, &st);
        sendReply(conn, reply);
        return;
    }
    if (member == "GetPosition") {
        DBusMessageIter it;
        unsigned coord = 0;
        if (p_iter_init(msg, &it)) {
            readU32(&it, coord);
        }
        int ext[4];
        extentsOf(id, (int)coord, ext);
        DBusMessage *reply = p_new_method_return(msg);
        DBusMessageIter out;
        p_iter_init_append(reply, &out);
        appendI32(&out, ext[0]);
        appendI32(&out, ext[1]);
        sendReply(conn, reply);
        return;
    }
    if (member == "GetSize") {
        int ext[4];
        extentsOf(id, 1, ext);
        DBusMessage *reply = p_new_method_return(msg);
        DBusMessageIter out;
        p_iter_init_append(reply, &out);
        appendI32(&out, ext[2]);
        appendI32(&out, ext[3]);
        sendReply(conn, reply);
        return;
    }
    if (member == "Contains") {
        DBusMessageIter it;
        int x = 0, y = 0;
        if (p_iter_init(msg, &it)) {
            readI32(&it, x);
            if (p_iter_next(&it)) {
                readI32(&it, y);
            }
        }
        int ext[4];
        extentsOf(id, 0, ext);
        const bool hit = x >= ext[0] && y >= ext[1] && x < ext[0] + ext[2] && y < ext[1] + ext[3];
        DBusMessage *reply = p_new_method_return(msg);
        DBusMessageIter out;
        p_iter_init_append(reply, &out);
        appendBool(&out, hit);
        sendReply(conn, reply);
        return;
    }
    if (member == "GetAccessibleAtPoint") {
        DBusMessageIter it;
        int x = 0, y = 0;
        unsigned coord = 0;
        if (p_iter_init(msg, &it)) {
            readI32(&it, x);
            if (p_iter_next(&it)) {
                readI32(&it, y);
            }
            if (p_iter_next(&it)) {
                readU32(&it, coord);
            }
        }
        long long hit = -1;
        const int win = id < 0 ? (int)(-id) : 0;
        if (win > 0) {
            for (const auto &kv : g_nodes) {
                if (kv.second.winHwnd != win) {
                    continue;
                }
                int ext[4];
                extentsOf(kv.first, (int)coord, ext);
                if (x >= ext[0] && y >= ext[1] && x < ext[0] + ext[2] && y < ext[1] + ext[3]) {
                    if (kv.first > hit) {
                        hit = kv.first;
                    }
                }
            }
        }
        DBusMessage *reply = p_new_method_return(msg);
        DBusMessageIter out;
        p_iter_init_append(reply, &out);
        if (hit > 0) {
            appendRef(&out, g_name, hit);
        } else {
            appendNullRef(&out);
        }
        sendReply(conn, reply);
        return;
    }
    if (member == "GrabFocus") {
        DBusMessage *reply = p_new_method_return(msg);
        DBusMessageIter out;
        p_iter_init_append(reply, &out);
        appendBool(&out, false);
        sendReply(conn, reply);
        return;
    }
    if (member == "GetLayer") {
        DBusMessage *reply = p_new_method_return(msg);
        DBusMessageIter out;
        p_iter_init_append(reply, &out);
        appendU32(&out, 0);
        sendReply(conn, reply);
        return;
    }
    if (member == "GetMDIZOrder") {
        DBusMessage *reply = p_new_method_return(msg);
        DBusMessageIter out;
        p_iter_init_append(reply, &out);
        appendI16(&out, 0);
        sendReply(conn, reply);
        return;
    }
    if (member == "GetAlpha") {
        DBusMessage *reply = p_new_method_return(msg);
        DBusMessageIter out;
        p_iter_init_append(reply, &out);
        appendDouble(&out, 1.0);
        sendReply(conn, reply);
        return;
    }
    DBusMessage *err = p_new_error(msg, "org.freedesktop.DBus.Error.UnknownMethod", "unknown method");
    sendReply(conn, err);
}

void sendActionReply(DBusConnection *conn, DBusMessage *msg, long long id, const std::string &member)
{
    const A11yNode *n = id > 0 ? findNode(id) : nullptr;
    const bool can = n != nullptr && actionable(n->role);
    if (member == "GetActions") {
        DBusMessage *reply = p_new_method_return(msg);
        DBusMessageIter out;
        p_iter_init_append(reply, &out);
        DBusMessageIter arr;
        p_iter_open_container(&out, 'a', "(sss)", &arr);
        if (can) {
            DBusMessageIter st;
            p_iter_open_container(&arr, 'r', nullptr, &st);
            appendStr(&st, "click");
            appendStr(&st, "");
            appendStr(&st, "");
            p_iter_close_container(&arr, &st);
        }
        p_iter_close_container(&out, &arr);
        sendReply(conn, reply);
        return;
    }
    if (member == "DoAction") {
        DBusMessageIter it;
        int idx = 0;
        if (p_iter_init(msg, &it)) {
            readI32(&it, idx);
        }
        const bool ok = can && idx == 0;
        if (ok) {
            queueEvent("a11y-invoke", id, "");
        }
        DBusMessage *reply = p_new_method_return(msg);
        DBusMessageIter out;
        p_iter_init_append(reply, &out);
        appendBool(&out, ok);
        sendReply(conn, reply);
        return;
    }
    if (member == "GetName" || member == "GetLocalizedName" || member == "GetDescription"
        || member == "GetLocalizedDescription" || member == "GetKeyBinding") {
        DBusMessage *reply = p_new_method_return(msg);
        DBusMessageIter out;
        p_iter_init_append(reply, &out);
        appendStr(&out, member == "GetName" || member == "GetLocalizedName" ? (can ? "click" : "") : "");
        sendReply(conn, reply);
        return;
    }
    DBusMessage *err = p_new_error(msg, "org.freedesktop.DBus.Error.UnknownMethod", "unknown method");
    sendReply(conn, err);
}

int onMessage(DBusConnection *conn, DBusMessage *msg, void *data)
{
    const long long id = (long long)(intptr_t)data;
    const char *ifaceRaw = p_msg_iface(msg);
    const char *memberRaw = p_msg_member(msg);
    const std::string iface = ifaceRaw != nullptr ? ifaceRaw : "";
    const std::string member = memberRaw != nullptr ? memberRaw : "";

    if (iface == "org.freedesktop.DBus.Properties") {
        if (member == "Get") {
            DBusMessageIter it;
            std::string targetIface, prop;
            if (p_iter_init(msg, &it) && readStr(&it, targetIface) && p_iter_next(&it) && readStr(&it, prop)) {
                sendPropertyGet(conn, msg, id, targetIface, prop);
                return 0;
            }
        } else if (member == "GetAll") {
            DBusMessageIter it;
            std::string targetIface;
            if (p_iter_init(msg, &it) && readStr(&it, targetIface)) {
                sendPropertyGetAll(conn, msg, id, targetIface);
                return 0;
            }
        } else if (member == "Set") {
            DBusMessageIter it;
            std::string targetIface, prop;
            if (p_iter_init(msg, &it) && readStr(&it, targetIface) && p_iter_next(&it) && readStr(&it, prop)
                && p_iter_next(&it) && p_iter_arg_type(&it) == 'v') {
                if (targetIface == "org.a11y.atspi.Value" && prop == "CurrentValue") {
                    DBusMessageIter inner;
                    p_iter_recurse(&it, &inner);
                    char buf[64];
                    if (p_iter_arg_type(&inner) == 'd') {
                        double d = 0.0;
                        p_iter_get_basic(&inner, &d);
                        std::snprintf(buf, sizeof(buf), "%.17g", d);
                        queueEvent("a11y-set-value", id, buf);
                    } else if (p_iter_arg_type(&inner) == 's') {
                        const char *s = nullptr;
                        p_iter_get_basic(&inner, &s);
                        queueEvent("a11y-set-value", id, s != nullptr ? s : "");
                    }
                }
                sendReply(conn, p_new_method_return(msg));
                return 0;
            }
        }
        DBusMessage *err = p_new_error(msg, "org.freedesktop.DBus.Error.UnknownMethod", "unknown property method");
        sendReply(conn, err);
        return 0;
    }
    if (iface == "org.a11y.atspi.Accessible") {
        sendAccessibleReply(conn, msg, id, member);
        return 0;
    }
    if (iface == "org.a11y.atspi.Component") {
        sendComponentReply(conn, msg, id, member);
        return 0;
    }
    if (iface == "org.a11y.atspi.Action") {
        sendActionReply(conn, msg, id, member);
        return 0;
    }
    DBusMessage *err = p_new_error(msg, "org.freedesktop.DBus.Error.UnknownMethod", "unknown interface");
    sendReply(conn, err);
    return 0;
}

}   // namespace

bool driftX11A11yAvailable()
{
    return ensureConnected();
}

int driftX11A11yFd()
{
    if (g_conn == nullptr) {
        return -1;
    }
    int fd = -1;
    if (!p_get_unix_fd(g_conn, &fd)) {
        return -1;
    }
    return fd;
}

void driftX11A11yDispatch()
{
    if (g_conn == nullptr) {
        return;
    }
    p_read_write_dispatch(g_conn, 0);
}

bool driftX11A11yPopEvent(php::Array &out)
{
    if (g_events.empty()) {
        return false;
    }
    const PendingA11y e = g_events.front();
    g_events.pop_front();
    out.set("type", php::String(e.type.c_str()));
    out.set("hwnd", php::Int(e.hwnd));
    out.set("id", php::Int((long long)e.id));
    if (e.type == "a11y-set-value") {
        out.set("value", php::String(e.value.c_str()));
    }
    return true;
}

bool driftX11A11yPush(int hwnd, php::Array nodes, double originX, double originY, double dpr)
{
    if (!ensureConnected()) {
        return false;
    }

    std::vector<A11yNode> src;
    const size_t n = nodes.count();
    src.reserve(n);
    for (size_t i = 0; i < n; i++) {
        php::Variant v = nodes.get((zend_ulong)i);
        if (!v.isArray()) {
            continue;
        }
        php::Array a = v;
        A11yNode nd;
        nd.id = (long long)a.get("id").toInt();
        nd.parent = (long long)a.get("parent").toInt();
        nd.winHwnd = hwnd;
        nd.role = std::string(a.get("role").toCString());
        nd.name = std::string(a.get("name").toCString());
        nd.value = std::string(a.get("value").toCString());
        nd.hint = std::string(a.get("hint").toCString());
        nd.automationId = std::string(a.get("automationId").toCString());
        nd.enabled = a.get("enabled").toBool();
        nd.focused = a.get("focused").toBool();
        nd.focusable = a.get("focusable").toBool();
        nd.selectState = (int)a.get("selectState").toInt();
        nd.expandState = (int)a.get("expandState").toInt();
        nd.level = (int)a.get("level").toInt();
        nd.x = a.get("x").toFloat();
        nd.y = a.get("y").toFloat();
        nd.w = a.get("w").toFloat();
        nd.h = a.get("h").toFloat();
        nd.rangeMin = a.get("rangeMin").toFloat();
        nd.rangeMax = a.get("rangeMax").toFloat();
        nd.originX = originX;
        nd.originY = originY;
        nd.dpr = dpr;
        src.push_back(nd);
    }

    const long long rootId = -(long long)hwnd;
    bool firstWindow = true;
    for (const int w : g_windows) {
        if (w == hwnd) {
            firstWindow = false;
            break;
        }
    }
    if (firstWindow) {
        g_windows.push_back(hwnd);
        p_register_path(g_conn, nodePath(rootId).c_str(), vtable(), (void *)(intptr_t)rootId);
        std::vector<long long> appKids = g_children[0];
        appKids.push_back(rootId);
        g_children[0] = appKids;
    }

    // 旧快照（仅该窗口）
    std::unordered_map<long long, A11yNode> old;
    for (const auto &kv : g_nodes) {
        if (kv.second.winHwnd == hwnd) {
            old[kv.first] = kv.second;
        }
    }
    for (const auto &kv : old) {
        g_children.erase(kv.first);
    }
    g_children.erase(rootId);

    std::unordered_map<long long, A11yNode> fresh;
    std::unordered_map<long long, std::vector<long long>> kids;
    std::vector<long long> topKids;
    for (size_t i = 0; i < src.size(); i++) {
        A11yNode nd = src[i];
        const int p = (int)src[i].parent;
        if (p >= 0 && p < (int)src.size()) {
            nd.parent = src[p].id;
        } else {
            nd.parent = rootId;
        }
        fresh[nd.id] = nd;
    }
    for (size_t i = 0; i < src.size(); i++) {
        const A11yNode &nd = fresh[src[i].id];
        if (nd.parent == rootId) {
            topKids.push_back(nd.id);
        } else {
            kids[nd.parent].push_back(nd.id);
        }
    }
    g_children[rootId] = topKids;
    for (auto &kv : kids) {
        g_children[kv.first] = kv.second;
    }

    bool structural = firstWindow || old.size() != fresh.size();
    if (!structural) {
        for (const auto &kv : fresh) {
            const auto it = old.find(kv.first);
            if (it == old.end() || it->second.parent != kv.second.parent) {
                structural = true;
                break;
            }
        }
    }

    for (const auto &kv : old) {
        if (fresh.find(kv.first) == fresh.end()) {
            p_unregister_path(g_conn, nodePath(kv.first).c_str());
            g_nodes.erase(kv.first);
        }
    }
    for (const auto &kv : fresh) {
        if (old.find(kv.first) == old.end()) {
            p_register_path(g_conn, nodePath(kv.first).c_str(), vtable(), (void *)(intptr_t)kv.first);
        }
        g_nodes[kv.first] = kv.second;
    }

    if (structural) {
        emitEvent(rootId, "ChildrenChanged", "add", 0, "");
    }
    for (const auto &kv : fresh) {
        const auto it = old.find(kv.first);
        if (it == old.end()) {
            continue;
        }
        const A11yNode &was = it->second;
        const A11yNode &now = kv.second;
        if (was.focused != now.focused) {
            emitEvent(now.id, "StateChanged", "focused", now.focused ? 1 : 0, "");
        }
        if (was.selectState != now.selectState) {
            emitEvent(now.id, "StateChanged", "selected", now.selectState == 2 ? 1 : 0, "");
        }
        if (was.expandState != now.expandState) {
            emitEvent(now.id, "StateChanged", "expanded", now.expandState == 2 ? 1 : 0, "");
        }
        if (was.enabled != now.enabled) {
            emitEvent(now.id, "StateChanged", "enabled", now.enabled ? 1 : 0, "");
        }
        if (was.name != now.name) {
            emitEvent(now.id, "PropertyChange", "accessible-name", 0, now.name.c_str());
        }
        if (was.value != now.value) {
            emitEvent(now.id, "PropertyChange", "accessible-value", 0, now.value.c_str());
        }
        if (was.x != now.x || was.y != now.y || was.w != now.w || was.h != now.h) {
            emitEvent(now.id, "BoundsChanged", "", 0, "");
        }
    }
    return true;
}

void driftX11A11yForgetWindow(int hwnd)
{
    if (g_conn == nullptr) {
        return;
    }
    std::vector<long long> ids;
    for (const auto &kv : g_nodes) {
        if (kv.second.winHwnd == hwnd) {
            ids.push_back(kv.first);
        }
    }
    for (const long long id : ids) {
        p_unregister_path(g_conn, nodePath(id).c_str());
        g_nodes.erase(id);
        g_children.erase(id);
    }
    const long long rootId = -(long long)hwnd;
    g_children.erase(rootId);
    p_unregister_path(g_conn, nodePath(rootId).c_str());
    std::vector<long long> appKids = g_children[0];
    for (auto it = appKids.begin(); it != appKids.end();) {
        if (*it == rootId) {
            it = appKids.erase(it);
        } else {
            ++it;
        }
    }
    g_children[0] = appKids;
    for (auto it = g_windows.begin(); it != g_windows.end();) {
        if (*it == hwnd) {
            it = g_windows.erase(it);
        } else {
            ++it;
        }
    }
    // 最后一个窗口关掉后释放私有连接：同样必须先 close 再 unref（否则 libdbus
    // 断言 abort）；重置 g_tried 让同进程后续再开窗还能重新连接。
    if (g_windows.empty()) {
        p_conn_close(g_conn);
        p_conn_unref(g_conn);
        g_conn = nullptr;
        g_tried = false;
        g_name.clear();
        g_nodes.clear();
        g_children.clear();
    }
}

bool driftX11A11yAnnounce(int hwnd, const std::string &message, bool assertive)
{
    if (message.empty() || g_conn == nullptr) {
        return false;
    }
    bool known = false;
    for (const int w : g_windows) {
        if (w == hwnd) {
            known = true;
            break;
        }
    }
    if (!known) {
        return false;
    }
    // AT-SPI2 `Announcement`（at-spi2-core ≥ 2.46）：detail 子类型空串、detail1 = AtspiLive
    // （1 = polite / 2 = assertive）、value 为播报文本；发在窗口根节点上。
    emitEvent(-(long long)hwnd, "Announcement", "", assertive ? 2 : 1, message.c_str());
    return true;
}
