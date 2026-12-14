<?php
declare(strict_types=1);

namespace Drift\Rendering;

use Drift\Errors;

/**
 * 图像句柄（内存 RGBA；两个后端都支持 `drawImage`）。
 *
 * 只承载内存 RGBA，留出"图片从哪来"（SkImage / PNG 解码 / 图集）
 * 换实现不换调用点的位置。
 *
 * ★ 像素格式与两个后端的 `toRgba()` 一致：行优先 RGBA，每像素 4 字节 ——
 *   跨进程/跨后端传递图像时不需要再来一次 swizzle。
 * ★ **校验长度而不复制**：构造时断言 `strlen(rgba) === w*h*4`（不等长出
 *   的图片在绘制时会整行错位，是最难查的一类像素 bug），之后持有同一串。
 *
 * @api
 */
final class ImageHandle
{
    /**
     * 进程内自增身份：Skia 侧按它缓存 `SkImage`，同一 handle 每帧不再重传像素。
     *
     * ★ 只增不复用 ⇒ 旧条目不会被新图冒名命中；像素不可变，见构造器断言。
     * ★ 不叫 `id()` 之外的东西：`spl_object_id` 在 AOT 下语义不同，自增更可控。
     */
    private static int $nextId = 1;

    private readonly int $id;

    private function __construct(
        private readonly string $rgba,
        public readonly int $width,
        public readonly int $height,
    ) {
        $this->id = self::$nextId++;
        if ($width <= 0 || $height <= 0) {
            Errors::report(sprintf('ImageHandle：尺寸必须为正，收到 %d×%d', $width, $height));
        }
        if (strlen($rgba) !== $width * $height * 4) {
            Errors::report(sprintf(
                'ImageHandle：像素数不对，%d×%d 需要 %d 字节，收到 %d 字节',
                $width,
                $height,
                $width * $height * 4,
                strlen($rgba),
            ));
        }
    }

    public static function fromRgba(string $rgba, int $width, int $height): self
    {
        return new self($rgba, $width, $height);
    }

    public function rgba(): string
    {
        return $this->rgba;
    }

    /** 缓存身份（见 `$nextId` 注释） */
    public function id(): int
    {
        return $this->id;
    }

    public function isEmpty(): bool
    {
        return $this->rgba === '';
    }
}
