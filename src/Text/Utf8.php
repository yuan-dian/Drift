<?php
declare(strict_types=1);

namespace Drift\Text;

/**
 * UTF-8 工具。
 *
 * ★ 断行与光标按码位走，但对外偏移一律是字节偏移（源文本是字节串）：
 *   混用两套下标是"光标乱跳"的根源。
 * ★ 断行只做最小实现：拉丁按空白、CJK 按字边界 + 基本禁则；
 *   完整 UAX #14 与 bidi 需要 ICU 数据，不做。
 *
 * ★ **畸形字节一律给 `U+FFFD`，绝不伪造码位**（A106）。旧实现不校验续字节，
 *   截断的 `\xF0` 会解出 `U+0000`、`\xED\xA0\x80` 会解出代理区 `U+D800`、
 *   `\xF5\x80\x80\x80` 会解出 `U+140000` —— 全是"看起来合法"的假字，
 *   下游栅格化拿到它只会静默画错，且每次越界读取都吐一条 Warning。
 *
 * ★ 一条畸形序列**消耗"首字节 + 紧随的续字节"**。这条规则不只是错误处理口径，
 *   它同时定义了 `boundaryBefore()` / `boundaryAfter()` 的边界集合 —— 两边必须
 *   逐值等价，否则"光标落点"与"断行位置"会各算各的（`Utf8Test` 穷举钉住）。
 *
 * @api
 */
final class Utf8
{
    /** 替换字符：非法 / 截断序列的码位 */
    public const int REPLACEMENT = 0xFFFD;

    /**
     * 不能出现在行首的标点（行首禁则）。
     *
     * ★ 写成**键表**而不是 `list` + `in_array()`：这张表在断行的每对相邻字形上
     *   查一次，是文本栈最热的谓词；`isset()` 实测比 `in_array()` 快 1.8×（A106）。
     */
    private const array NO_LINE_START = [
        0x3001 => true, 0x3002 => true, 0xFF0C => true, 0xFF0E => true, 0xFF01 => true,
        0xFF1F => true, 0xFF1B => true, 0xFF1A => true, 0xFF09 => true, 0x3009 => true,
        0x300B => true, 0x300D => true, 0x300F => true, 0x3011 => true, 0x3015 => true,
        0x2019 => true, 0x201D => true, 0x2026 => true, 0x00B7 => true,
    ];

    /** 不能出现在行尾的标点（行尾禁则），同样是键表 */
    private const array NO_LINE_END = [
        0xFF08 => true, 0x3008 => true, 0x300A => true, 0x300C => true, 0x300E => true,
        0x3010 => true, 0x3014 => true, 0x2018 => true, 0x201C => true,
    ];

    private function __construct()
    {
    }

    /**
     * 解码成码位序列。
     *
     * @return list<array{0: int, 1: int, 2: int}> [码位, 字节偏移, 字节长度]
     */
    public static function decode(string $text): array
    {
        if ($text === '') {
            return [];
        }

        // ★ 合法 UTF-8（真实文本的 99.99%）走 mbstring 批量转换：CJK 实测快 5×、
        //   中英混排快 2×（A106）。畸形串必须落到手写路径 —— `mb_convert_encoding()`
        //   对坏字节填的是 `mb_substitute_character()`，那是个**进程级全局可变量**
        //   （默认 `'?'`，会画出一个真实的问号），等于把错误伪装成正常字符。
        if (\mb_check_encoding($text, 'UTF-8')) {
            return self::decodeValid($text);
        }

        return self::decodeMalformed($text);
    }

    /**
     * 合法 UTF-8 的解码：一次 bulk 转 UTF-32BE 拿全部码位，再按码位自身宽度推字节偏移。
     *
     * ★ 只在 `mb_check_encoding()` 为真时调用 —— 那时"码位宽度"就等于"字节长度"，
     *   所以不必逐字节回读原串，省掉每字符 1–2 次 `ord()`。
     */
    private static function decodeValid(string $text): array
    {
        $binary = \mb_convert_encoding($text, 'UTF-32BE', 'UTF-8');
        $codepoints = \unpack('N*', $binary);
        if ($codepoints === false) {
            // 转换失败不静默给空数组：退回逐字符解码，让调用方拿到真数据
            return self::decodeMalformed($text);
        }

        $out = [];
        $offset = 0;
        foreach ($codepoints as $codepoint) {
            // 这里的码位来自 `mb_check_encoding()` 放行的原串，必然合法；
            // 直接走无校验的宽度映射，别为不可能的非法输入重复付守卫成本。
            $size = self::widthOf($codepoint);
            $out[] = [$codepoint, $offset, $size];
            $offset += $size;
        }

        return $out;
    }

    /** 畸形串的解码：逐字符走 `decodeAt()`，每条畸形序列给一个 `U+FFFD` */
    private static function decodeMalformed(string $text): array
    {
        $out = [];
        $offset = 0;
        $length = \strlen($text);

        while ($offset < $length) {
            $char = self::decodeAt($text, $offset, $length);
            $out[] = [$char[0], $offset, $char[1]];
            $offset += $char[1];
        }

        return $out;
    }

    /**
     * 解码 `$offset` 起的一个字符 —— 畸形字节规则的**唯一实现**。
     *
     * `charSize()` / `boundaryBefore()` / `boundaryAfter()` 全从它派生，于是
     * "畸形序列占几个字节"只有一处口径。`decode()` 的合法路径不经过这里（走
     * mbstring 批量），但两条路径在合法输入上必须逐值等价，`Utf8Test` 穷举钉住。
     *
     * @param int $offset 必须落在 `[0, $length)`；越界由调用方先挡
     * @param int $length `strlen($text)` —— 由调用方传入，别在这里算：循环里
     *                    每字符调一次 `strlen()` 会让 CJK 文本的解码慢一倍（A106）
     *
     * @return array{0: int, 1: int} [码位, 字节长度]，长度恒 ≥ 1
     */
    private static function decodeAt(string $text, int $offset, int $length): array
    {
        $byte = \ord($text[$offset]);
        if ($byte < 0x80) {
            return [$byte, 1];
        }

        // 首字节声明的总长度；0 = 这个字节根本不能当首字节
        // ★ 下界写 `0xC2` 而不是 `0xC0`：`C0`/`C1` 只可能出现在 overlong 序列里。
        //   写成 `0xC0` 行为也不变（overlong 由下面 `$codepoint < $min` 拦住），
        //   但这里直接排除掉，读的人不必再推一遍。
        // ★ 不写成 `match (true)`：分支条件是方法调用的 match/switch 在 AOT 下有前科，
        //   这里的条件虽是纯比较，但同文件保持一种写法更省心。
        if ($byte >= 0xC2 && $byte <= 0xDF) {
            $declared = 2;
        } elseif ($byte >= 0xE0 && $byte <= 0xEF) {
            $declared = 3;
        } elseif ($byte >= 0xF0 && $byte <= 0xF4) {
            $declared = 4;
        } else {
            // 0x80–0xC1（续字节 / overlong 首字节）与 0xF5–0xFF（超范围首字节）
            $declared = 0;
        }

        // 非法首字节没有"声明长度"，就把紧随的续字节一并吃掉 —— 它们本来就是
        // 这段畸形序列的一部分，单独成字反而让光标能插进序列中间。
        // ★ 独立早退，不在下面的循环里拼 `$codepoint`：那条路的码位恒定被丢弃，
        //   白拼一遍纯属浪费（A106 复审）。
        if ($declared === 0) {
            $size = 1;
            while ($offset + $size < $length && (\ord($text[$offset + $size]) & 0xC0) === 0x80) {
                $size++;
            }

            return [self::REPLACEMENT, $size];
        }

        $size = 1;
        $codepoint = $byte & (0xFF >> ($declared + 1));

        // ★ 一次遍历同时数续字节**并**拼码位：拆成"先校验再计算"要读两遍同一批字节，
        //   实测让 `decode()` 慢一倍（A106）。
        while ($size < $declared && $offset + $size < $length) {
            $continuation = \ord($text[$offset + $size]);
            if (($continuation & 0xC0) !== 0x80) {
                break;
            }
            $codepoint = ($codepoint << 6) | ($continuation & 0x3F);
            $size++;
        }

        // 截断（续字节不够）⇒ 一个替换字符，消耗已读到的字节数。
        // ★ 这条与下面的 `$codepoint < $min` 有重叠：截断序列无论怎么拼都到不了
        //   声明长度的下限（4 字节只补 2 个续字节最多 0xFFF < 0x10000），所以删掉这里
        //   行为不变。留着是因为它写的是**主要意图**；别把它当死代码顺手删 ——
        //   一旦有人改了下限算法，下面那道网就漏了。
        if ($size < $declared) {
            return [self::REPLACEMENT, $size];
        }

        // 结构合法但码位非法（overlong / 代理区 / 超范围）⇒ 替换字符，
        // **消耗长度不变** —— 这三类的字节结构是完整的，改长度会撕开边界集合。
        // ★ 下限必须**显式列出**：三档是 0x80 / 0x800 / 0x10000，对应指数 7/11/16，
        //   不是等差数列 —— 不存在 `1 << (6 * (declared - 1))` 这种线性式（那会给
        //   0x40/0x1000/0x40000，把畸形串里夹的合法 U+0800–U+0FFF 与 emoji 全变成
        //   U+FFFD，A106 复审踩过）。`match` 不写 default：declared 取值范围变了要
        //   响亮失败，别静默兜一个看起来合理的数。
        $min = match ($declared) {
            2 => 0x80,
            3 => 0x800,
            4 => 0x10000,
        };
        if ($codepoint < $min || $codepoint > 0x10FFFF
            || ($codepoint >= 0xD800 && $codepoint <= 0xDFFF)) {
            return [self::REPLACEMENT, $size];
        }

        return [$codepoint, $size];
    }

    /**
     * `$offset` 起的字符占几个字节；越界给 0。
     *
     * 只要长度、不要内容时用这个，别 `strlen(Utf8::encode(...))` —— 那要多分配一个字符串。
     */
    public static function charSize(string $text, int $offset): int
    {
        $length = \strlen($text);
        if ($offset < 0 || $offset >= $length) {
            return 0;
        }

        $char = self::decodeAt($text, $offset, $length);

        return $char[1];
    }

    /**
     * 局部读一个字符：码位、起始字节、字节长度；越界给 null。
     *
     * ★ 供 `TextBoundary` 从插入符向两侧局部扫描，避免为了一个词解码整串。
     *   与 `boundaryBefore()` / `boundaryAfter()` 共用 `decodeAt()` 的畸形字节口径。
     *
     * @internal
     * @return array{0: int, 1: int, 2: int}|null [码位, 起始字节, 字节长度]
     */
    public static function charAt(string $text, int $offset): ?array
    {
        $length = \strlen($text);
        if ($offset < 0 || $offset >= $length) {
            return null;
        }

        $char = self::decodeAt($text, $offset, $length);

        return [$char[0], $offset, $char[1]];
    }

    /**
     * 最近的、不大于 `$offset` 的字符边界 —— `TextDraft::snap()` 的唯一实现。
     *
     * ★ **O(1)**：合法 UTF-8 最多回退 3 字节。旧实现走 `boundaries()`，即解码整串
     *   建边界数组再线性扫，而"离插入符最近的边界"只取决于插入符前后 4 个字节
     *   （A106 实测 32 KB 文本区一次退格 14.2 ms，单按键吃光整帧预算）。
     * ★ 只有畸形数据（4 个以上连续续字节）才会多回退几步，而那段本来就只算
     *   一个替换字符，所以退到段首就停。
     */
    public static function boundaryBefore(string $text, int $offset): int
    {
        $length = \strlen($text);
        if ($offset <= 0) {
            return 0;
        }
        if ($offset >= $length) {
            return $length;
        }

        // 回退到某个字符的首字节；`$offset` 自己就是首字节时一步不走
        $start = $offset;
        while ($start > 0 && (\ord($text[$start]) & 0xC0) === 0x80) {
            $start--;
        }

        if ($start === $offset) {
            return $offset;
        }

        // 那个字符正好结束在 `$offset` ⇒ `$offset` 是边界；否则边界是它的起点
        $end = $start + self::charSize($text, $start);

        return $end <= $offset ? $end : $start;
    }

    /**
     * 最小的、严格大于 `$offset` 的字符边界 —— `TextDraft::nextBoundary()` 的唯一实现。
     *
     * ★ `$offset` 落在字符内部时也不用先吸附回起点：续字节的 `charSize()` 走的是
     *   "非法首字节 ⇒ 吃掉紧随的续字节"那条规则，吃掉的正好是该字符的剩余部分，
     *   所以 `$offset + charSize($offset)` 恒等于该字符的终点（穷举钉住）。
     */
    public static function boundaryAfter(string $text, int $offset): int
    {
        $length = \strlen($text);
        if ($offset < 0) {
            $offset = 0;
        }
        if ($offset >= $length) {
            return $length;
        }

        $end = $offset + self::charSize($text, $offset);

        return $end > $length ? $length : $end;
    }

    /**
     * 码位 → UTF-8 字节串。
     *
     * @param int $codepoint 合法码位（`0`–`0x10FFFF`，不含代理区）
     *
     * @throws \InvalidArgumentException 码位非法时响亮失败 —— 静默编码会造出代理区 /
     *                                  超范围的假 UTF-8，绕一圈又踩回 `decodeAt()` 的畸形路径
     */
    public static function encode(int $codepoint): string
    {
        // ★ 与 `byteLength()` 的守卫**必须同步**：两处都内联，不抽公共函数 —— 后者
        //   在 `decodeValid()` 里每码位调一次，多一次静态调用就会吃掉 bulk 解码的收益。
        if ($codepoint < 0 || $codepoint > 0x10FFFF
            || ($codepoint >= 0xD800 && $codepoint <= 0xDFFF)) {
            throw new \InvalidArgumentException(\sprintf('非法码位 %d（0x%X）', $codepoint, $codepoint));
        }

        if ($codepoint < 0x80) {
            return \chr($codepoint);
        }
        if ($codepoint < 0x800) {
            return \chr(0xC0 | ($codepoint >> 6)) . \chr(0x80 | ($codepoint & 0x3F));
        }
        if ($codepoint < 0x10000) {
            return \chr(0xE0 | ($codepoint >> 12))
                . \chr(0x80 | (($codepoint >> 6) & 0x3F))
                . \chr(0x80 | ($codepoint & 0x3F));
        }

        return \chr(0xF0 | ($codepoint >> 18))
            . \chr(0x80 | (($codepoint >> 12) & 0x3F))
            . \chr(0x80 | (($codepoint >> 6) & 0x3F))
            . \chr(0x80 | ($codepoint & 0x3F));
    }

    /**
     * 码位编码成 UTF-8 后的字节数（1–4）—— 只要长度、不要字节串时用这个。
     *
     * @param int $codepoint 合法码位（`0`–`0x10FFFF`，不含代理区）
     *
     * @throws \InvalidArgumentException 同 `encode()`，两处守卫必须同步
     */
    public static function byteLength(int $codepoint): int
    {
        if ($codepoint < 0 || $codepoint > 0x10FFFF
            || ($codepoint >= 0xD800 && $codepoint <= 0xDFFF)) {
            throw new \InvalidArgumentException(\sprintf('非法码位 %d（0x%X）', $codepoint, $codepoint));
        }

        return self::widthOf($codepoint);
    }

    /** 无校验的宽度映射 —— 只给"已知合法"的内部调用方（bulk 解码）用 */
    private static function widthOf(int $codepoint): int
    {
        if ($codepoint < 0x80) {
            return 1;
        }
        if ($codepoint < 0x800) {
            return 2;
        }
        if ($codepoint < 0x10000) {
            return 3;
        }

        return 4;
    }

    /**
     * 码位数（不是字节数）。
     *
     * ★ 用 `mb_strlen` 而不是 `count(decode())`：后者为了得到一个整数要分配
     *   整个码位数组，实测慢 100× 以上（A106）。mbstring 已是分发包的硬依赖
     *   （`tools/drift-build.php` 往 exe 旁写 `extension=mbstring`），不新增依赖。
     *
     * ★ 但 `mb_strlen` 只在**合法** UTF-8 上与 `decode()` 同口径。结构性非法而长度
     *   完整的序列（代理区 `ED A0 80`、超范围 `F5 80 80 80`、连续孤立续字节）它按
     *   "逐字节各算一个字符"计，而 `decode()` 按 A106 的消耗规则只给一个 `U+FFFD` ——
     *   同一个串两处数出 3 与 1，`clampInput` 的可用额（这里）与切点（`decode()`）
     *   就各说各话。畸形串落到手写路径重新数，代价只在坏数据上付。
     */
    public static function length(string $text): int
    {
        if (\mb_check_encoding($text, 'UTF-8')) {
            return \mb_strlen($text, 'UTF-8');
        }

        return \count(self::decodeMalformed($text));
    }

    /**
     * 排版意义上的空白。
     *
     * ★ U+2028 / U+2029（行 / 段分隔符）在这里算空白，于是断行循环会把断点放在它们
     *   之后、`trimWhitespace()` 会把它们从行尾吃掉（跟 `\n` 一样的观感）。这是**软**
     *   换行语义：真正的"必须断"目前只认 `\n`，详见 `TextLayout::breakLines()`。
     */
    public static function isWhitespace(int $codepoint): bool
    {
        return $codepoint === 0x20 || $codepoint === 0x09 || $codepoint === 0x0A || $codepoint === 0x0D
            || $codepoint === 0x3000 || $codepoint === 0x2028 || $codepoint === 0x2029;
    }

    /**
     * CJK 相关码位（宽字符的主要来源）。
     *
     * ★ 补充平面一段写成 `0x20000–0x323AF` 而不是逐块列 B/C/D/E/F/H/I：这些块之间
     *   的未分配码位按 Unicode 东亚宽度惯例也是 W，且逐块表会随 Unicode 版本反复改。
     *   这段覆盖生僻人名用字 —— 漏掉它们会让回退步进和断行判断都算窄一半（A106 复审）。
     */
    public static function isCjk(int $codepoint): bool
    {
        return ($codepoint >= 0x2E80 && $codepoint <= 0x2FFF)      // 部首补充 / 康熙部首 / 表意描述
            || ($codepoint >= 0x3000 && $codepoint <= 0x30FF)      // CJK 标点 + 假名
            || ($codepoint >= 0x31C0 && $codepoint <= 0x31FF)      // CJK 笔画 + 片假名扩展
            || ($codepoint >= 0x3200 && $codepoint <= 0x33FF)      // 带括号 CJK + CJK 兼容
            || ($codepoint >= 0x3400 && $codepoint <= 0x4DBF)      // 扩展 A
            || ($codepoint >= 0x4E00 && $codepoint <= 0x9FFF)      // 基本区
            || ($codepoint >= 0xF900 && $codepoint <= 0xFAFF)      // 兼容表意
            || ($codepoint >= 0xFE30 && $codepoint <= 0xFE4F)      // CJK 兼容形式
            || ($codepoint >= 0x20000 && $codepoint <= 0x323AF);   // 扩展 B 及以后
    }

    /**
     * 码位 → 是否全角（`isWide()` 的记忆）。
     *
     * ★ 必须加：`isWide()` 要跨二十多段区间比较，而断行循环**每个字符问两次**
     *   （当前对 + 下一对）—— 实测断行判定占排版成本的三分之一。
     *   它是纯函数，记下来即可；A106 的区间表改了也不用清（同一次构建内码位不变）。
     * ★ 超限整体清空：纯性能缓存，清了只是回到慢。
     *
     * @var array<int, bool>
     */
    private static array $wide = [];

    private const int WIDE_CACHE_MAX = 8192;

    /**
     * 全角（占两个半角宽）的码位。
     *
     * ★ 判据是**东亚宽度属性 = Wide / Fullwidth**，不只是"是不是汉字" ——
     *   全角标点、假名、emoji 都是全角，漏掉它们会让回退步进算窄一半。
     */
    public static function isWide(int $codepoint): bool
    {
        $cached = self::$wide[$codepoint] ?? null;
        if ($cached !== null) {
            return $cached;
        }

        if (\count(self::$wide) >= self::WIDE_CACHE_MAX) {
            self::$wide = [];
        }

        return self::$wide[$codepoint] = self::computeWide($codepoint);
    }

    private static function computeWide(int $codepoint): bool
    {
        // 0x1100（谚文字母）是表里最小的 Wide 码位；拉丁 / ASCII 一次比较就出
        if ($codepoint < 0x1100) {
            return false;
        }

        // ★ 0x1F300–0x1FAFF 是**刻意的过近似**：那一段按 Unicode EAW 交错着 37 个
        //   窄区间，逐段抄表既贵又随版本变；落在里面的未分配码位被算宽，代价是
        //   回退步进偏大，不会撕开边界集合。真正需要精确 EAW 时按 A106 的失效条件
        //   整表重做，别在这里悄悄补半张表。
        return self::isCjk($codepoint)
            || ($codepoint >= 0x1100 && $codepoint <= 0x115F)      // 谚文字母
            || ($codepoint >= 0xAC00 && $codepoint <= 0xD7A3)      // 谚文音节
            || ($codepoint >= 0xFF00 && $codepoint <= 0xFF60)      // 全角形式
            || ($codepoint >= 0xFFE0 && $codepoint <= 0xFFE6)      // 全角符号
            || $codepoint === 0x1F004                              // 🀄 麻将
            || $codepoint === 0x1F0CF                              // 🃏 扑克
            || $codepoint === 0x1F18E                              // 🆎
            || ($codepoint >= 0x1F191 && $codepoint <= 0x1F19A)    // 平方 / 方角
            || ($codepoint >= 0x1F200 && $codepoint <= 0x1F202)
            || ($codepoint >= 0x1F210 && $codepoint <= 0x1F23B)
            || ($codepoint >= 0x1F240 && $codepoint <= 0x1F248)
            || ($codepoint >= 0x1F250 && $codepoint <= 0x1F251)
            || ($codepoint >= 0x1F260 && $codepoint <= 0x1F265)
            || ($codepoint >= 0x1F300 && $codepoint <= 0x1FAFF);   // emoji（过近似）
    }

    /**
     * `$before` 与 `$after` 之间能不能断行。
     *
     * 规则：任一侧是全角就可断（表意字间、拉丁与表意的边界）；两侧都窄（拉丁词
     * 内部）不可断，整词溢出也不劈开。禁则优先：行首不放闭标点、行尾不放开标点。
     */
    public static function canBreakBetween(int $before, int $after): bool
    {
        if (!self::allowsLineBoundary($before, $after)) {
            return false;
        }
        if (self::isWhitespace($before)) {
            return true;
        }

        return self::isWide($before) || self::isWide($after);
    }

    /**
     * 禁则层面：这两个码位之间能不能断行 —— **只看标点，不看宽窄**。
     *
     * ★ 供断行循环在"空白被 trim 掉之后"复核真正相邻的两个码位：`canBreakBetween()`
     *   只认传入的相邻一对，看不到空白后面的标点，而 `trimWhitespace()` 会把空白
     *   从行首 / 行尾吃掉，于是标点会被"穿透"到行首或行尾（A106 复审）。
     *   两张禁则表只此一处读者，`canBreakBetween()` 与补眼都走这里。
     */
    public static function allowsLineBoundary(int $before, int $after): bool
    {
        return !isset(self::NO_LINE_START[$after]) && !isset(self::NO_LINE_END[$before]);
    }
}
