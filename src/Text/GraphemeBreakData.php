<?php
declare(strict_types=1);

namespace Drift\Text;

/**
 * UAX #29 字素簇边界数据 —— **生成物，不要手改**。
 *
 * 生成：`python tools/gen-grapheme-table.py`（读 UCD 16.0.0 的
 *   `auxiliary/GraphemeBreakProperty.txt` 与 `emoji/emoji-data.txt`）。
 * 判据：`tests/Unit/Text/GraphemeTest.php` 跑官方 `GraphemeBreakTest.txt`（同版）。
 *
 * ★ 编码是**扁平三元组** `[start, end, class, ...]`，升序、不重叠：二分只在一维上走，
 *   比嵌套数组少一层指针。查不到 ⇒ `OTHER`。
 * ★ **谚文音节块（U+AC00–U+D7A3）不在表里**：UCD 给了 798 条 LV/LVT 逐音节交替，
 *   而 `(cp-0xAC00)%28==0 ⇒ LV` 是规范可算的，由 {@see Grapheme::classOf()} 现算。
 *   生成时断言过那段只有 LV/LVT，且没有区间跨越它的边界。
 * ★ `PICT` 是**正交**属性（Extended_Pictographic），与上面的类各查各的表：
 *   它只被 GB11（`ExtPict Extend* ZWJ × ExtPict`）用到，混进类里会让每条规则都要多问一次。
 * ★ `INCB` 是另一条独立属性（Indic_Conjunct_Break），取值互斥，只被 GB9c 用：
 *   `Consonant [Extend Linker]* Linker [Extend Linker]* × Consonant`。
 *   它与 GCB 的 Extend **不是同一集合**（那条规则问的是 InCB），别互相顶替。
 *
 * @internal
 */
final class GraphemeBreakData
{
    /** UCD 版本；换版本时本文件与判据文件必须同一次换 */
    public const string VERSION = '16.0.0';

    /** 输入指纹，便于核对"这张表到底从哪来"（生成器不联网，指纹只作证据） */
    public const string SOURCE_SHA256 = 'c29360bd6f713281/f1365a5173eee18e/39d35161f2954497';

    public const int OTHER = 0;
    public const int CR = 1;
    public const int LF = 2;
    public const int CONTROL = 3;
    public const int EXTEND = 4;
    public const int ZWJ = 5;
    public const int REGIONAL = 6;
    public const int PREPEND = 7;
    public const int SPACING = 8;
    public const int L = 9;
    public const int V = 10;
    public const int T = 11;
    public const int LV = 12;
    public const int LVT = 13;

    /**
     * 扁平三元组 `[start, end, class]`，升序不重叠。
     *
     * @var list<int>
     */
    public const array RANGES = [
        0x0000, 0x0009, 3,   // Control
        0x000A, 0x000A, 2,   // LF
        0x000B, 0x000C, 3,   // Control
        0x000D, 0x000D, 1,   // CR
        0x000E, 0x001F, 3,   // Control
        0x007F, 0x009F, 3,   // Control
        0x00AD, 0x00AD, 3,   // Control
        0x0300, 0x036F, 4,   // Extend
        0x0483, 0x0489, 4,   // Extend
        0x0591, 0x05BD, 4,   // Extend
        0x05BF, 0x05BF, 4,   // Extend
        0x05C1, 0x05C2, 4,   // Extend
        0x05C4, 0x05C5, 4,   // Extend
        0x05C7, 0x05C7, 4,   // Extend
        0x0600, 0x0605, 7,   // Prepend
        0x0610, 0x061A, 4,   // Extend
        0x061C, 0x061C, 3,   // Control
        0x064B, 0x065F, 4,   // Extend
        0x0670, 0x0670, 4,   // Extend
        0x06D6, 0x06DC, 4,   // Extend
        0x06DD, 0x06DD, 7,   // Prepend
        0x06DF, 0x06E4, 4,   // Extend
        0x06E7, 0x06E8, 4,   // Extend
        0x06EA, 0x06ED, 4,   // Extend
        0x070F, 0x070F, 7,   // Prepend
        0x0711, 0x0711, 4,   // Extend
        0x0730, 0x074A, 4,   // Extend
        0x07A6, 0x07B0, 4,   // Extend
        0x07EB, 0x07F3, 4,   // Extend
        0x07FD, 0x07FD, 4,   // Extend
        0x0816, 0x0819, 4,   // Extend
        0x081B, 0x0823, 4,   // Extend
        0x0825, 0x0827, 4,   // Extend
        0x0829, 0x082D, 4,   // Extend
        0x0859, 0x085B, 4,   // Extend
        0x0890, 0x0891, 7,   // Prepend
        0x0897, 0x089F, 4,   // Extend
        0x08CA, 0x08E1, 4,   // Extend
        0x08E2, 0x08E2, 7,   // Prepend
        0x08E3, 0x0902, 4,   // Extend
        0x0903, 0x0903, 8,   // SpacingMark
        0x093A, 0x093A, 4,   // Extend
        0x093B, 0x093B, 8,   // SpacingMark
        0x093C, 0x093C, 4,   // Extend
        0x093E, 0x0940, 8,   // SpacingMark
        0x0941, 0x0948, 4,   // Extend
        0x0949, 0x094C, 8,   // SpacingMark
        0x094D, 0x094D, 4,   // Extend
        0x094E, 0x094F, 8,   // SpacingMark
        0x0951, 0x0957, 4,   // Extend
        0x0962, 0x0963, 4,   // Extend
        0x0981, 0x0981, 4,   // Extend
        0x0982, 0x0983, 8,   // SpacingMark
        0x09BC, 0x09BC, 4,   // Extend
        0x09BE, 0x09BE, 4,   // Extend
        0x09BF, 0x09C0, 8,   // SpacingMark
        0x09C1, 0x09C4, 4,   // Extend
        0x09C7, 0x09C8, 8,   // SpacingMark
        0x09CB, 0x09CC, 8,   // SpacingMark
        0x09CD, 0x09CD, 4,   // Extend
        0x09D7, 0x09D7, 4,   // Extend
        0x09E2, 0x09E3, 4,   // Extend
        0x09FE, 0x09FE, 4,   // Extend
        0x0A01, 0x0A02, 4,   // Extend
        0x0A03, 0x0A03, 8,   // SpacingMark
        0x0A3C, 0x0A3C, 4,   // Extend
        0x0A3E, 0x0A40, 8,   // SpacingMark
        0x0A41, 0x0A42, 4,   // Extend
        0x0A47, 0x0A48, 4,   // Extend
        0x0A4B, 0x0A4D, 4,   // Extend
        0x0A51, 0x0A51, 4,   // Extend
        0x0A70, 0x0A71, 4,   // Extend
        0x0A75, 0x0A75, 4,   // Extend
        0x0A81, 0x0A82, 4,   // Extend
        0x0A83, 0x0A83, 8,   // SpacingMark
        0x0ABC, 0x0ABC, 4,   // Extend
        0x0ABE, 0x0AC0, 8,   // SpacingMark
        0x0AC1, 0x0AC5, 4,   // Extend
        0x0AC7, 0x0AC8, 4,   // Extend
        0x0AC9, 0x0AC9, 8,   // SpacingMark
        0x0ACB, 0x0ACC, 8,   // SpacingMark
        0x0ACD, 0x0ACD, 4,   // Extend
        0x0AE2, 0x0AE3, 4,   // Extend
        0x0AFA, 0x0AFF, 4,   // Extend
        0x0B01, 0x0B01, 4,   // Extend
        0x0B02, 0x0B03, 8,   // SpacingMark
        0x0B3C, 0x0B3C, 4,   // Extend
        0x0B3E, 0x0B3F, 4,   // Extend
        0x0B40, 0x0B40, 8,   // SpacingMark
        0x0B41, 0x0B44, 4,   // Extend
        0x0B47, 0x0B48, 8,   // SpacingMark
        0x0B4B, 0x0B4C, 8,   // SpacingMark
        0x0B4D, 0x0B4D, 4,   // Extend
        0x0B55, 0x0B57, 4,   // Extend
        0x0B62, 0x0B63, 4,   // Extend
        0x0B82, 0x0B82, 4,   // Extend
        0x0BBE, 0x0BBE, 4,   // Extend
        0x0BBF, 0x0BBF, 8,   // SpacingMark
        0x0BC0, 0x0BC0, 4,   // Extend
        0x0BC1, 0x0BC2, 8,   // SpacingMark
        0x0BC6, 0x0BC8, 8,   // SpacingMark
        0x0BCA, 0x0BCC, 8,   // SpacingMark
        0x0BCD, 0x0BCD, 4,   // Extend
        0x0BD7, 0x0BD7, 4,   // Extend
        0x0C00, 0x0C00, 4,   // Extend
        0x0C01, 0x0C03, 8,   // SpacingMark
        0x0C04, 0x0C04, 4,   // Extend
        0x0C3C, 0x0C3C, 4,   // Extend
        0x0C3E, 0x0C40, 4,   // Extend
        0x0C41, 0x0C44, 8,   // SpacingMark
        0x0C46, 0x0C48, 4,   // Extend
        0x0C4A, 0x0C4D, 4,   // Extend
        0x0C55, 0x0C56, 4,   // Extend
        0x0C62, 0x0C63, 4,   // Extend
        0x0C81, 0x0C81, 4,   // Extend
        0x0C82, 0x0C83, 8,   // SpacingMark
        0x0CBC, 0x0CBC, 4,   // Extend
        0x0CBE, 0x0CBE, 8,   // SpacingMark
        0x0CBF, 0x0CC0, 4,   // Extend
        0x0CC1, 0x0CC1, 8,   // SpacingMark
        0x0CC2, 0x0CC2, 4,   // Extend
        0x0CC3, 0x0CC4, 8,   // SpacingMark
        0x0CC6, 0x0CC8, 4,   // Extend
        0x0CCA, 0x0CCD, 4,   // Extend
        0x0CD5, 0x0CD6, 4,   // Extend
        0x0CE2, 0x0CE3, 4,   // Extend
        0x0CF3, 0x0CF3, 8,   // SpacingMark
        0x0D00, 0x0D01, 4,   // Extend
        0x0D02, 0x0D03, 8,   // SpacingMark
        0x0D3B, 0x0D3C, 4,   // Extend
        0x0D3E, 0x0D3E, 4,   // Extend
        0x0D3F, 0x0D40, 8,   // SpacingMark
        0x0D41, 0x0D44, 4,   // Extend
        0x0D46, 0x0D48, 8,   // SpacingMark
        0x0D4A, 0x0D4C, 8,   // SpacingMark
        0x0D4D, 0x0D4D, 4,   // Extend
        0x0D4E, 0x0D4E, 7,   // Prepend
        0x0D57, 0x0D57, 4,   // Extend
        0x0D62, 0x0D63, 4,   // Extend
        0x0D81, 0x0D81, 4,   // Extend
        0x0D82, 0x0D83, 8,   // SpacingMark
        0x0DCA, 0x0DCA, 4,   // Extend
        0x0DCF, 0x0DCF, 4,   // Extend
        0x0DD0, 0x0DD1, 8,   // SpacingMark
        0x0DD2, 0x0DD4, 4,   // Extend
        0x0DD6, 0x0DD6, 4,   // Extend
        0x0DD8, 0x0DDE, 8,   // SpacingMark
        0x0DDF, 0x0DDF, 4,   // Extend
        0x0DF2, 0x0DF3, 8,   // SpacingMark
        0x0E31, 0x0E31, 4,   // Extend
        0x0E33, 0x0E33, 8,   // SpacingMark
        0x0E34, 0x0E3A, 4,   // Extend
        0x0E47, 0x0E4E, 4,   // Extend
        0x0EB1, 0x0EB1, 4,   // Extend
        0x0EB3, 0x0EB3, 8,   // SpacingMark
        0x0EB4, 0x0EBC, 4,   // Extend
        0x0EC8, 0x0ECE, 4,   // Extend
        0x0F18, 0x0F19, 4,   // Extend
        0x0F35, 0x0F35, 4,   // Extend
        0x0F37, 0x0F37, 4,   // Extend
        0x0F39, 0x0F39, 4,   // Extend
        0x0F3E, 0x0F3F, 8,   // SpacingMark
        0x0F71, 0x0F7E, 4,   // Extend
        0x0F7F, 0x0F7F, 8,   // SpacingMark
        0x0F80, 0x0F84, 4,   // Extend
        0x0F86, 0x0F87, 4,   // Extend
        0x0F8D, 0x0F97, 4,   // Extend
        0x0F99, 0x0FBC, 4,   // Extend
        0x0FC6, 0x0FC6, 4,   // Extend
        0x102D, 0x1030, 4,   // Extend
        0x1031, 0x1031, 8,   // SpacingMark
        0x1032, 0x1037, 4,   // Extend
        0x1039, 0x103A, 4,   // Extend
        0x103B, 0x103C, 8,   // SpacingMark
        0x103D, 0x103E, 4,   // Extend
        0x1056, 0x1057, 8,   // SpacingMark
        0x1058, 0x1059, 4,   // Extend
        0x105E, 0x1060, 4,   // Extend
        0x1071, 0x1074, 4,   // Extend
        0x1082, 0x1082, 4,   // Extend
        0x1084, 0x1084, 8,   // SpacingMark
        0x1085, 0x1086, 4,   // Extend
        0x108D, 0x108D, 4,   // Extend
        0x109D, 0x109D, 4,   // Extend
        0x1100, 0x115F, 9,   // L
        0x1160, 0x11A7, 10,   // V
        0x11A8, 0x11FF, 11,   // T
        0x135D, 0x135F, 4,   // Extend
        0x1712, 0x1715, 4,   // Extend
        0x1732, 0x1734, 4,   // Extend
        0x1752, 0x1753, 4,   // Extend
        0x1772, 0x1773, 4,   // Extend
        0x17B4, 0x17B5, 4,   // Extend
        0x17B6, 0x17B6, 8,   // SpacingMark
        0x17B7, 0x17BD, 4,   // Extend
        0x17BE, 0x17C5, 8,   // SpacingMark
        0x17C6, 0x17C6, 4,   // Extend
        0x17C7, 0x17C8, 8,   // SpacingMark
        0x17C9, 0x17D3, 4,   // Extend
        0x17DD, 0x17DD, 4,   // Extend
        0x180B, 0x180D, 4,   // Extend
        0x180E, 0x180E, 3,   // Control
        0x180F, 0x180F, 4,   // Extend
        0x1885, 0x1886, 4,   // Extend
        0x18A9, 0x18A9, 4,   // Extend
        0x1920, 0x1922, 4,   // Extend
        0x1923, 0x1926, 8,   // SpacingMark
        0x1927, 0x1928, 4,   // Extend
        0x1929, 0x192B, 8,   // SpacingMark
        0x1930, 0x1931, 8,   // SpacingMark
        0x1932, 0x1932, 4,   // Extend
        0x1933, 0x1938, 8,   // SpacingMark
        0x1939, 0x193B, 4,   // Extend
        0x1A17, 0x1A18, 4,   // Extend
        0x1A19, 0x1A1A, 8,   // SpacingMark
        0x1A1B, 0x1A1B, 4,   // Extend
        0x1A55, 0x1A55, 8,   // SpacingMark
        0x1A56, 0x1A56, 4,   // Extend
        0x1A57, 0x1A57, 8,   // SpacingMark
        0x1A58, 0x1A5E, 4,   // Extend
        0x1A60, 0x1A60, 4,   // Extend
        0x1A62, 0x1A62, 4,   // Extend
        0x1A65, 0x1A6C, 4,   // Extend
        0x1A6D, 0x1A72, 8,   // SpacingMark
        0x1A73, 0x1A7C, 4,   // Extend
        0x1A7F, 0x1A7F, 4,   // Extend
        0x1AB0, 0x1ACE, 4,   // Extend
        0x1B00, 0x1B03, 4,   // Extend
        0x1B04, 0x1B04, 8,   // SpacingMark
        0x1B34, 0x1B3D, 4,   // Extend
        0x1B3E, 0x1B41, 8,   // SpacingMark
        0x1B42, 0x1B44, 4,   // Extend
        0x1B6B, 0x1B73, 4,   // Extend
        0x1B80, 0x1B81, 4,   // Extend
        0x1B82, 0x1B82, 8,   // SpacingMark
        0x1BA1, 0x1BA1, 8,   // SpacingMark
        0x1BA2, 0x1BA5, 4,   // Extend
        0x1BA6, 0x1BA7, 8,   // SpacingMark
        0x1BA8, 0x1BAD, 4,   // Extend
        0x1BE6, 0x1BE6, 4,   // Extend
        0x1BE7, 0x1BE7, 8,   // SpacingMark
        0x1BE8, 0x1BE9, 4,   // Extend
        0x1BEA, 0x1BEC, 8,   // SpacingMark
        0x1BED, 0x1BED, 4,   // Extend
        0x1BEE, 0x1BEE, 8,   // SpacingMark
        0x1BEF, 0x1BF3, 4,   // Extend
        0x1C24, 0x1C2B, 8,   // SpacingMark
        0x1C2C, 0x1C33, 4,   // Extend
        0x1C34, 0x1C35, 8,   // SpacingMark
        0x1C36, 0x1C37, 4,   // Extend
        0x1CD0, 0x1CD2, 4,   // Extend
        0x1CD4, 0x1CE0, 4,   // Extend
        0x1CE1, 0x1CE1, 8,   // SpacingMark
        0x1CE2, 0x1CE8, 4,   // Extend
        0x1CED, 0x1CED, 4,   // Extend
        0x1CF4, 0x1CF4, 4,   // Extend
        0x1CF7, 0x1CF7, 8,   // SpacingMark
        0x1CF8, 0x1CF9, 4,   // Extend
        0x1DC0, 0x1DFF, 4,   // Extend
        0x200B, 0x200B, 3,   // Control
        0x200C, 0x200C, 4,   // Extend
        0x200D, 0x200D, 5,   // ZWJ
        0x200E, 0x200F, 3,   // Control
        0x2028, 0x202E, 3,   // Control
        0x2060, 0x206F, 3,   // Control
        0x20D0, 0x20F0, 4,   // Extend
        0x2CEF, 0x2CF1, 4,   // Extend
        0x2D7F, 0x2D7F, 4,   // Extend
        0x2DE0, 0x2DFF, 4,   // Extend
        0x302A, 0x302F, 4,   // Extend
        0x3099, 0x309A, 4,   // Extend
        0xA66F, 0xA672, 4,   // Extend
        0xA674, 0xA67D, 4,   // Extend
        0xA69E, 0xA69F, 4,   // Extend
        0xA6F0, 0xA6F1, 4,   // Extend
        0xA802, 0xA802, 4,   // Extend
        0xA806, 0xA806, 4,   // Extend
        0xA80B, 0xA80B, 4,   // Extend
        0xA823, 0xA824, 8,   // SpacingMark
        0xA825, 0xA826, 4,   // Extend
        0xA827, 0xA827, 8,   // SpacingMark
        0xA82C, 0xA82C, 4,   // Extend
        0xA880, 0xA881, 8,   // SpacingMark
        0xA8B4, 0xA8C3, 8,   // SpacingMark
        0xA8C4, 0xA8C5, 4,   // Extend
        0xA8E0, 0xA8F1, 4,   // Extend
        0xA8FF, 0xA8FF, 4,   // Extend
        0xA926, 0xA92D, 4,   // Extend
        0xA947, 0xA951, 4,   // Extend
        0xA952, 0xA952, 8,   // SpacingMark
        0xA953, 0xA953, 4,   // Extend
        0xA960, 0xA97C, 9,   // L
        0xA980, 0xA982, 4,   // Extend
        0xA983, 0xA983, 8,   // SpacingMark
        0xA9B3, 0xA9B3, 4,   // Extend
        0xA9B4, 0xA9B5, 8,   // SpacingMark
        0xA9B6, 0xA9B9, 4,   // Extend
        0xA9BA, 0xA9BB, 8,   // SpacingMark
        0xA9BC, 0xA9BD, 4,   // Extend
        0xA9BE, 0xA9BF, 8,   // SpacingMark
        0xA9C0, 0xA9C0, 4,   // Extend
        0xA9E5, 0xA9E5, 4,   // Extend
        0xAA29, 0xAA2E, 4,   // Extend
        0xAA2F, 0xAA30, 8,   // SpacingMark
        0xAA31, 0xAA32, 4,   // Extend
        0xAA33, 0xAA34, 8,   // SpacingMark
        0xAA35, 0xAA36, 4,   // Extend
        0xAA43, 0xAA43, 4,   // Extend
        0xAA4C, 0xAA4C, 4,   // Extend
        0xAA4D, 0xAA4D, 8,   // SpacingMark
        0xAA7C, 0xAA7C, 4,   // Extend
        0xAAB0, 0xAAB0, 4,   // Extend
        0xAAB2, 0xAAB4, 4,   // Extend
        0xAAB7, 0xAAB8, 4,   // Extend
        0xAABE, 0xAABF, 4,   // Extend
        0xAAC1, 0xAAC1, 4,   // Extend
        0xAAEB, 0xAAEB, 8,   // SpacingMark
        0xAAEC, 0xAAED, 4,   // Extend
        0xAAEE, 0xAAEF, 8,   // SpacingMark
        0xAAF5, 0xAAF5, 8,   // SpacingMark
        0xAAF6, 0xAAF6, 4,   // Extend
        0xABE3, 0xABE4, 8,   // SpacingMark
        0xABE5, 0xABE5, 4,   // Extend
        0xABE6, 0xABE7, 8,   // SpacingMark
        0xABE8, 0xABE8, 4,   // Extend
        0xABE9, 0xABEA, 8,   // SpacingMark
        0xABEC, 0xABEC, 8,   // SpacingMark
        0xABED, 0xABED, 4,   // Extend
        0xD7B0, 0xD7C6, 10,   // V
        0xD7CB, 0xD7FB, 11,   // T
        0xFB1E, 0xFB1E, 4,   // Extend
        0xFE00, 0xFE0F, 4,   // Extend
        0xFE20, 0xFE2F, 4,   // Extend
        0xFEFF, 0xFEFF, 3,   // Control
        0xFF9E, 0xFF9F, 4,   // Extend
        0xFFF0, 0xFFFB, 3,   // Control
        0x101FD, 0x101FD, 4,   // Extend
        0x102E0, 0x102E0, 4,   // Extend
        0x10376, 0x1037A, 4,   // Extend
        0x10A01, 0x10A03, 4,   // Extend
        0x10A05, 0x10A06, 4,   // Extend
        0x10A0C, 0x10A0F, 4,   // Extend
        0x10A38, 0x10A3A, 4,   // Extend
        0x10A3F, 0x10A3F, 4,   // Extend
        0x10AE5, 0x10AE6, 4,   // Extend
        0x10D24, 0x10D27, 4,   // Extend
        0x10D69, 0x10D6D, 4,   // Extend
        0x10EAB, 0x10EAC, 4,   // Extend
        0x10EFC, 0x10EFF, 4,   // Extend
        0x10F46, 0x10F50, 4,   // Extend
        0x10F82, 0x10F85, 4,   // Extend
        0x11000, 0x11000, 8,   // SpacingMark
        0x11001, 0x11001, 4,   // Extend
        0x11002, 0x11002, 8,   // SpacingMark
        0x11038, 0x11046, 4,   // Extend
        0x11070, 0x11070, 4,   // Extend
        0x11073, 0x11074, 4,   // Extend
        0x1107F, 0x11081, 4,   // Extend
        0x11082, 0x11082, 8,   // SpacingMark
        0x110B0, 0x110B2, 8,   // SpacingMark
        0x110B3, 0x110B6, 4,   // Extend
        0x110B7, 0x110B8, 8,   // SpacingMark
        0x110B9, 0x110BA, 4,   // Extend
        0x110BD, 0x110BD, 7,   // Prepend
        0x110C2, 0x110C2, 4,   // Extend
        0x110CD, 0x110CD, 7,   // Prepend
        0x11100, 0x11102, 4,   // Extend
        0x11127, 0x1112B, 4,   // Extend
        0x1112C, 0x1112C, 8,   // SpacingMark
        0x1112D, 0x11134, 4,   // Extend
        0x11145, 0x11146, 8,   // SpacingMark
        0x11173, 0x11173, 4,   // Extend
        0x11180, 0x11181, 4,   // Extend
        0x11182, 0x11182, 8,   // SpacingMark
        0x111B3, 0x111B5, 8,   // SpacingMark
        0x111B6, 0x111BE, 4,   // Extend
        0x111BF, 0x111BF, 8,   // SpacingMark
        0x111C0, 0x111C0, 4,   // Extend
        0x111C2, 0x111C3, 7,   // Prepend
        0x111C9, 0x111CC, 4,   // Extend
        0x111CE, 0x111CE, 8,   // SpacingMark
        0x111CF, 0x111CF, 4,   // Extend
        0x1122C, 0x1122E, 8,   // SpacingMark
        0x1122F, 0x11231, 4,   // Extend
        0x11232, 0x11233, 8,   // SpacingMark
        0x11234, 0x11237, 4,   // Extend
        0x1123E, 0x1123E, 4,   // Extend
        0x11241, 0x11241, 4,   // Extend
        0x112DF, 0x112DF, 4,   // Extend
        0x112E0, 0x112E2, 8,   // SpacingMark
        0x112E3, 0x112EA, 4,   // Extend
        0x11300, 0x11301, 4,   // Extend
        0x11302, 0x11303, 8,   // SpacingMark
        0x1133B, 0x1133C, 4,   // Extend
        0x1133E, 0x1133E, 4,   // Extend
        0x1133F, 0x1133F, 8,   // SpacingMark
        0x11340, 0x11340, 4,   // Extend
        0x11341, 0x11344, 8,   // SpacingMark
        0x11347, 0x11348, 8,   // SpacingMark
        0x1134B, 0x1134C, 8,   // SpacingMark
        0x1134D, 0x1134D, 4,   // Extend
        0x11357, 0x11357, 4,   // Extend
        0x11362, 0x11363, 8,   // SpacingMark
        0x11366, 0x1136C, 4,   // Extend
        0x11370, 0x11374, 4,   // Extend
        0x113B8, 0x113B8, 4,   // Extend
        0x113B9, 0x113BA, 8,   // SpacingMark
        0x113BB, 0x113C0, 4,   // Extend
        0x113C2, 0x113C2, 4,   // Extend
        0x113C5, 0x113C5, 4,   // Extend
        0x113C7, 0x113C9, 4,   // Extend
        0x113CA, 0x113CA, 8,   // SpacingMark
        0x113CC, 0x113CD, 8,   // SpacingMark
        0x113CE, 0x113D0, 4,   // Extend
        0x113D1, 0x113D1, 7,   // Prepend
        0x113D2, 0x113D2, 4,   // Extend
        0x113E1, 0x113E2, 4,   // Extend
        0x11435, 0x11437, 8,   // SpacingMark
        0x11438, 0x1143F, 4,   // Extend
        0x11440, 0x11441, 8,   // SpacingMark
        0x11442, 0x11444, 4,   // Extend
        0x11445, 0x11445, 8,   // SpacingMark
        0x11446, 0x11446, 4,   // Extend
        0x1145E, 0x1145E, 4,   // Extend
        0x114B0, 0x114B0, 4,   // Extend
        0x114B1, 0x114B2, 8,   // SpacingMark
        0x114B3, 0x114B8, 4,   // Extend
        0x114B9, 0x114B9, 8,   // SpacingMark
        0x114BA, 0x114BA, 4,   // Extend
        0x114BB, 0x114BC, 8,   // SpacingMark
        0x114BD, 0x114BD, 4,   // Extend
        0x114BE, 0x114BE, 8,   // SpacingMark
        0x114BF, 0x114C0, 4,   // Extend
        0x114C1, 0x114C1, 8,   // SpacingMark
        0x114C2, 0x114C3, 4,   // Extend
        0x115AF, 0x115AF, 4,   // Extend
        0x115B0, 0x115B1, 8,   // SpacingMark
        0x115B2, 0x115B5, 4,   // Extend
        0x115B8, 0x115BB, 8,   // SpacingMark
        0x115BC, 0x115BD, 4,   // Extend
        0x115BE, 0x115BE, 8,   // SpacingMark
        0x115BF, 0x115C0, 4,   // Extend
        0x115DC, 0x115DD, 4,   // Extend
        0x11630, 0x11632, 8,   // SpacingMark
        0x11633, 0x1163A, 4,   // Extend
        0x1163B, 0x1163C, 8,   // SpacingMark
        0x1163D, 0x1163D, 4,   // Extend
        0x1163E, 0x1163E, 8,   // SpacingMark
        0x1163F, 0x11640, 4,   // Extend
        0x116AB, 0x116AB, 4,   // Extend
        0x116AC, 0x116AC, 8,   // SpacingMark
        0x116AD, 0x116AD, 4,   // Extend
        0x116AE, 0x116AF, 8,   // SpacingMark
        0x116B0, 0x116B7, 4,   // Extend
        0x1171D, 0x1171D, 4,   // Extend
        0x1171E, 0x1171E, 8,   // SpacingMark
        0x1171F, 0x1171F, 4,   // Extend
        0x11722, 0x11725, 4,   // Extend
        0x11726, 0x11726, 8,   // SpacingMark
        0x11727, 0x1172B, 4,   // Extend
        0x1182C, 0x1182E, 8,   // SpacingMark
        0x1182F, 0x11837, 4,   // Extend
        0x11838, 0x11838, 8,   // SpacingMark
        0x11839, 0x1183A, 4,   // Extend
        0x11930, 0x11930, 4,   // Extend
        0x11931, 0x11935, 8,   // SpacingMark
        0x11937, 0x11938, 8,   // SpacingMark
        0x1193B, 0x1193E, 4,   // Extend
        0x1193F, 0x1193F, 7,   // Prepend
        0x11940, 0x11940, 8,   // SpacingMark
        0x11941, 0x11941, 7,   // Prepend
        0x11942, 0x11942, 8,   // SpacingMark
        0x11943, 0x11943, 4,   // Extend
        0x119D1, 0x119D3, 8,   // SpacingMark
        0x119D4, 0x119D7, 4,   // Extend
        0x119DA, 0x119DB, 4,   // Extend
        0x119DC, 0x119DF, 8,   // SpacingMark
        0x119E0, 0x119E0, 4,   // Extend
        0x119E4, 0x119E4, 8,   // SpacingMark
        0x11A01, 0x11A0A, 4,   // Extend
        0x11A33, 0x11A38, 4,   // Extend
        0x11A39, 0x11A39, 8,   // SpacingMark
        0x11A3A, 0x11A3A, 7,   // Prepend
        0x11A3B, 0x11A3E, 4,   // Extend
        0x11A47, 0x11A47, 4,   // Extend
        0x11A51, 0x11A56, 4,   // Extend
        0x11A57, 0x11A58, 8,   // SpacingMark
        0x11A59, 0x11A5B, 4,   // Extend
        0x11A84, 0x11A89, 7,   // Prepend
        0x11A8A, 0x11A96, 4,   // Extend
        0x11A97, 0x11A97, 8,   // SpacingMark
        0x11A98, 0x11A99, 4,   // Extend
        0x11C2F, 0x11C2F, 8,   // SpacingMark
        0x11C30, 0x11C36, 4,   // Extend
        0x11C38, 0x11C3D, 4,   // Extend
        0x11C3E, 0x11C3E, 8,   // SpacingMark
        0x11C3F, 0x11C3F, 4,   // Extend
        0x11C92, 0x11CA7, 4,   // Extend
        0x11CA9, 0x11CA9, 8,   // SpacingMark
        0x11CAA, 0x11CB0, 4,   // Extend
        0x11CB1, 0x11CB1, 8,   // SpacingMark
        0x11CB2, 0x11CB3, 4,   // Extend
        0x11CB4, 0x11CB4, 8,   // SpacingMark
        0x11CB5, 0x11CB6, 4,   // Extend
        0x11D31, 0x11D36, 4,   // Extend
        0x11D3A, 0x11D3A, 4,   // Extend
        0x11D3C, 0x11D3D, 4,   // Extend
        0x11D3F, 0x11D45, 4,   // Extend
        0x11D46, 0x11D46, 7,   // Prepend
        0x11D47, 0x11D47, 4,   // Extend
        0x11D8A, 0x11D8E, 8,   // SpacingMark
        0x11D90, 0x11D91, 4,   // Extend
        0x11D93, 0x11D94, 8,   // SpacingMark
        0x11D95, 0x11D95, 4,   // Extend
        0x11D96, 0x11D96, 8,   // SpacingMark
        0x11D97, 0x11D97, 4,   // Extend
        0x11EF3, 0x11EF4, 4,   // Extend
        0x11EF5, 0x11EF6, 8,   // SpacingMark
        0x11F00, 0x11F01, 4,   // Extend
        0x11F02, 0x11F02, 7,   // Prepend
        0x11F03, 0x11F03, 8,   // SpacingMark
        0x11F34, 0x11F35, 8,   // SpacingMark
        0x11F36, 0x11F3A, 4,   // Extend
        0x11F3E, 0x11F3F, 8,   // SpacingMark
        0x11F40, 0x11F42, 4,   // Extend
        0x11F5A, 0x11F5A, 4,   // Extend
        0x13430, 0x1343F, 3,   // Control
        0x13440, 0x13440, 4,   // Extend
        0x13447, 0x13455, 4,   // Extend
        0x1611E, 0x16129, 4,   // Extend
        0x1612A, 0x1612C, 8,   // SpacingMark
        0x1612D, 0x1612F, 4,   // Extend
        0x16AF0, 0x16AF4, 4,   // Extend
        0x16B30, 0x16B36, 4,   // Extend
        0x16D63, 0x16D63, 10,   // V
        0x16D67, 0x16D6A, 10,   // V
        0x16F4F, 0x16F4F, 4,   // Extend
        0x16F51, 0x16F87, 8,   // SpacingMark
        0x16F8F, 0x16F92, 4,   // Extend
        0x16FE4, 0x16FE4, 4,   // Extend
        0x16FF0, 0x16FF1, 4,   // Extend
        0x1BC9D, 0x1BC9E, 4,   // Extend
        0x1BCA0, 0x1BCA3, 3,   // Control
        0x1CF00, 0x1CF2D, 4,   // Extend
        0x1CF30, 0x1CF46, 4,   // Extend
        0x1D165, 0x1D169, 4,   // Extend
        0x1D16D, 0x1D172, 4,   // Extend
        0x1D173, 0x1D17A, 3,   // Control
        0x1D17B, 0x1D182, 4,   // Extend
        0x1D185, 0x1D18B, 4,   // Extend
        0x1D1AA, 0x1D1AD, 4,   // Extend
        0x1D242, 0x1D244, 4,   // Extend
        0x1DA00, 0x1DA36, 4,   // Extend
        0x1DA3B, 0x1DA6C, 4,   // Extend
        0x1DA75, 0x1DA75, 4,   // Extend
        0x1DA84, 0x1DA84, 4,   // Extend
        0x1DA9B, 0x1DA9F, 4,   // Extend
        0x1DAA1, 0x1DAAF, 4,   // Extend
        0x1E000, 0x1E006, 4,   // Extend
        0x1E008, 0x1E018, 4,   // Extend
        0x1E01B, 0x1E021, 4,   // Extend
        0x1E023, 0x1E024, 4,   // Extend
        0x1E026, 0x1E02A, 4,   // Extend
        0x1E08F, 0x1E08F, 4,   // Extend
        0x1E130, 0x1E136, 4,   // Extend
        0x1E2AE, 0x1E2AE, 4,   // Extend
        0x1E2EC, 0x1E2EF, 4,   // Extend
        0x1E4EC, 0x1E4EF, 4,   // Extend
        0x1E5EE, 0x1E5EF, 4,   // Extend
        0x1E8D0, 0x1E8D6, 4,   // Extend
        0x1E944, 0x1E94A, 4,   // Extend
        0x1F1E6, 0x1F1FF, 6,   // Regional_Indicator
        0x1F3FB, 0x1F3FF, 4,   // Extend
        0xE0000, 0xE001F, 3,   // Control
        0xE0020, 0xE007F, 4,   // Extend
        0xE0080, 0xE00FF, 3,   // Control
        0xE0100, 0xE01EF, 4,   // Extend
        0xE01F0, 0xE0FFF, 3,   // Control
    ];

    /**
     * 扁平二元组 `[start, end]`：Extended_Pictographic。
     *
     * @var list<int>
     */
    public const array PICT = [
        0x00A9, 0x00A9,
        0x00AE, 0x00AE,
        0x203C, 0x203C,
        0x2049, 0x2049,
        0x2122, 0x2122,
        0x2139, 0x2139,
        0x2194, 0x2199,
        0x21A9, 0x21AA,
        0x231A, 0x231B,
        0x2328, 0x2328,
        0x2388, 0x2388,
        0x23CF, 0x23CF,
        0x23E9, 0x23F3,
        0x23F8, 0x23FA,
        0x24C2, 0x24C2,
        0x25AA, 0x25AB,
        0x25B6, 0x25B6,
        0x25C0, 0x25C0,
        0x25FB, 0x25FE,
        0x2600, 0x2605,
        0x2607, 0x2612,
        0x2614, 0x2685,
        0x2690, 0x2705,
        0x2708, 0x2712,
        0x2714, 0x2714,
        0x2716, 0x2716,
        0x271D, 0x271D,
        0x2721, 0x2721,
        0x2728, 0x2728,
        0x2733, 0x2734,
        0x2744, 0x2744,
        0x2747, 0x2747,
        0x274C, 0x274C,
        0x274E, 0x274E,
        0x2753, 0x2755,
        0x2757, 0x2757,
        0x2763, 0x2767,
        0x2795, 0x2797,
        0x27A1, 0x27A1,
        0x27B0, 0x27B0,
        0x27BF, 0x27BF,
        0x2934, 0x2935,
        0x2B05, 0x2B07,
        0x2B1B, 0x2B1C,
        0x2B50, 0x2B50,
        0x2B55, 0x2B55,
        0x3030, 0x3030,
        0x303D, 0x303D,
        0x3297, 0x3297,
        0x3299, 0x3299,
        0x1F000, 0x1F0FF,
        0x1F10D, 0x1F10F,
        0x1F12F, 0x1F12F,
        0x1F16C, 0x1F171,
        0x1F17E, 0x1F17F,
        0x1F18E, 0x1F18E,
        0x1F191, 0x1F19A,
        0x1F1AD, 0x1F1E5,
        0x1F201, 0x1F20F,
        0x1F21A, 0x1F21A,
        0x1F22F, 0x1F22F,
        0x1F232, 0x1F23A,
        0x1F23C, 0x1F23F,
        0x1F249, 0x1F3FA,
        0x1F400, 0x1F53D,
        0x1F546, 0x1F64F,
        0x1F680, 0x1F6FF,
        0x1F774, 0x1F77F,
        0x1F7D5, 0x1F7FF,
        0x1F80C, 0x1F80F,
        0x1F848, 0x1F84F,
        0x1F85A, 0x1F85F,
        0x1F888, 0x1F88F,
        0x1F8AE, 0x1F8FF,
        0x1F90C, 0x1F93A,
        0x1F93C, 0x1F945,
        0x1F947, 0x1FAFF,
        0x1FC00, 0x1FFFD,
    ];

    // Indic_Conjunct_Break（GB9c 专用；三值互斥，0 = 不参与）
    public const int INCB_LINKER = 1;
    public const int INCB_CONSONANT = 2;
    public const int INCB_EXTEND = 3;

    /**
     * 扁平三元组 `[start, end, incb]`，升序不重叠。
     *
     * @var list<int>
     */
    public const array INCB = [
        0x0300, 0x036F, 3,   // Extend
        0x0483, 0x0489, 3,   // Extend
        0x0591, 0x05BD, 3,   // Extend
        0x05BF, 0x05BF, 3,   // Extend
        0x05C1, 0x05C2, 3,   // Extend
        0x05C4, 0x05C5, 3,   // Extend
        0x05C7, 0x05C7, 3,   // Extend
        0x0610, 0x061A, 3,   // Extend
        0x064B, 0x065F, 3,   // Extend
        0x0670, 0x0670, 3,   // Extend
        0x06D6, 0x06DC, 3,   // Extend
        0x06DF, 0x06E4, 3,   // Extend
        0x06E7, 0x06E8, 3,   // Extend
        0x06EA, 0x06ED, 3,   // Extend
        0x0711, 0x0711, 3,   // Extend
        0x0730, 0x074A, 3,   // Extend
        0x07A6, 0x07B0, 3,   // Extend
        0x07EB, 0x07F3, 3,   // Extend
        0x07FD, 0x07FD, 3,   // Extend
        0x0816, 0x0819, 3,   // Extend
        0x081B, 0x0823, 3,   // Extend
        0x0825, 0x0827, 3,   // Extend
        0x0829, 0x082D, 3,   // Extend
        0x0859, 0x085B, 3,   // Extend
        0x0897, 0x089F, 3,   // Extend
        0x08CA, 0x08E1, 3,   // Extend
        0x08E3, 0x0902, 3,   // Extend
        0x0915, 0x0939, 2,   // Consonant
        0x093A, 0x093A, 3,   // Extend
        0x093C, 0x093C, 3,   // Extend
        0x0941, 0x0948, 3,   // Extend
        0x094D, 0x094D, 1,   // Linker
        0x0951, 0x0957, 3,   // Extend
        0x0958, 0x095F, 2,   // Consonant
        0x0962, 0x0963, 3,   // Extend
        0x0978, 0x097F, 2,   // Consonant
        0x0981, 0x0981, 3,   // Extend
        0x0995, 0x09A8, 2,   // Consonant
        0x09AA, 0x09B0, 2,   // Consonant
        0x09B2, 0x09B2, 2,   // Consonant
        0x09B6, 0x09B9, 2,   // Consonant
        0x09BC, 0x09BC, 3,   // Extend
        0x09BE, 0x09BE, 3,   // Extend
        0x09C1, 0x09C4, 3,   // Extend
        0x09CD, 0x09CD, 1,   // Linker
        0x09D7, 0x09D7, 3,   // Extend
        0x09DC, 0x09DD, 2,   // Consonant
        0x09DF, 0x09DF, 2,   // Consonant
        0x09E2, 0x09E3, 3,   // Extend
        0x09F0, 0x09F1, 2,   // Consonant
        0x09FE, 0x09FE, 3,   // Extend
        0x0A01, 0x0A02, 3,   // Extend
        0x0A3C, 0x0A3C, 3,   // Extend
        0x0A41, 0x0A42, 3,   // Extend
        0x0A47, 0x0A48, 3,   // Extend
        0x0A4B, 0x0A4D, 3,   // Extend
        0x0A51, 0x0A51, 3,   // Extend
        0x0A70, 0x0A71, 3,   // Extend
        0x0A75, 0x0A75, 3,   // Extend
        0x0A81, 0x0A82, 3,   // Extend
        0x0A95, 0x0AA8, 2,   // Consonant
        0x0AAA, 0x0AB0, 2,   // Consonant
        0x0AB2, 0x0AB3, 2,   // Consonant
        0x0AB5, 0x0AB9, 2,   // Consonant
        0x0ABC, 0x0ABC, 3,   // Extend
        0x0AC1, 0x0AC5, 3,   // Extend
        0x0AC7, 0x0AC8, 3,   // Extend
        0x0ACD, 0x0ACD, 1,   // Linker
        0x0AE2, 0x0AE3, 3,   // Extend
        0x0AF9, 0x0AF9, 2,   // Consonant
        0x0AFA, 0x0AFF, 3,   // Extend
        0x0B01, 0x0B01, 3,   // Extend
        0x0B15, 0x0B28, 2,   // Consonant
        0x0B2A, 0x0B30, 2,   // Consonant
        0x0B32, 0x0B33, 2,   // Consonant
        0x0B35, 0x0B39, 2,   // Consonant
        0x0B3C, 0x0B3C, 3,   // Extend
        0x0B3E, 0x0B3F, 3,   // Extend
        0x0B41, 0x0B44, 3,   // Extend
        0x0B4D, 0x0B4D, 1,   // Linker
        0x0B55, 0x0B57, 3,   // Extend
        0x0B5C, 0x0B5D, 2,   // Consonant
        0x0B5F, 0x0B5F, 2,   // Consonant
        0x0B62, 0x0B63, 3,   // Extend
        0x0B71, 0x0B71, 2,   // Consonant
        0x0B82, 0x0B82, 3,   // Extend
        0x0BBE, 0x0BBE, 3,   // Extend
        0x0BC0, 0x0BC0, 3,   // Extend
        0x0BCD, 0x0BCD, 3,   // Extend
        0x0BD7, 0x0BD7, 3,   // Extend
        0x0C00, 0x0C00, 3,   // Extend
        0x0C04, 0x0C04, 3,   // Extend
        0x0C15, 0x0C28, 2,   // Consonant
        0x0C2A, 0x0C39, 2,   // Consonant
        0x0C3C, 0x0C3C, 3,   // Extend
        0x0C3E, 0x0C40, 3,   // Extend
        0x0C46, 0x0C48, 3,   // Extend
        0x0C4A, 0x0C4C, 3,   // Extend
        0x0C4D, 0x0C4D, 1,   // Linker
        0x0C55, 0x0C56, 3,   // Extend
        0x0C58, 0x0C5A, 2,   // Consonant
        0x0C62, 0x0C63, 3,   // Extend
        0x0C81, 0x0C81, 3,   // Extend
        0x0CBC, 0x0CBC, 3,   // Extend
        0x0CBF, 0x0CC0, 3,   // Extend
        0x0CC2, 0x0CC2, 3,   // Extend
        0x0CC6, 0x0CC8, 3,   // Extend
        0x0CCA, 0x0CCD, 3,   // Extend
        0x0CD5, 0x0CD6, 3,   // Extend
        0x0CE2, 0x0CE3, 3,   // Extend
        0x0D00, 0x0D01, 3,   // Extend
        0x0D15, 0x0D3A, 2,   // Consonant
        0x0D3B, 0x0D3C, 3,   // Extend
        0x0D3E, 0x0D3E, 3,   // Extend
        0x0D41, 0x0D44, 3,   // Extend
        0x0D4D, 0x0D4D, 1,   // Linker
        0x0D57, 0x0D57, 3,   // Extend
        0x0D62, 0x0D63, 3,   // Extend
        0x0D81, 0x0D81, 3,   // Extend
        0x0DCA, 0x0DCA, 3,   // Extend
        0x0DCF, 0x0DCF, 3,   // Extend
        0x0DD2, 0x0DD4, 3,   // Extend
        0x0DD6, 0x0DD6, 3,   // Extend
        0x0DDF, 0x0DDF, 3,   // Extend
        0x0E31, 0x0E31, 3,   // Extend
        0x0E34, 0x0E3A, 3,   // Extend
        0x0E47, 0x0E4E, 3,   // Extend
        0x0EB1, 0x0EB1, 3,   // Extend
        0x0EB4, 0x0EBC, 3,   // Extend
        0x0EC8, 0x0ECE, 3,   // Extend
        0x0F18, 0x0F19, 3,   // Extend
        0x0F35, 0x0F35, 3,   // Extend
        0x0F37, 0x0F37, 3,   // Extend
        0x0F39, 0x0F39, 3,   // Extend
        0x0F71, 0x0F7E, 3,   // Extend
        0x0F80, 0x0F84, 3,   // Extend
        0x0F86, 0x0F87, 3,   // Extend
        0x0F8D, 0x0F97, 3,   // Extend
        0x0F99, 0x0FBC, 3,   // Extend
        0x0FC6, 0x0FC6, 3,   // Extend
        0x102D, 0x1030, 3,   // Extend
        0x1032, 0x1037, 3,   // Extend
        0x1039, 0x103A, 3,   // Extend
        0x103D, 0x103E, 3,   // Extend
        0x1058, 0x1059, 3,   // Extend
        0x105E, 0x1060, 3,   // Extend
        0x1071, 0x1074, 3,   // Extend
        0x1082, 0x1082, 3,   // Extend
        0x1085, 0x1086, 3,   // Extend
        0x108D, 0x108D, 3,   // Extend
        0x109D, 0x109D, 3,   // Extend
        0x135D, 0x135F, 3,   // Extend
        0x1712, 0x1715, 3,   // Extend
        0x1732, 0x1734, 3,   // Extend
        0x1752, 0x1753, 3,   // Extend
        0x1772, 0x1773, 3,   // Extend
        0x17B4, 0x17B5, 3,   // Extend
        0x17B7, 0x17BD, 3,   // Extend
        0x17C6, 0x17C6, 3,   // Extend
        0x17C9, 0x17D3, 3,   // Extend
        0x17DD, 0x17DD, 3,   // Extend
        0x180B, 0x180D, 3,   // Extend
        0x180F, 0x180F, 3,   // Extend
        0x1885, 0x1886, 3,   // Extend
        0x18A9, 0x18A9, 3,   // Extend
        0x1920, 0x1922, 3,   // Extend
        0x1927, 0x1928, 3,   // Extend
        0x1932, 0x1932, 3,   // Extend
        0x1939, 0x193B, 3,   // Extend
        0x1A17, 0x1A18, 3,   // Extend
        0x1A1B, 0x1A1B, 3,   // Extend
        0x1A56, 0x1A56, 3,   // Extend
        0x1A58, 0x1A5E, 3,   // Extend
        0x1A60, 0x1A60, 3,   // Extend
        0x1A62, 0x1A62, 3,   // Extend
        0x1A65, 0x1A6C, 3,   // Extend
        0x1A73, 0x1A7C, 3,   // Extend
        0x1A7F, 0x1A7F, 3,   // Extend
        0x1AB0, 0x1ACE, 3,   // Extend
        0x1B00, 0x1B03, 3,   // Extend
        0x1B34, 0x1B3D, 3,   // Extend
        0x1B42, 0x1B44, 3,   // Extend
        0x1B6B, 0x1B73, 3,   // Extend
        0x1B80, 0x1B81, 3,   // Extend
        0x1BA2, 0x1BA5, 3,   // Extend
        0x1BA8, 0x1BAD, 3,   // Extend
        0x1BE6, 0x1BE6, 3,   // Extend
        0x1BE8, 0x1BE9, 3,   // Extend
        0x1BED, 0x1BED, 3,   // Extend
        0x1BEF, 0x1BF3, 3,   // Extend
        0x1C2C, 0x1C33, 3,   // Extend
        0x1C36, 0x1C37, 3,   // Extend
        0x1CD0, 0x1CD2, 3,   // Extend
        0x1CD4, 0x1CE0, 3,   // Extend
        0x1CE2, 0x1CE8, 3,   // Extend
        0x1CED, 0x1CED, 3,   // Extend
        0x1CF4, 0x1CF4, 3,   // Extend
        0x1CF8, 0x1CF9, 3,   // Extend
        0x1DC0, 0x1DFF, 3,   // Extend
        0x200D, 0x200D, 3,   // Extend
        0x20D0, 0x20F0, 3,   // Extend
        0x2CEF, 0x2CF1, 3,   // Extend
        0x2D7F, 0x2D7F, 3,   // Extend
        0x2DE0, 0x2DFF, 3,   // Extend
        0x302A, 0x302F, 3,   // Extend
        0x3099, 0x309A, 3,   // Extend
        0xA66F, 0xA672, 3,   // Extend
        0xA674, 0xA67D, 3,   // Extend
        0xA69E, 0xA69F, 3,   // Extend
        0xA6F0, 0xA6F1, 3,   // Extend
        0xA802, 0xA802, 3,   // Extend
        0xA806, 0xA806, 3,   // Extend
        0xA80B, 0xA80B, 3,   // Extend
        0xA825, 0xA826, 3,   // Extend
        0xA82C, 0xA82C, 3,   // Extend
        0xA8C4, 0xA8C5, 3,   // Extend
        0xA8E0, 0xA8F1, 3,   // Extend
        0xA8FF, 0xA8FF, 3,   // Extend
        0xA926, 0xA92D, 3,   // Extend
        0xA947, 0xA951, 3,   // Extend
        0xA953, 0xA953, 3,   // Extend
        0xA980, 0xA982, 3,   // Extend
        0xA9B3, 0xA9B3, 3,   // Extend
        0xA9B6, 0xA9B9, 3,   // Extend
        0xA9BC, 0xA9BD, 3,   // Extend
        0xA9C0, 0xA9C0, 3,   // Extend
        0xA9E5, 0xA9E5, 3,   // Extend
        0xAA29, 0xAA2E, 3,   // Extend
        0xAA31, 0xAA32, 3,   // Extend
        0xAA35, 0xAA36, 3,   // Extend
        0xAA43, 0xAA43, 3,   // Extend
        0xAA4C, 0xAA4C, 3,   // Extend
        0xAA7C, 0xAA7C, 3,   // Extend
        0xAAB0, 0xAAB0, 3,   // Extend
        0xAAB2, 0xAAB4, 3,   // Extend
        0xAAB7, 0xAAB8, 3,   // Extend
        0xAABE, 0xAABF, 3,   // Extend
        0xAAC1, 0xAAC1, 3,   // Extend
        0xAAEC, 0xAAED, 3,   // Extend
        0xAAF6, 0xAAF6, 3,   // Extend
        0xABE5, 0xABE5, 3,   // Extend
        0xABE8, 0xABE8, 3,   // Extend
        0xABED, 0xABED, 3,   // Extend
        0xFB1E, 0xFB1E, 3,   // Extend
        0xFE00, 0xFE0F, 3,   // Extend
        0xFE20, 0xFE2F, 3,   // Extend
        0xFF9E, 0xFF9F, 3,   // Extend
        0x101FD, 0x101FD, 3,   // Extend
        0x102E0, 0x102E0, 3,   // Extend
        0x10376, 0x1037A, 3,   // Extend
        0x10A01, 0x10A03, 3,   // Extend
        0x10A05, 0x10A06, 3,   // Extend
        0x10A0C, 0x10A0F, 3,   // Extend
        0x10A38, 0x10A3A, 3,   // Extend
        0x10A3F, 0x10A3F, 3,   // Extend
        0x10AE5, 0x10AE6, 3,   // Extend
        0x10D24, 0x10D27, 3,   // Extend
        0x10D69, 0x10D6D, 3,   // Extend
        0x10EAB, 0x10EAC, 3,   // Extend
        0x10EFC, 0x10EFF, 3,   // Extend
        0x10F46, 0x10F50, 3,   // Extend
        0x10F82, 0x10F85, 3,   // Extend
        0x11001, 0x11001, 3,   // Extend
        0x11038, 0x11046, 3,   // Extend
        0x11070, 0x11070, 3,   // Extend
        0x11073, 0x11074, 3,   // Extend
        0x1107F, 0x11081, 3,   // Extend
        0x110B3, 0x110B6, 3,   // Extend
        0x110B9, 0x110BA, 3,   // Extend
        0x110C2, 0x110C2, 3,   // Extend
        0x11100, 0x11102, 3,   // Extend
        0x11127, 0x1112B, 3,   // Extend
        0x1112D, 0x11134, 3,   // Extend
        0x11173, 0x11173, 3,   // Extend
        0x11180, 0x11181, 3,   // Extend
        0x111B6, 0x111BE, 3,   // Extend
        0x111C0, 0x111C0, 3,   // Extend
        0x111C9, 0x111CC, 3,   // Extend
        0x111CF, 0x111CF, 3,   // Extend
        0x1122F, 0x11231, 3,   // Extend
        0x11234, 0x11237, 3,   // Extend
        0x1123E, 0x1123E, 3,   // Extend
        0x11241, 0x11241, 3,   // Extend
        0x112DF, 0x112DF, 3,   // Extend
        0x112E3, 0x112EA, 3,   // Extend
        0x11300, 0x11301, 3,   // Extend
        0x1133B, 0x1133C, 3,   // Extend
        0x1133E, 0x1133E, 3,   // Extend
        0x11340, 0x11340, 3,   // Extend
        0x1134D, 0x1134D, 3,   // Extend
        0x11357, 0x11357, 3,   // Extend
        0x11366, 0x1136C, 3,   // Extend
        0x11370, 0x11374, 3,   // Extend
        0x113B8, 0x113B8, 3,   // Extend
        0x113BB, 0x113C0, 3,   // Extend
        0x113C2, 0x113C2, 3,   // Extend
        0x113C5, 0x113C5, 3,   // Extend
        0x113C7, 0x113C9, 3,   // Extend
        0x113CE, 0x113D0, 3,   // Extend
        0x113D2, 0x113D2, 3,   // Extend
        0x113E1, 0x113E2, 3,   // Extend
        0x11438, 0x1143F, 3,   // Extend
        0x11442, 0x11444, 3,   // Extend
        0x11446, 0x11446, 3,   // Extend
        0x1145E, 0x1145E, 3,   // Extend
        0x114B0, 0x114B0, 3,   // Extend
        0x114B3, 0x114B8, 3,   // Extend
        0x114BA, 0x114BA, 3,   // Extend
        0x114BD, 0x114BD, 3,   // Extend
        0x114BF, 0x114C0, 3,   // Extend
        0x114C2, 0x114C3, 3,   // Extend
        0x115AF, 0x115AF, 3,   // Extend
        0x115B2, 0x115B5, 3,   // Extend
        0x115BC, 0x115BD, 3,   // Extend
        0x115BF, 0x115C0, 3,   // Extend
        0x115DC, 0x115DD, 3,   // Extend
        0x11633, 0x1163A, 3,   // Extend
        0x1163D, 0x1163D, 3,   // Extend
        0x1163F, 0x11640, 3,   // Extend
        0x116AB, 0x116AB, 3,   // Extend
        0x116AD, 0x116AD, 3,   // Extend
        0x116B0, 0x116B7, 3,   // Extend
        0x1171D, 0x1171D, 3,   // Extend
        0x1171F, 0x1171F, 3,   // Extend
        0x11722, 0x11725, 3,   // Extend
        0x11727, 0x1172B, 3,   // Extend
        0x1182F, 0x11837, 3,   // Extend
        0x11839, 0x1183A, 3,   // Extend
        0x11930, 0x11930, 3,   // Extend
        0x1193B, 0x1193E, 3,   // Extend
        0x11943, 0x11943, 3,   // Extend
        0x119D4, 0x119D7, 3,   // Extend
        0x119DA, 0x119DB, 3,   // Extend
        0x119E0, 0x119E0, 3,   // Extend
        0x11A01, 0x11A0A, 3,   // Extend
        0x11A33, 0x11A38, 3,   // Extend
        0x11A3B, 0x11A3E, 3,   // Extend
        0x11A47, 0x11A47, 3,   // Extend
        0x11A51, 0x11A56, 3,   // Extend
        0x11A59, 0x11A5B, 3,   // Extend
        0x11A8A, 0x11A96, 3,   // Extend
        0x11A98, 0x11A99, 3,   // Extend
        0x11C30, 0x11C36, 3,   // Extend
        0x11C38, 0x11C3D, 3,   // Extend
        0x11C3F, 0x11C3F, 3,   // Extend
        0x11C92, 0x11CA7, 3,   // Extend
        0x11CAA, 0x11CB0, 3,   // Extend
        0x11CB2, 0x11CB3, 3,   // Extend
        0x11CB5, 0x11CB6, 3,   // Extend
        0x11D31, 0x11D36, 3,   // Extend
        0x11D3A, 0x11D3A, 3,   // Extend
        0x11D3C, 0x11D3D, 3,   // Extend
        0x11D3F, 0x11D45, 3,   // Extend
        0x11D47, 0x11D47, 3,   // Extend
        0x11D90, 0x11D91, 3,   // Extend
        0x11D95, 0x11D95, 3,   // Extend
        0x11D97, 0x11D97, 3,   // Extend
        0x11EF3, 0x11EF4, 3,   // Extend
        0x11F00, 0x11F01, 3,   // Extend
        0x11F36, 0x11F3A, 3,   // Extend
        0x11F40, 0x11F42, 3,   // Extend
        0x11F5A, 0x11F5A, 3,   // Extend
        0x13440, 0x13440, 3,   // Extend
        0x13447, 0x13455, 3,   // Extend
        0x1611E, 0x16129, 3,   // Extend
        0x1612D, 0x1612F, 3,   // Extend
        0x16AF0, 0x16AF4, 3,   // Extend
        0x16B30, 0x16B36, 3,   // Extend
        0x16F4F, 0x16F4F, 3,   // Extend
        0x16F8F, 0x16F92, 3,   // Extend
        0x16FE4, 0x16FE4, 3,   // Extend
        0x16FF0, 0x16FF1, 3,   // Extend
        0x1BC9D, 0x1BC9E, 3,   // Extend
        0x1CF00, 0x1CF2D, 3,   // Extend
        0x1CF30, 0x1CF46, 3,   // Extend
        0x1D165, 0x1D169, 3,   // Extend
        0x1D16D, 0x1D172, 3,   // Extend
        0x1D17B, 0x1D182, 3,   // Extend
        0x1D185, 0x1D18B, 3,   // Extend
        0x1D1AA, 0x1D1AD, 3,   // Extend
        0x1D242, 0x1D244, 3,   // Extend
        0x1DA00, 0x1DA36, 3,   // Extend
        0x1DA3B, 0x1DA6C, 3,   // Extend
        0x1DA75, 0x1DA75, 3,   // Extend
        0x1DA84, 0x1DA84, 3,   // Extend
        0x1DA9B, 0x1DA9F, 3,   // Extend
        0x1DAA1, 0x1DAAF, 3,   // Extend
        0x1E000, 0x1E006, 3,   // Extend
        0x1E008, 0x1E018, 3,   // Extend
        0x1E01B, 0x1E021, 3,   // Extend
        0x1E023, 0x1E024, 3,   // Extend
        0x1E026, 0x1E02A, 3,   // Extend
        0x1E08F, 0x1E08F, 3,   // Extend
        0x1E130, 0x1E136, 3,   // Extend
        0x1E2AE, 0x1E2AE, 3,   // Extend
        0x1E2EC, 0x1E2EF, 3,   // Extend
        0x1E4EC, 0x1E4EF, 3,   // Extend
        0x1E5EE, 0x1E5EF, 3,   // Extend
        0x1E8D0, 0x1E8D6, 3,   // Extend
        0x1E944, 0x1E94A, 3,   // Extend
        0x1F3FB, 0x1F3FF, 3,   // Extend
        0xE0020, 0xE007F, 3,   // Extend
        0xE0100, 0xE01EF, 3,   // Extend
    ];
}
