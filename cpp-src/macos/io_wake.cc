/**
 * IO 线程池唤醒通道 —— macOS 自管道实现。见 io_wake.h 的拆分理由。
 */

#include "io_wake.h"

#include <CoreFoundation/CoreFoundation.h>
#include <fcntl.h>
#include <unistd.h>

namespace drift {
namespace macos {

namespace {

int g_pipe[2] = {-1, -1};

void setNonBlocking(int fd)
{
    int flags = ::fcntl(fd, F_GETFL, 0);
    if (flags >= 0) {
        ::fcntl(fd, F_SETFL, flags | O_NONBLOCK);
    }
}

}   // namespace

bool startIoPipe()
{
    if (g_pipe[0] >= 0) {
        return true;
    }

    int fds[2] = {-1, -1};
    if (::pipe(fds) != 0) {
        return false;
    }
    setNonBlocking(fds[0]);
    setNonBlocking(fds[1]);

    g_pipe[0] = fds[0];
    g_pipe[1] = fds[1];
    return true;
}

int ioWakeReadFd()
{
    return g_pipe[0];
}

void ioWakeNotify()
{
    if (g_pipe[1] < 0) {
        return;
    }
    const char one = 1;
    (void) ::write(g_pipe[1], &one, 1);

    // AppKit 的事件等待阻塞在 CFRunLoop 上；管道可读不会自己叫醒它。
    // CFRunLoopWakeUp 是线程安全的（Apple 文档明确允许从任意线程调用）。
    CFRunLoopWakeUp(CFRunLoopGetMain());
}

bool ioWakeDrain()
{
    char buf[256];
    bool any = false;
    while (g_pipe[0] >= 0 && ::read(g_pipe[0], buf, sizeof(buf)) > 0) {
        any = true;
    }
    return any;
}

void stopIoPipe()
{
    if (g_pipe[0] >= 0) {
        ::close(g_pipe[0]);
        g_pipe[0] = -1;
    }
    if (g_pipe[1] >= 0) {
        ::close(g_pipe[1]);
        g_pipe[1] = -1;
    }
}

}   // namespace macos
}   // namespace drift
