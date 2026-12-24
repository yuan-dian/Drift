// 并发自检用的 phpx 最小替身：只声明 `drift_skia.cc` / `drift_text.cc` 用到的四个类型。
//
// 为什么不引真 `phpx.h`：真头会拖进整套 Zend 头与运行时（`String` 分配走 PHP 分配器），
// 而这份自检只直接调桥的导出函数、不经过 PHP 执行器。类型语义保持逐项等价：
// `Int` 64 位有符号、`Float` double、`Bool` 真值、`String` 字节串。
#pragma once

#include <cstddef>
#include <cstdint>
#include <string>

namespace php {

using Int = std::int64_t;
using Float = double;
using Bool = bool;

class String {
public:
    String() = default;
    String(const std::string &value) : value_(value) {}
    String(const char *value) : value_(value) {}
    String(const char *value, std::size_t length) : value_(value, length) {}

    const char *data() const { return value_.data(); }
    std::size_t length() const { return value_.size(); }
    const std::string &std() const { return value_; }

private:
    std::string value_;
};

}   // namespace php
