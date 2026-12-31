/**
 * X11 AT-SPI 语义桥：dlopen libdbus-1.so.3，缺库 / 无会话总线时静默关闭。
 * 数据由 `php_drift_x11_a11y_push()` 推进来；动作事件由 `driftX11A11yPopEvent()` 取。
 */
#pragma once

#include <phpx.h>

#include <string>

bool driftX11A11yPush(int hwnd, php::Array nodes, double originX, double originY, double dpr);
bool driftX11A11yAnnounce(int hwnd, const std::string &message, bool assertive);
bool driftX11A11yAvailable();
int driftX11A11yFd();
void driftX11A11yDispatch();
bool driftX11A11yPopEvent(php::Array &out);
void driftX11A11yForgetWindow(int hwnd);
