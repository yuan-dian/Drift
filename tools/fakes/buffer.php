<?php
declare(strict_types=1);

/**
 * 解释器侧（dev 壳 / PHPUnit / tools）的 `std::buffer()` 兼容实现。
 *
 * ★ TypePHP 0.12.0 起 string 不可变，AOT 代码通过 `std::buffer()` 取可变字节缓冲
 *   （编译器 `parseStdCall()` 直接落成 `php::buffer::create()`，运行期是全局 Zend 类
 *   `\buffer`，语义见 TypePHP `docs/zh-cn/BUFFER.md`）。
 * ★ dev 壳与测试跑在原生 ZendVM（PHP 8.5），没有这个内置类/工厂；本文件在
 *   `tools/autoload.php` 里补上等价实现，让同一份业务源码两端都能跑。
 * ★ ZendVM 的 string 可变，故内部直接逐字节原地写，与 AOT 侧 `php::buffer` 同 O(1)。
 *   类声明在 `Drift\Dev\fakes` 命名空间以满足 PSR-4，再 `class_alias` 暴露全局名。
 *   若宿主 PHP 已内置 `\buffer` / `\std::buffer()`，则整体跳过。
 */

namespace Drift\Dev\fakes;

if (!\class_exists('buffer', false)) {
    final class buffer implements \ArrayAccess
    {
        private string $data = '';

        public function __construct(string $str = '')
        {
            $this->data = $str;
        }

        public function offsetExists(mixed $offset): bool
        {
            return isset($this->data[$offset]);
        }

        public function offsetGet(mixed $offset): string
        {
            return $this->data[$offset];
        }

        public function offsetSet(mixed $offset, mixed $value): void
        {
            if ($offset === null) {
                $this->data .= $value;

                return;
            }
            $this->data[$offset] = $value;
        }

        public function offsetUnset(mixed $offset): void
        {
            throw new \Error('buffer offsets cannot be unset');
        }

        public function toString(): string
        {
            return $this->data;
        }

        public function __toString(): string
        {
            return $this->data;
        }

        public function length(): int
        {
            return \strlen($this->data);
        }

        public function capacity(): int
        {
            return \strlen($this->data);
        }

        public function reserve(int $size): void
        {
        }

        public function resize(int $size): void
        {
            $this->data = \str_pad($this->data, $size, "\x00");
        }

        public function clear(): void
        {
            $this->data = '';
        }

        public function append(string $data): void
        {
            $this->data .= $data;
        }

        public function write(int $offset, string $data, ?int $length = null): void
        {
            if ($offset < 0) {
                throw new \ValueError('buffer write offset must be non-negative');
            }
            $slice = $length === null ? $data : \substr($data, 0, $length);
            if ($slice === '') {
                return;
            }
            $end = $offset + \strlen($slice);
            if ($end > \strlen($this->data)) {
                $this->data = \str_pad($this->data, $end, "\x00");
            }
            $this->data = \substr($this->data, 0, $offset) . $slice . \substr($this->data, $end);
        }

        public function read(int $offset, int $length): string
        {
            if ($offset < 0 || $length < 0) {
                throw new \ValueError('buffer read offset and length must be non-negative');
            }
            return \substr($this->data, $offset, $length);
        }
    }
    \class_alias(buffer::class, 'buffer');
}

if (!\class_exists('std', false)) {
    final class std
    {
        public static function buffer(string $str = ''): buffer
        {
            return new buffer($str);
        }
    }
    \class_alias(std::class, 'std');
}
