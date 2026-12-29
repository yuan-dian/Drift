<?php
declare(strict_types=1);

/**
 * 解释器侧（dev 壳 / PHPUnit / tools）的 `std::writeBuffer()` / `std::readBuffer()` 兼容实现。
 *
 * ★ TypePHP 新 buffer API（语义见 TypePHP `docs/zh-cn/BUFFER.md`）：
 *   - `std::writeBuffer(int $capacity = 0): Std\WriteBuffer` 顺序写 / `seek()` 随机覆盖写；
 *   - `std::readBuffer(string $str): Std\ReadBuffer` 只读视图。
 * ★ dev 壳与测试跑在原生 ZendVM（PHP 8.5），没有这两个内置类/工厂；本文件在
 *   `tools/autoload.php` 里补上等价实现，让同一份业务源码两端都能跑。
 * ★ ZendVM 的 string 可变，故内部直接按字符串切片覆盖，与 AOT 侧语义一致。
 *   类声明在 `Drift\Dev\fakes` 命名空间以满足 PSR-4，再 `class_alias` 暴露
 *   `Std\WriteBuffer` / `Std\ReadBuffer` / `std`；若宿主已内置则整体跳过。
 */

namespace Drift\Dev\fakes;

if (!\class_exists('Std\\WriteBuffer', false)) {
    final class WriteBuffer
    {
        private string $data = '';
        private int $position = 0;
        private int $capacity = 0;

        public function __construct(int $capacity = 0)
        {
            if ($capacity < 0) {
                throw new \ValueError('WriteBuffer capacity must be non-negative');
            }
            $this->capacity = $capacity;
        }

        public function length(): int
        {
            return \strlen($this->data);
        }

        public function tell(): int
        {
            return $this->position;
        }

        public function capacity(): int
        {
            return \max($this->capacity, \strlen($this->data));
        }

        public function seek(int $offset, int $whence = \SEEK_SET): void
        {
            $base = match ($whence) {
                \SEEK_SET => 0,
                \SEEK_CUR => $this->position,
                \SEEK_END => \strlen($this->data),
                default => throw new \ValueError('WriteBuffer invalid seek whence'),
            };
            $target = $base + $offset;
            if ($target < 0) {
                throw new \ValueError('WriteBuffer position must be non-negative');
            }
            $this->position = $target;
        }

        public function rewind(): void
        {
            $this->position = 0;
        }

        public function toString(): string
        {
            return $this->data;
        }

        public function __toString(): string
        {
            return $this->data;
        }

        public function clear(): void
        {
            $this->data = '';
            $this->position = 0;
        }

        public function truncate(int $length): void
        {
            if ($length < 0 || $length > \strlen($this->data)) {
                throw new \ValueError('WriteBuffer truncate length out of range');
            }
            $this->data = \substr($this->data, 0, $length);
            if ($this->position > $length) {
                $this->position = $length;
            }
        }

        public function reserve(int $size): void
        {
            if ($size < 0) {
                throw new \ValueError('WriteBuffer reserve size must be non-negative');
            }
            $this->capacity = \max($this->capacity, $size);
        }

        public function writeByte(int $value): void
        {
            if ($value < 0 || $value > 255) {
                throw new \ValueError('WriteBuffer writeByte value out of range');
            }
            $this->writeBytes(\chr($value));
        }

        public function writeBytes(string $data): void
        {
            $length = \strlen($data);
            if ($length === 0) {
                return;
            }
            $pos = $this->position;
            $end = $pos + $length;
            if ($end > \strlen($this->data)) {
                $this->data = \str_pad($this->data, $end, "\x00");
            }
            // 小写入就地覆盖（随机写 O(1)/字节）；大块一次拼接。原实现每次
            // substr().data.substr() 都整段复制缓冲 ⇒ 逐像素填充退化成 O(缓冲 × 像素)。
            if ($length <= 64) {
                for ($i = 0; $i < $length; $i++) {
                    $this->data[$pos + $i] = $data[$i];
                }
            } else {
                $this->data = \substr_replace($this->data, $data, $pos, $length);
            }
            $this->position = $end;
        }

        public function fill(int $value, int $length): void
        {
            if ($length < 0) {
                throw new \ValueError('WriteBuffer fill length must be non-negative');
            }
            if ($value < 0 || $value > 255) {
                throw new \ValueError('WriteBuffer fill value out of range');
            }
            if ($length === 0) {
                return;
            }
            $this->writeBytes(\str_repeat(\chr($value), $length));
        }
    }
    \class_alias(WriteBuffer::class, 'Std\\WriteBuffer');
}

if (!\class_exists('Std\\ReadBuffer', false)) {
    final class ReadBuffer
    {
        private string $data;
        private int $position = 0;

        public function __construct(string $data)
        {
            $this->data = $data;
        }

        public function length(): int
        {
            return \strlen($this->data);
        }

        public function tell(): int
        {
            return $this->position;
        }

        public function remaining(): int
        {
            return \strlen($this->data) - $this->position;
        }

        public function eof(): bool
        {
            return $this->position >= \strlen($this->data);
        }

        public function seek(int $offset, int $whence = \SEEK_SET): void
        {
            $base = match ($whence) {
                \SEEK_SET => 0,
                \SEEK_CUR => $this->position,
                \SEEK_END => \strlen($this->data),
                default => throw new \ValueError('ReadBuffer invalid seek whence'),
            };
            $target = $base + $offset;
            if ($target < 0 || $target > \strlen($this->data)) {
                throw new \ValueError('ReadBuffer position out of range');
            }
            $this->position = $target;
        }

        public function rewind(): void
        {
            $this->position = 0;
        }

        public function readByte(): int
        {
            if ($this->position >= \strlen($this->data)) {
                throw new \UnderflowException('ReadBuffer underflow');
            }

            return \ord($this->data[$this->position++]);
        }

        public function readBytes(?int $length = null): string
        {
            $remaining = \strlen($this->data) - $this->position;
            if ($length === null) {
                $length = $remaining;
            }
            if ($length < 0) {
                throw new \ValueError('ReadBuffer read length must be non-negative');
            }
            if ($length > $remaining) {
                throw new \UnderflowException('ReadBuffer underflow');
            }
            $chunk = \substr($this->data, $this->position, $length);
            $this->position += $length;

            return $chunk;
        }

        public function slice(int $length): self
        {
            $remaining = \strlen($this->data) - $this->position;
            if ($length < 0) {
                throw new \ValueError('ReadBuffer slice length must be non-negative');
            }
            if ($length > $remaining) {
                throw new \UnderflowException('ReadBuffer underflow');
            }
            $view = new self(\substr($this->data, $this->position, $length));
            $this->position += $length;

            return $view;
        }

        public function toString(): string
        {
            return $this->data;
        }

        public function __toString(): string
        {
            return $this->data;
        }
    }
    \class_alias(ReadBuffer::class, 'Std\\ReadBuffer');
}

if (!\class_exists('std', false)) {
    final class std
    {
        public static function writeBuffer(int $capacity = 0): WriteBuffer
        {
            return new WriteBuffer($capacity);
        }

        public static function readBuffer(string $str): ReadBuffer
        {
            return new ReadBuffer($str);
        }
    }
    \class_alias(std::class, 'std');
}
