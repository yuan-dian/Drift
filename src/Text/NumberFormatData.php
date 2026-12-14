<?php
declare(strict_types=1);

namespace Drift\Text;

/**
 * CLDR 的「数字怎么分组」表 —— **生成物，不要手改**。
 *
 * 生成：`python tools/gen-number-format-table.py`（读 cldr-numbers-full 49.0.0 的
 *   `main/<locale>/numbers.json` 的 `decimalFormats-numberSystem-latn.standard` 与符号）。
 * 判据：`tests/Unit/Text/NumberFormatTest.php` —— 用**写死的官方 pattern / 符号**抽查，
 *   不拿本表自己核自己。
 *
 * 编码：`BY_LOCALE[tag]` = `小数符 | 分组符 | 主组位数次组位数`，如 `.|,|33`。
 *   ★ 必须用分隔符而不是按字节切片：分组符可能是窄空格（`fr` 的 U+202F）、
 *   不换行空格（`tok`）、`⹁`、`،` —— 按 `substr` 一字取会切碎多字节字符。
 *   `hi` 是 `.|,|32`（`#,##,##0`：先三位、其后两位），`tok` 是 `,|\u00a0|22`。
 *
 * ★ 小数位不进表：全部 locale 的 `standard` 都是 `#,##0.###`（最多 3 位、最少 0 位），
 *   生成时断言过。真要按语言收窄（如某些语言惯用两位）得先有消费者，那时扩表。
 *
 * @internal
 */
final class NumberFormatData
{
    /** CLDR 版本；换版本时本文件与判据必须同一次换 */
    public const string VERSION = '49.0.0';

    /** 输入指纹（全部 numbers.json 的顺序 sha256）：表从哪来 */
    public const string SOURCE_SHA256 = '14d2782eace065f0cc1d851f799169ad5c858d8c7447be90bb8fb3583b6fd1d2';

    /** 根格式（CLDR root）：小数符 `.`、分组符 `,`、每三位一组 */
    public const string ROOT = '.|,|33';

    /** 标签 ⇒ 小数符 + 分组符 + 分组位数（行尾是 CLDR 原文与符号码位） */
    public const array BY_LOCALE = [
        'ady' => ',| |33', // ady · #,##0.### · decimal=U+002C group=U+00A0
        'ady-jo' => ',| |33', // ady-JO · #,##0.### · decimal=U+002C group=U+00A0
        'ady-tr' => ',| |33', // ady-TR · #,##0.### · decimal=U+002C group=U+00A0
        'af' => ',| |33', // af · #,##0.### · decimal=U+002C group=U+00A0
        'af-na' => ',| |33', // af-NA · #,##0.### · decimal=U+002C group=U+00A0
        'agq' => ',| |33', // agq · #,##0.### · decimal=U+002C group=U+00A0
        'ak' => '.|,|33', // ak · #,##0.### · decimal=U+002E group=U+002C
        'am' => '.|,|33', // am · #,##0.### · decimal=U+002E group=U+002C
        'ar' => '.|,|33', // ar · #,##0.### · decimal=U+002E group=U+002C
        'ar-ae' => '.|,|33', // ar-AE · #,##0.### · decimal=U+002E group=U+002C
        'ar-bh' => '.|,|33', // ar-BH · #,##0.### · decimal=U+002E group=U+002C
        'ar-dj' => '.|,|33', // ar-DJ · #,##0.### · decimal=U+002E group=U+002C
        'ar-dz' => ',|.|33', // ar-DZ · #,##0.### · decimal=U+002C group=U+002E
        'ar-eg' => '.|,|33', // ar-EG · #,##0.### · decimal=U+002E group=U+002C
        'ar-eh' => '.|,|33', // ar-EH · #,##0.### · decimal=U+002E group=U+002C
        'ar-er' => '.|,|33', // ar-ER · #,##0.### · decimal=U+002E group=U+002C
        'ar-il' => '.|,|33', // ar-IL · #,##0.### · decimal=U+002E group=U+002C
        'ar-iq' => '.|,|33', // ar-IQ · #,##0.### · decimal=U+002E group=U+002C
        'ar-jo' => '.|,|33', // ar-JO · #,##0.### · decimal=U+002E group=U+002C
        'ar-km' => '.|,|33', // ar-KM · #,##0.### · decimal=U+002E group=U+002C
        'ar-kw' => '.|,|33', // ar-KW · #,##0.### · decimal=U+002E group=U+002C
        'ar-lb' => ',|.|33', // ar-LB · #,##0.### · decimal=U+002C group=U+002E
        'ar-ly' => ',|.|33', // ar-LY · #,##0.### · decimal=U+002C group=U+002E
        'ar-ma' => ',|.|33', // ar-MA · #,##0.### · decimal=U+002C group=U+002E
        'ar-mr' => ',|.|33', // ar-MR · #,##0.### · decimal=U+002C group=U+002E
        'ar-om' => '.|,|33', // ar-OM · #,##0.### · decimal=U+002E group=U+002C
        'ar-ps' => '.|,|33', // ar-PS · #,##0.### · decimal=U+002E group=U+002C
        'ar-qa' => '.|,|33', // ar-QA · #,##0.### · decimal=U+002E group=U+002C
        'ar-sa' => '.|,|33', // ar-SA · #,##0.### · decimal=U+002E group=U+002C
        'ar-sd' => '.|,|33', // ar-SD · #,##0.### · decimal=U+002E group=U+002C
        'ar-so' => '.|,|33', // ar-SO · #,##0.### · decimal=U+002E group=U+002C
        'ar-ss' => '.|,|33', // ar-SS · #,##0.### · decimal=U+002E group=U+002C
        'ar-sy' => '.|,|33', // ar-SY · #,##0.### · decimal=U+002E group=U+002C
        'ar-td' => '.|,|33', // ar-TD · #,##0.### · decimal=U+002E group=U+002C
        'ar-tn' => ',|.|33', // ar-TN · #,##0.### · decimal=U+002C group=U+002E
        'ar-ye' => '.|,|33', // ar-YE · #,##0.### · decimal=U+002E group=U+002C
        'as' => '.|,|32', // as · #,##,##0.### · decimal=U+002E group=U+002C
        'asa' => '.|,|33', // asa · #,##0.### · decimal=U+002E group=U+002C
        'ast' => ',|.|33', // ast · #,##0.### · decimal=U+002C group=U+002E
        'az' => ',|.|33', // az · #,##0.### · decimal=U+002C group=U+002E
        'az-cyrl' => ',|.|33', // az-Cyrl · #,##0.### · decimal=U+002C group=U+002E
        'az-latn' => ',|.|33', // az-Latn · #,##0.### · decimal=U+002C group=U+002E
        'ba' => ',| |33', // ba · #,##0.### · decimal=U+002C group=U+00A0
        'bal-latn' => '.|,|33', // bal-Latn · #,##0.### · decimal=U+002E group=U+002C
        'bas' => ',| |33', // bas · #,##0.### · decimal=U+002C group=U+00A0
        'be' => ',| |33', // be · #,##0.### · decimal=U+002C group=U+00A0
        'be-tarask' => ',| |33', // be-tarask · #,##0.### · decimal=U+002C group=U+00A0
        'bem' => '.|,|33', // bem · #,##0.### · decimal=U+002E group=U+002C
        'bez' => '.|,|33', // bez · #,##0.### · decimal=U+002E group=U+002C
        'bg' => ',| |33', // bg · #,##0.### · decimal=U+002C group=U+00A0
        'bgc' => '.|,|33', // bgc · #,##0.### · decimal=U+002E group=U+002C
        'bho' => '.|,|33', // bho · #,##0.### · decimal=U+002E group=U+002C
        'blo' => ',| |33', // blo · #,##0.### · decimal=U+002C group=U+202F
        'bm' => '.|,|33', // bm · #,##0.### · decimal=U+002E group=U+002C
        'bn' => '.|,|32', // bn · #,##,##0.### · decimal=U+002E group=U+002C
        'bn-in' => '.|,|32', // bn-IN · #,##,##0.### · decimal=U+002E group=U+002C
        'bo' => '.|,|33', // bo · #,##0.### · decimal=U+002E group=U+002C
        'bo-in' => '.|,|33', // bo-IN · #,##0.### · decimal=U+002E group=U+002C
        'br' => ',| |33', // br · #,##0.### · decimal=U+002C group=U+00A0
        'brx' => '.|,|32', // brx · #,##,##0.### · decimal=U+002E group=U+002C
        'bs' => ',|.|33', // bs · #,##0.### · decimal=U+002C group=U+002E
        'bs-cyrl' => ',|.|33', // bs-Cyrl · #,##0.### · decimal=U+002C group=U+002E
        'bs-latn' => ',|.|33', // bs-Latn · #,##0.### · decimal=U+002C group=U+002E
        'bua' => ',| |33', // bua · #,##0.### · decimal=U+002C group=U+00A0
        'ca' => ',|.|33', // ca · #,##0.### · decimal=U+002C group=U+002E
        'ca-ad' => ',|.|33', // ca-AD · #,##0.### · decimal=U+002C group=U+002E
        'ca-es-valencia' => ',|.|33', // ca-ES-valencia · #,##0.### · decimal=U+002C group=U+002E
        'ca-fr' => ',|.|33', // ca-FR · #,##0.### · decimal=U+002C group=U+002E
        'ca-it' => ',|.|33', // ca-IT · #,##0.### · decimal=U+002C group=U+002E
        'ccp' => '.|,|32', // ccp · #,##,##0.### · decimal=U+002E group=U+002C
        'ccp-in' => '.|,|32', // ccp-IN · #,##,##0.### · decimal=U+002E group=U+002C
        'ce' => '.|,|33', // ce · #,##0.### · decimal=U+002E group=U+002C
        'ceb' => '.|,|33', // ceb · #,##0.### · decimal=U+002E group=U+002C
        'cgg' => '.|,|33', // cgg · #,##0.### · decimal=U+002E group=U+002C
        'chr' => '.|,|33', // chr · #,##0.### · decimal=U+002E group=U+002C
        'ckb' => '.|,|33', // ckb · #,##0.### · decimal=U+002E group=U+002C
        'ckb-ir' => '.|,|33', // ckb-IR · #,##0.### · decimal=U+002E group=U+002C
        'cop' => '.|,|33', // cop · #,##0.### · decimal=U+002E group=U+002C
        'cs' => ',| |33', // cs · #,##0.### · decimal=U+002C group=U+00A0
        'csw' => '.|,|33', // csw · #,##0.### · decimal=U+002E group=U+002C
        'cv' => ',| |33', // cv · #,##0.### · decimal=U+002C group=U+00A0
        'cy' => '.|,|33', // cy · #,##0.### · decimal=U+002E group=U+002C
        'da' => ',|.|33', // da · #,##0.### · decimal=U+002C group=U+002E
        'da-gl' => ',|.|33', // da-GL · #,##0.### · decimal=U+002C group=U+002E
        'dav' => '.|,|33', // dav · #,##0.### · decimal=U+002E group=U+002C
        'de' => ',|.|33', // de · #,##0.### · decimal=U+002C group=U+002E
        'de-at' => ',| |33', // de-AT · #,##0.### · decimal=U+002C group=U+00A0
        'de-be' => ',|.|33', // de-BE · #,##0.### · decimal=U+002C group=U+002E
        'de-ch' => '.|\'|33', // de-CH · #,##0.### · decimal=U+002E group=U+0027
        'de-it' => ',|.|33', // de-IT · #,##0.### · decimal=U+002C group=U+002E
        'de-li' => '.|\'|33', // de-LI · #,##0.### · decimal=U+002E group=U+0027
        'de-lu' => ',|.|33', // de-LU · #,##0.### · decimal=U+002C group=U+002E
        'dje' => '.| |33', // dje · #,##0.### · decimal=U+002E group=U+00A0
        'doi' => '.|,|33', // doi · #,##0.### · decimal=U+002E group=U+002C
        'dsb' => ',|.|33', // dsb · #,##0.### · decimal=U+002C group=U+002E
        'dua' => ',| |33', // dua · #,##0.### · decimal=U+002C group=U+00A0
        'dyo' => ',| |33', // dyo · #,##0.### · decimal=U+002C group=U+00A0
        'dz' => '.|,|32', // dz · #,##,##0.### · decimal=U+002E group=U+002C
        'ebu' => '.|,|33', // ebu · #,##0.### · decimal=U+002E group=U+002C
        'ee' => '.|,|33', // ee · #,##0.### · decimal=U+002E group=U+002C
        'ee-tg' => '.|,|33', // ee-TG · #,##0.### · decimal=U+002E group=U+002C
        'el' => ',|.|33', // el · #,##0.### · decimal=U+002C group=U+002E
        'el-cy' => ',|.|33', // el-CY · #,##0.### · decimal=U+002C group=U+002E
        'el-polyton' => ',|.|33', // el-polyton · #,##0.### · decimal=U+002C group=U+002E
        'en' => '.|,|33', // en · #,##0.### · decimal=U+002E group=U+002C
        'en-001' => '.|,|33', // en-001 · #,##0.### · decimal=U+002E group=U+002C
        'en-150' => '.|,|33', // en-150 · #,##0.### · decimal=U+002E group=U+002C
        'en-ae' => '.|,|33', // en-AE · #,##0.### · decimal=U+002E group=U+002C
        'en-ag' => '.|,|33', // en-AG · #,##0.### · decimal=U+002E group=U+002C
        'en-ai' => '.|,|33', // en-AI · #,##0.### · decimal=U+002E group=U+002C
        'en-as' => '.|,|33', // en-AS · #,##0.### · decimal=U+002E group=U+002C
        'en-at' => ',|.|33', // en-AT · #,##0.### · decimal=U+002C group=U+002E
        'en-au' => '.|,|33', // en-AU · #,##0.### · decimal=U+002E group=U+002C
        'en-bb' => '.|,|33', // en-BB · #,##0.### · decimal=U+002E group=U+002C
        'en-be' => ',|.|33', // en-BE · #,##0.### · decimal=U+002C group=U+002E
        'en-bi' => '.|,|33', // en-BI · #,##0.### · decimal=U+002E group=U+002C
        'en-bm' => '.|,|33', // en-BM · #,##0.### · decimal=U+002E group=U+002C
        'en-bs' => '.|,|33', // en-BS · #,##0.### · decimal=U+002E group=U+002C
        'en-bw' => '.|,|33', // en-BW · #,##0.### · decimal=U+002E group=U+002C
        'en-bz' => '.|,|33', // en-BZ · #,##0.### · decimal=U+002E group=U+002C
        'en-ca' => '.|,|33', // en-CA · #,##0.### · decimal=U+002E group=U+002C
        'en-cc' => '.|,|33', // en-CC · #,##0.### · decimal=U+002E group=U+002C
        'en-ch' => '.|\'|33', // en-CH · #,##0.### · decimal=U+002E group=U+0027
        'en-ck' => '.|,|33', // en-CK · #,##0.### · decimal=U+002E group=U+002C
        'en-cm' => '.|,|33', // en-CM · #,##0.### · decimal=U+002E group=U+002C
        'en-cx' => '.|,|33', // en-CX · #,##0.### · decimal=U+002E group=U+002C
        'en-cy' => '.|,|33', // en-CY · #,##0.### · decimal=U+002E group=U+002C
        'en-cz' => ',| |33', // en-CZ · #,##0.### · decimal=U+002C group=U+00A0
        'en-de' => ',|.|33', // en-DE · #,##0.### · decimal=U+002C group=U+002E
        'en-dg' => '.|,|33', // en-DG · #,##0.### · decimal=U+002E group=U+002C
        'en-dk' => ',|.|33', // en-DK · #,##0.### · decimal=U+002C group=U+002E
        'en-dm' => '.|,|33', // en-DM · #,##0.### · decimal=U+002E group=U+002C
        'en-ee' => ',| |33', // en-EE · #,##0.### · decimal=U+002C group=U+00A0
        'en-er' => '.|,|33', // en-ER · #,##0.### · decimal=U+002E group=U+002C
        'en-es' => ',|.|33', // en-ES · #,##0.### · decimal=U+002C group=U+002E
        'en-fi' => ',| |33', // en-FI · #,##0.### · decimal=U+002C group=U+00A0
        'en-fj' => '.|,|33', // en-FJ · #,##0.### · decimal=U+002E group=U+002C
        'en-fk' => '.|,|33', // en-FK · #,##0.### · decimal=U+002E group=U+002C
        'en-fm' => '.|,|33', // en-FM · #,##0.### · decimal=U+002E group=U+002C
        'en-fr' => ',| |33', // en-FR · #,##0.### · decimal=U+002C group=U+202F
        'en-gb' => '.|,|33', // en-GB · #,##0.### · decimal=U+002E group=U+002C
        'en-gd' => '.|,|33', // en-GD · #,##0.### · decimal=U+002E group=U+002C
        'en-ge' => ',| |33', // en-GE · #,##0.### · decimal=U+002C group=U+202F
        'en-gg' => '.|,|33', // en-GG · #,##0.### · decimal=U+002E group=U+002C
        'en-gh' => '.|,|33', // en-GH · #,##0.### · decimal=U+002E group=U+002C
        'en-gi' => '.|,|33', // en-GI · #,##0.### · decimal=U+002E group=U+002C
        'en-gm' => '.|,|33', // en-GM · #,##0.### · decimal=U+002E group=U+002C
        'en-gs' => '.|,|33', // en-GS · #,##0.### · decimal=U+002E group=U+002C
        'en-gu' => '.|,|33', // en-GU · #,##0.### · decimal=U+002E group=U+002C
        'en-gy' => '.|,|33', // en-GY · #,##0.### · decimal=U+002E group=U+002C
        'en-hk' => '.|,|33', // en-HK · #,##0.### · decimal=U+002E group=U+002C
        'en-hu' => ',| |33', // en-HU · #,##0.### · decimal=U+002C group=U+00A0
        'en-id' => ',|.|33', // en-ID · #,##0.### · decimal=U+002C group=U+002E
        'en-ie' => '.|,|33', // en-IE · #,##0.### · decimal=U+002E group=U+002C
        'en-il' => '.|,|33', // en-IL · #,##0.### · decimal=U+002E group=U+002C
        'en-im' => '.|,|33', // en-IM · #,##0.### · decimal=U+002E group=U+002C
        'en-in' => '.|,|32', // en-IN · #,##,##0.### · decimal=U+002E group=U+002C
        'en-io' => '.|,|33', // en-IO · #,##0.### · decimal=U+002E group=U+002C
        'en-it' => ',|.|33', // en-IT · #,##0.### · decimal=U+002C group=U+002E
        'en-je' => '.|,|33', // en-JE · #,##0.### · decimal=U+002E group=U+002C
        'en-jm' => '.|,|33', // en-JM · #,##0.### · decimal=U+002E group=U+002C
        'en-jp' => '.|,|33', // en-JP · #,##0.### · decimal=U+002E group=U+002C
        'en-ke' => '.|,|33', // en-KE · #,##0.### · decimal=U+002E group=U+002C
        'en-ki' => '.|,|33', // en-KI · #,##0.### · decimal=U+002E group=U+002C
        'en-kn' => '.|,|33', // en-KN · #,##0.### · decimal=U+002E group=U+002C
        'en-ky' => '.|,|33', // en-KY · #,##0.### · decimal=U+002E group=U+002C
        'en-lc' => '.|,|33', // en-LC · #,##0.### · decimal=U+002E group=U+002C
        'en-lr' => '.|,|33', // en-LR · #,##0.### · decimal=U+002E group=U+002C
        'en-ls' => '.|,|33', // en-LS · #,##0.### · decimal=U+002E group=U+002C
        'en-lt' => ',| |33', // en-LT · #,##0.### · decimal=U+002C group=U+00A0
        'en-lv' => ',| |33', // en-LV · #,##0.### · decimal=U+002C group=U+00A0
        'en-mg' => '.|,|33', // en-MG · #,##0.### · decimal=U+002E group=U+002C
        'en-mh' => '.|,|33', // en-MH · #,##0.### · decimal=U+002E group=U+002C
        'en-mo' => '.|,|33', // en-MO · #,##0.### · decimal=U+002E group=U+002C
        'en-mp' => '.|,|33', // en-MP · #,##0.### · decimal=U+002E group=U+002C
        'en-ms' => '.|,|33', // en-MS · #,##0.### · decimal=U+002E group=U+002C
        'en-mt' => '.|,|33', // en-MT · #,##0.### · decimal=U+002E group=U+002C
        'en-mu' => '.|,|33', // en-MU · #,##0.### · decimal=U+002E group=U+002C
        'en-mv' => '.|,|33', // en-MV · #,##0.### · decimal=U+002E group=U+002C
        'en-mw' => '.|,|33', // en-MW · #,##0.### · decimal=U+002E group=U+002C
        'en-my' => '.|,|33', // en-MY · #,##0.### · decimal=U+002E group=U+002C
        'en-na' => '.|,|33', // en-NA · #,##0.### · decimal=U+002E group=U+002C
        'en-nf' => '.|,|33', // en-NF · #,##0.### · decimal=U+002E group=U+002C
        'en-ng' => '.|,|33', // en-NG · #,##0.### · decimal=U+002E group=U+002C
        'en-nl' => ',|.|33', // en-NL · #,##0.### · decimal=U+002C group=U+002E
        'en-no' => ',| |33', // en-NO · #,##0.### · decimal=U+002C group=U+00A0
        'en-nr' => '.|,|33', // en-NR · #,##0.### · decimal=U+002E group=U+002C
        'en-nu' => '.|,|33', // en-NU · #,##0.### · decimal=U+002E group=U+002C
        'en-nz' => '.|,|33', // en-NZ · #,##0.### · decimal=U+002E group=U+002C
        'en-pg' => '.|,|33', // en-PG · #,##0.### · decimal=U+002E group=U+002C
        'en-ph' => '.|,|33', // en-PH · #,##0.### · decimal=U+002E group=U+002C
        'en-pk' => '.|,|33', // en-PK · #,##0.### · decimal=U+002E group=U+002C
        'en-pl' => ',|.|33', // en-PL · #,##0.### · decimal=U+002C group=U+002E
        'en-pn' => '.|,|33', // en-PN · #,##0.### · decimal=U+002E group=U+002C
        'en-pr' => '.|,|33', // en-PR · #,##0.### · decimal=U+002E group=U+002C
        'en-pt' => ',| |33', // en-PT · #,##0.### · decimal=U+002C group=U+00A0
        'en-pw' => '.|,|33', // en-PW · #,##0.### · decimal=U+002E group=U+002C
        'en-ro' => ',|.|33', // en-RO · #,##0.### · decimal=U+002C group=U+002E
        'en-rw' => '.|,|33', // en-RW · #,##0.### · decimal=U+002E group=U+002C
        'en-sb' => '.|,|33', // en-SB · #,##0.### · decimal=U+002E group=U+002C
        'en-sc' => '.|,|33', // en-SC · #,##0.### · decimal=U+002E group=U+002C
        'en-sd' => '.|,|33', // en-SD · #,##0.### · decimal=U+002E group=U+002C
        'en-se' => ',| |33', // en-SE · #,##0.### · decimal=U+002C group=U+00A0
        'en-sg' => '.|,|33', // en-SG · #,##0.### · decimal=U+002E group=U+002C
        'en-sh' => '.|,|33', // en-SH · #,##0.### · decimal=U+002E group=U+002C
        'en-si' => ',|.|33', // en-SI · #,##0.### · decimal=U+002C group=U+002E
        'en-sk' => ',| |33', // en-SK · #,##0.### · decimal=U+002C group=U+00A0
        'en-sl' => '.|,|33', // en-SL · #,##0.### · decimal=U+002E group=U+002C
        'en-ss' => '.|,|33', // en-SS · #,##0.### · decimal=U+002E group=U+002C
        'en-sx' => '.|,|33', // en-SX · #,##0.### · decimal=U+002E group=U+002C
        'en-sz' => '.|,|33', // en-SZ · #,##0.### · decimal=U+002E group=U+002C
        'en-tc' => '.|,|33', // en-TC · #,##0.### · decimal=U+002E group=U+002C
        'en-tk' => '.|,|33', // en-TK · #,##0.### · decimal=U+002E group=U+002C
        'en-to' => '.|,|33', // en-TO · #,##0.### · decimal=U+002E group=U+002C
        'en-tt' => '.|,|33', // en-TT · #,##0.### · decimal=U+002E group=U+002C
        'en-tv' => '.|,|33', // en-TV · #,##0.### · decimal=U+002E group=U+002C
        'en-tz' => '.|,|33', // en-TZ · #,##0.### · decimal=U+002E group=U+002C
        'en-ua' => ',| |33', // en-UA · #,##0.### · decimal=U+002C group=U+00A0
        'en-ug' => '.|,|33', // en-UG · #,##0.### · decimal=U+002E group=U+002C
        'en-um' => '.|,|33', // en-UM · #,##0.### · decimal=U+002E group=U+002C
        'en-vc' => '.|,|33', // en-VC · #,##0.### · decimal=U+002E group=U+002C
        'en-vg' => '.|,|33', // en-VG · #,##0.### · decimal=U+002E group=U+002C
        'en-vi' => '.|,|33', // en-VI · #,##0.### · decimal=U+002E group=U+002C
        'en-vu' => '.|,|33', // en-VU · #,##0.### · decimal=U+002E group=U+002C
        'en-ws' => '.|,|33', // en-WS · #,##0.### · decimal=U+002E group=U+002C
        'en-za' => ',| |33', // en-ZA · #,##0.### · decimal=U+002C group=U+00A0
        'en-zm' => '.|,|33', // en-ZM · #,##0.### · decimal=U+002E group=U+002C
        'en-zw' => '.|,|33', // en-ZW · #,##0.### · decimal=U+002E group=U+002C
        'eo' => ',| |33', // eo · #,##0.### · decimal=U+002C group=U+202F
        'es' => ',|.|33', // es · #,##0.### · decimal=U+002C group=U+002E
        'es-419' => '.|,|33', // es-419 · #,##0.### · decimal=U+002E group=U+002C
        'es-ar' => ',|.|33', // es-AR · #,##0.### · decimal=U+002C group=U+002E
        'es-bo' => ',|.|33', // es-BO · #,##0.### · decimal=U+002C group=U+002E
        'es-br' => '.|,|33', // es-BR · #,##0.### · decimal=U+002E group=U+002C
        'es-bz' => '.|,|33', // es-BZ · #,##0.### · decimal=U+002E group=U+002C
        'es-cl' => ',|.|33', // es-CL · #,##0.### · decimal=U+002C group=U+002E
        'es-co' => ',|.|33', // es-CO · #,##0.### · decimal=U+002C group=U+002E
        'es-cr' => ',| |33', // es-CR · #,##0.### · decimal=U+002C group=U+00A0
        'es-cu' => '.|,|33', // es-CU · #,##0.### · decimal=U+002E group=U+002C
        'es-do' => '.|,|33', // es-DO · #,##0.### · decimal=U+002E group=U+002C
        'es-ea' => ',|.|33', // es-EA · #,##0.### · decimal=U+002C group=U+002E
        'es-ec' => ',|.|33', // es-EC · #,##0.### · decimal=U+002C group=U+002E
        'es-gq' => ',|.|33', // es-GQ · #,##0.### · decimal=U+002C group=U+002E
        'es-gt' => '.|,|33', // es-GT · #,##0.### · decimal=U+002E group=U+002C
        'es-hn' => '.|,|33', // es-HN · #,##0.### · decimal=U+002E group=U+002C
        'es-ic' => ',|.|33', // es-IC · #,##0.### · decimal=U+002C group=U+002E
        'es-mx' => '.|,|33', // es-MX · #,##0.### · decimal=U+002E group=U+002C
        'es-ni' => '.|,|33', // es-NI · #,##0.### · decimal=U+002E group=U+002C
        'es-pa' => '.|,|33', // es-PA · #,##0.### · decimal=U+002E group=U+002C
        'es-pe' => '.|,|33', // es-PE · #,##0.### · decimal=U+002E group=U+002C
        'es-ph' => ',|.|33', // es-PH · #,##0.### · decimal=U+002C group=U+002E
        'es-pr' => '.|,|33', // es-PR · #,##0.### · decimal=U+002E group=U+002C
        'es-py' => ',|.|33', // es-PY · #,##0.### · decimal=U+002C group=U+002E
        'es-sv' => '.|,|33', // es-SV · #,##0.### · decimal=U+002E group=U+002C
        'es-us' => '.|,|33', // es-US · #,##0.### · decimal=U+002E group=U+002C
        'es-uy' => ',|.|33', // es-UY · #,##0.### · decimal=U+002C group=U+002E
        'es-ve' => ',|.|33', // es-VE · #,##0.### · decimal=U+002C group=U+002E
        'et' => ',| |33', // et · #,##0.### · decimal=U+002C group=U+00A0
        'eu' => ',|.|33', // eu · #,##0.### · decimal=U+002C group=U+002E
        'ewo' => ',| |33', // ewo · #,##0.### · decimal=U+002C group=U+00A0
        'fa' => '.|,|33', // fa · #,##0.### · decimal=U+002E group=U+002C
        'fa-af' => '.|,|33', // fa-AF · #,##0.### · decimal=U+002E group=U+002C
        'ff' => ',| |33', // ff · #,##0.### · decimal=U+002C group=U+00A0
        'ff-adlm' => '.|⹁|33', // ff-Adlm · #,##0.### · decimal=U+002E group=U+2E41
        'ff-adlm-bf' => '.|⹁|33', // ff-Adlm-BF · #,##0.### · decimal=U+002E group=U+2E41
        'ff-adlm-cm' => '.|⹁|33', // ff-Adlm-CM · #,##0.### · decimal=U+002E group=U+2E41
        'ff-adlm-gh' => '.|⹁|33', // ff-Adlm-GH · #,##0.### · decimal=U+002E group=U+2E41
        'ff-adlm-gm' => '.|⹁|33', // ff-Adlm-GM · #,##0.### · decimal=U+002E group=U+2E41
        'ff-adlm-gw' => '.|⹁|33', // ff-Adlm-GW · #,##0.### · decimal=U+002E group=U+2E41
        'ff-adlm-lr' => '.|⹁|33', // ff-Adlm-LR · #,##0.### · decimal=U+002E group=U+2E41
        'ff-adlm-mr' => '.|⹁|33', // ff-Adlm-MR · #,##0.### · decimal=U+002E group=U+2E41
        'ff-adlm-ne' => '.|⹁|33', // ff-Adlm-NE · #,##0.### · decimal=U+002E group=U+2E41
        'ff-adlm-ng' => '.|⹁|33', // ff-Adlm-NG · #,##0.### · decimal=U+002E group=U+2E41
        'ff-adlm-sl' => '.|⹁|33', // ff-Adlm-SL · #,##0.### · decimal=U+002E group=U+2E41
        'ff-adlm-sn' => '.|⹁|33', // ff-Adlm-SN · #,##0.### · decimal=U+002E group=U+2E41
        'ff-latn' => ',| |33', // ff-Latn · #,##0.### · decimal=U+002C group=U+00A0
        'ff-latn-bf' => ',| |33', // ff-Latn-BF · #,##0.### · decimal=U+002C group=U+00A0
        'ff-latn-cm' => ',| |33', // ff-Latn-CM · #,##0.### · decimal=U+002C group=U+00A0
        'ff-latn-gh' => ',| |33', // ff-Latn-GH · #,##0.### · decimal=U+002C group=U+00A0
        'ff-latn-gm' => ',| |33', // ff-Latn-GM · #,##0.### · decimal=U+002C group=U+00A0
        'ff-latn-gn' => ',| |33', // ff-Latn-GN · #,##0.### · decimal=U+002C group=U+00A0
        'ff-latn-gw' => ',| |33', // ff-Latn-GW · #,##0.### · decimal=U+002C group=U+00A0
        'ff-latn-lr' => ',| |33', // ff-Latn-LR · #,##0.### · decimal=U+002C group=U+00A0
        'ff-latn-mr' => ',| |33', // ff-Latn-MR · #,##0.### · decimal=U+002C group=U+00A0
        'ff-latn-ne' => ',| |33', // ff-Latn-NE · #,##0.### · decimal=U+002C group=U+00A0
        'ff-latn-ng' => ',| |33', // ff-Latn-NG · #,##0.### · decimal=U+002C group=U+00A0
        'ff-latn-sl' => ',| |33', // ff-Latn-SL · #,##0.### · decimal=U+002C group=U+00A0
        'fi' => ',| |33', // fi · #,##0.### · decimal=U+002C group=U+00A0
        'fil' => '.|,|33', // fil · #,##0.### · decimal=U+002E group=U+002C
        'fo' => ',|.|33', // fo · #,##0.### · decimal=U+002C group=U+002E
        'fo-dk' => ',|.|33', // fo-DK · #,##0.### · decimal=U+002C group=U+002E
        'fr' => ',| |33', // fr · #,##0.### · decimal=U+002C group=U+202F
        'fr-be' => ',| |33', // fr-BE · #,##0.### · decimal=U+002C group=U+202F
        'fr-bf' => ',| |33', // fr-BF · #,##0.### · decimal=U+002C group=U+202F
        'fr-bi' => ',| |33', // fr-BI · #,##0.### · decimal=U+002C group=U+202F
        'fr-bj' => ',| |33', // fr-BJ · #,##0.### · decimal=U+002C group=U+202F
        'fr-bl' => ',| |33', // fr-BL · #,##0.### · decimal=U+002C group=U+202F
        'fr-ca' => ',| |33', // fr-CA · #,##0.### · decimal=U+002C group=U+00A0
        'fr-cd' => ',| |33', // fr-CD · #,##0.### · decimal=U+002C group=U+202F
        'fr-cf' => ',| |33', // fr-CF · #,##0.### · decimal=U+002C group=U+202F
        'fr-cg' => ',| |33', // fr-CG · #,##0.### · decimal=U+002C group=U+202F
        'fr-ch' => ',|\'|33', // fr-CH · #,##0.### · decimal=U+002C group=U+0027
        'fr-ci' => ',| |33', // fr-CI · #,##0.### · decimal=U+002C group=U+202F
        'fr-cm' => ',| |33', // fr-CM · #,##0.### · decimal=U+002C group=U+202F
        'fr-dj' => ',| |33', // fr-DJ · #,##0.### · decimal=U+002C group=U+202F
        'fr-dz' => ',| |33', // fr-DZ · #,##0.### · decimal=U+002C group=U+202F
        'fr-ga' => ',| |33', // fr-GA · #,##0.### · decimal=U+002C group=U+202F
        'fr-gf' => ',| |33', // fr-GF · #,##0.### · decimal=U+002C group=U+202F
        'fr-gn' => ',| |33', // fr-GN · #,##0.### · decimal=U+002C group=U+202F
        'fr-gp' => ',| |33', // fr-GP · #,##0.### · decimal=U+002C group=U+202F
        'fr-gq' => ',| |33', // fr-GQ · #,##0.### · decimal=U+002C group=U+202F
        'fr-ht' => ',| |33', // fr-HT · #,##0.### · decimal=U+002C group=U+202F
        'fr-km' => ',| |33', // fr-KM · #,##0.### · decimal=U+002C group=U+202F
        'fr-lu' => ',|.|33', // fr-LU · #,##0.### · decimal=U+002C group=U+002E
        'fr-ma' => ',|.|33', // fr-MA · #,##0.### · decimal=U+002C group=U+002E
        'fr-mc' => ',| |33', // fr-MC · #,##0.### · decimal=U+002C group=U+202F
        'fr-mf' => ',| |33', // fr-MF · #,##0.### · decimal=U+002C group=U+202F
        'fr-mg' => ',| |33', // fr-MG · #,##0.### · decimal=U+002C group=U+202F
        'fr-ml' => ',| |33', // fr-ML · #,##0.### · decimal=U+002C group=U+202F
        'fr-mq' => ',| |33', // fr-MQ · #,##0.### · decimal=U+002C group=U+202F
        'fr-mr' => ',| |33', // fr-MR · #,##0.### · decimal=U+002C group=U+202F
        'fr-mu' => ',| |33', // fr-MU · #,##0.### · decimal=U+002C group=U+202F
        'fr-nc' => ',| |33', // fr-NC · #,##0.### · decimal=U+002C group=U+202F
        'fr-ne' => ',| |33', // fr-NE · #,##0.### · decimal=U+002C group=U+202F
        'fr-pf' => ',| |33', // fr-PF · #,##0.### · decimal=U+002C group=U+202F
        'fr-pm' => ',| |33', // fr-PM · #,##0.### · decimal=U+002C group=U+202F
        'fr-re' => ',| |33', // fr-RE · #,##0.### · decimal=U+002C group=U+202F
        'fr-rw' => '.|,|33', // fr-RW · #,##0.### · decimal=U+002E group=U+002C
        'fr-sc' => ',| |33', // fr-SC · #,##0.### · decimal=U+002C group=U+202F
        'fr-sn' => ',| |33', // fr-SN · #,##0.### · decimal=U+002C group=U+202F
        'fr-sy' => ',| |33', // fr-SY · #,##0.### · decimal=U+002C group=U+202F
        'fr-td' => ',| |33', // fr-TD · #,##0.### · decimal=U+002C group=U+202F
        'fr-tg' => ',| |33', // fr-TG · #,##0.### · decimal=U+002C group=U+202F
        'fr-tn' => ',| |33', // fr-TN · #,##0.### · decimal=U+002C group=U+202F
        'fr-vu' => ',| |33', // fr-VU · #,##0.### · decimal=U+002C group=U+202F
        'fr-wf' => ',| |33', // fr-WF · #,##0.### · decimal=U+002C group=U+202F
        'fr-yt' => ',| |33', // fr-YT · #,##0.### · decimal=U+002C group=U+202F
        'fur' => ',|.|33', // fur · #,##0.### · decimal=U+002C group=U+002E
        'fy' => ',|.|33', // fy · #,##0.### · decimal=U+002C group=U+002E
        'ga' => '.|,|33', // ga · #,##0.### · decimal=U+002E group=U+002C
        'ga-gb' => '.|,|33', // ga-GB · #,##0.### · decimal=U+002E group=U+002C
        'gaa' => '.|,|33', // gaa · #,##0.### · decimal=U+002E group=U+002C
        'gd' => '.|,|33', // gd · #,##0.### · decimal=U+002E group=U+002C
        'gl' => ',| |33', // gl · #,##0.### · decimal=U+002C group=U+00A0
        'gsw' => '.|\'|33', // gsw · #,##0.### · decimal=U+002E group=U+0027
        'gsw-fr' => '.|\'|33', // gsw-FR · #,##0.### · decimal=U+002E group=U+0027
        'gsw-li' => '.|\'|33', // gsw-LI · #,##0.### · decimal=U+002E group=U+0027
        'gu' => '.|,|32', // gu · #,##,##0.### · decimal=U+002E group=U+002C
        'guz' => '.|,|33', // guz · #,##0.### · decimal=U+002E group=U+002C
        'gv' => '.|,|33', // gv · #,##0.### · decimal=U+002E group=U+002C
        'ha' => '.|,|33', // ha · #,##0.### · decimal=U+002E group=U+002C
        'ha-gh' => '.|,|33', // ha-GH · #,##0.### · decimal=U+002E group=U+002C
        'ha-ne' => '.|,|33', // ha-NE · #,##0.### · decimal=U+002E group=U+002C
        'haw' => '.|,|33', // haw · #,##0.### · decimal=U+002E group=U+002C
        'he' => '.|,|33', // he · #,##0.### · decimal=U+002E group=U+002C
        'hi' => '.|,|32', // hi · #,##,##0.### · decimal=U+002E group=U+002C
        'hi-latn' => '.|,|32', // hi-Latn · #,##,##0.### · decimal=U+002E group=U+002C
        'hr' => ',|.|33', // hr · #,##0.### · decimal=U+002C group=U+002E
        'hr-ba' => ',|.|33', // hr-BA · #,##0.### · decimal=U+002C group=U+002E
        'hsb' => ',|.|33', // hsb · #,##0.### · decimal=U+002C group=U+002E
        'hu' => ',| |33', // hu · #,##0.### · decimal=U+002C group=U+00A0
        'hy' => ',| |33', // hy · #,##0.### · decimal=U+002C group=U+00A0
        'ia' => ',|.|33', // ia · #,##0.### · decimal=U+002C group=U+002E
        'id' => ',|.|33', // id · #,##0.### · decimal=U+002C group=U+002E
        'ie' => ',| |33', // ie · #,##0.### · decimal=U+002C group=U+00A0
        'ig' => '.|,|33', // ig · #,##0.### · decimal=U+002E group=U+002C
        'ii' => '.|,|33', // ii · #,##0.### · decimal=U+002E group=U+002C
        'is' => ',|.|33', // is · #,##0.### · decimal=U+002C group=U+002E
        'it' => ',|.|33', // it · #,##0.### · decimal=U+002C group=U+002E
        'it-ch' => '.|\'|33', // it-CH · #,##0.### · decimal=U+002E group=U+0027
        'it-sm' => ',|.|33', // it-SM · #,##0.### · decimal=U+002C group=U+002E
        'it-va' => ',|.|33', // it-VA · #,##0.### · decimal=U+002C group=U+002E
        'ja' => '.|,|33', // ja · #,##0.### · decimal=U+002E group=U+002C
        'jgo' => ',|.|33', // jgo · #,##0.### · decimal=U+002C group=U+002E
        'jmc' => '.|,|33', // jmc · #,##0.### · decimal=U+002E group=U+002C
        'jv' => ',|.|33', // jv · #,##0.### · decimal=U+002C group=U+002E
        'ka' => ',| |33', // ka · #,##0.### · decimal=U+002C group=U+00A0
        'kab' => ',| |33', // kab · #,##0.### · decimal=U+002C group=U+00A0
        'kam' => '.|,|33', // kam · #,##0.### · decimal=U+002E group=U+002C
        'kbd' => ',| |33', // kbd · #,##0.### · decimal=U+002C group=U+00A0
        'kbd-tr' => ',| |33', // kbd-TR · #,##0.### · decimal=U+002C group=U+00A0
        'kde' => '.|,|33', // kde · #,##0.### · decimal=U+002E group=U+002C
        'kea' => ',| |33', // kea · #,##0.### · decimal=U+002C group=U+00A0
        'kek' => '.|,|33', // kek · #,##0.### · decimal=U+002E group=U+002C
        'kgp' => ',|.|33', // kgp · #,##0.### · decimal=U+002C group=U+002E
        'khq' => '.| |33', // khq · #,##0.### · decimal=U+002E group=U+00A0
        'ki' => '.|,|33', // ki · #,##0.### · decimal=U+002E group=U+002C
        'kk' => ',| |33', // kk · #,##0.### · decimal=U+002C group=U+00A0
        'kk-arab' => '.| |33', // kk-Arab · #,##0.### · decimal=U+002E group=U+00A0
        'kk-cyrl' => ',| |33', // kk-Cyrl · #,##0.### · decimal=U+002C group=U+00A0
        'kk-kz' => ',| |33', // kk-KZ · #,##0.### · decimal=U+002C group=U+00A0
        'kkj' => ',|.|33', // kkj · #,##0.### · decimal=U+002C group=U+002E
        'kl' => ',|.|33', // kl · #,##0.### · decimal=U+002C group=U+002E
        'kln' => '.|,|33', // kln · #,##0.### · decimal=U+002E group=U+002C
        'km' => '.|,|33', // km · #,##0.### · decimal=U+002E group=U+002C
        'kn' => '.|,|33', // kn · #,##0.### · decimal=U+002E group=U+002C
        'ko' => '.|,|33', // ko · #,##0.### · decimal=U+002E group=U+002C
        'ko-cn' => '.|,|33', // ko-CN · #,##0.### · decimal=U+002E group=U+002C
        'ko-kp' => '.|,|33', // ko-KP · #,##0.### · decimal=U+002E group=U+002C
        'kok' => '.|,|32', // kok · #,##,##0.### · decimal=U+002E group=U+002C
        'kok-deva' => '.|,|32', // kok-Deva · #,##,##0.### · decimal=U+002E group=U+002C
        'kok-latn' => '.|,|32', // kok-Latn · #,##,##0.### · decimal=U+002E group=U+002C
        'ks' => '.|،|33', // ks · #,##0.### · decimal=U+002E group=U+060C
        'ks-arab' => '.|،|33', // ks-Arab · #,##0.### · decimal=U+002E group=U+060C
        'ks-deva' => '.|,|33', // ks-Deva · #,##0.### · decimal=U+002E group=U+002C
        'ksb' => '.|,|33', // ksb · #,##0.### · decimal=U+002E group=U+002C
        'ksf' => ',| |33', // ksf · #,##0.### · decimal=U+002C group=U+00A0
        'ksh' => ',| |33', // ksh · #,##0.### · decimal=U+002C group=U+00A0
        'ku' => ',|.|33', // ku · #,##0.### · decimal=U+002C group=U+002E
        'ku-latn' => ',|.|33', // ku-Latn · #,##0.### · decimal=U+002C group=U+002E
        'ku-latn-iq' => ',|.|33', // ku-Latn-IQ · #,##0.### · decimal=U+002C group=U+002E
        'ku-latn-sy' => ',|.|33', // ku-Latn-SY · #,##0.### · decimal=U+002C group=U+002E
        'ku-tr' => ',|.|33', // ku-TR · #,##0.### · decimal=U+002C group=U+002E
        'kw' => '.|,|33', // kw · #,##0.### · decimal=U+002E group=U+002C
        'kxv' => '.|,|32', // kxv · #,##,##0.### · decimal=U+002E group=U+002C
        'kxv-deva' => '.|,|32', // kxv-Deva · #,##,##0.### · decimal=U+002E group=U+002C
        'kxv-latn' => '.|,|32', // kxv-Latn · #,##,##0.### · decimal=U+002E group=U+002C
        'kxv-orya' => '.|,|32', // kxv-Orya · #,##,##0.### · decimal=U+002E group=U+002C
        'kxv-telu' => '.|,|32', // kxv-Telu · #,##,##0.### · decimal=U+002E group=U+002C
        'ky' => ',| |33', // ky · #,##0.### · decimal=U+002C group=U+00A0
        'lag' => '.|,|33', // lag · #,##0.### · decimal=U+002E group=U+002C
        'lb' => ',|.|33', // lb · #,##0.### · decimal=U+002C group=U+002E
        'lg' => '.|,|33', // lg · #,##0.### · decimal=U+002E group=U+002C
        'lij' => ',|.|33', // lij · #,##0.### · decimal=U+002C group=U+002E
        'lkt' => '.|,|33', // lkt · #,##0.### · decimal=U+002E group=U+002C
        'lld' => ',|.|33', // lld · #,##0.### · decimal=U+002C group=U+002E
        'lmo' => ',|\'|33', // lmo · #,##0.### · decimal=U+002C group=U+0027
        'ln' => ',|.|33', // ln · #,##0.### · decimal=U+002C group=U+002E
        'ln-ao' => ',|.|33', // ln-AO · #,##0.### · decimal=U+002C group=U+002E
        'ln-cf' => ',|.|33', // ln-CF · #,##0.### · decimal=U+002C group=U+002E
        'ln-cg' => ',|.|33', // ln-CG · #,##0.### · decimal=U+002C group=U+002E
        'lo' => ',|.|33', // lo · #,##0.### · decimal=U+002C group=U+002E
        'lrc' => '.|,|33', // lrc · #,##0.### · decimal=U+002E group=U+002C
        'lrc-iq' => '.|,|33', // lrc-IQ · #,##0.### · decimal=U+002E group=U+002C
        'lt' => ',| |33', // lt · #,##0.### · decimal=U+002C group=U+00A0
        'lu' => ',|.|33', // lu · #,##0.### · decimal=U+002C group=U+002E
        'luo' => '.|,|33', // luo · #,##0.### · decimal=U+002E group=U+002C
        'luy' => '.|,|33', // luy · #,##0.### · decimal=U+002E group=U+002C
        'lv' => ',| |33', // lv · #,##0.### · decimal=U+002C group=U+00A0
        'mai' => '.|,|33', // mai · #,##0.### · decimal=U+002E group=U+002C
        'mas' => '.|,|33', // mas · #,##0.### · decimal=U+002E group=U+002C
        'mas-tz' => '.|,|33', // mas-TZ · #,##0.### · decimal=U+002E group=U+002C
        'mer' => '.|,|33', // mer · #,##0.### · decimal=U+002E group=U+002C
        'mfe' => '.| |33', // mfe · #,##0.### · decimal=U+002E group=U+00A0
        'mg' => '.|,|33', // mg · #,##0.### · decimal=U+002E group=U+002C
        'mgh' => ',|.|33', // mgh · #,##0.### · decimal=U+002C group=U+002E
        'mgo' => '.|,|33', // mgo · #,##0.### · decimal=U+002E group=U+002C
        'mi' => '.|,|33', // mi · #,##0.### · decimal=U+002E group=U+002C
        'mk' => ',|.|33', // mk · #,##0.### · decimal=U+002C group=U+002E
        'ml' => '.|,|32', // ml · #,##,##0.### · decimal=U+002E group=U+002C
        'mn' => '.|,|33', // mn · #,##0.### · decimal=U+002E group=U+002C
        'mni' => '.|,|33', // mni · #,##0.### · decimal=U+002E group=U+002C
        'mni-beng' => '.|,|33', // mni-Beng · #,##0.### · decimal=U+002E group=U+002C
        'mr' => '.|,|32', // mr · #,##,##0.### · decimal=U+002E group=U+002C
        'ms' => '.|,|33', // ms · #,##0.### · decimal=U+002E group=U+002C
        'ms-bn' => ',|.|33', // ms-BN · #,##0.### · decimal=U+002C group=U+002E
        'ms-id' => ',|.|33', // ms-ID · #,##0.### · decimal=U+002C group=U+002E
        'ms-sg' => '.|,|33', // ms-SG · #,##0.### · decimal=U+002E group=U+002C
        'mt' => '.|,|33', // mt · #,##0.### · decimal=U+002E group=U+002C
        'mua' => ',|.|33', // mua · #,##0.### · decimal=U+002C group=U+002E
        'my' => '.|,|33', // my · #,##0.### · decimal=U+002E group=U+002C
        'mzn' => '.|,|33', // mzn · #,##0.### · decimal=U+002E group=U+002C
        'naq' => '.|,|33', // naq · #,##0.### · decimal=U+002E group=U+002C
        'nb' => ',| |33', // nb · #,##0.### · decimal=U+002C group=U+00A0
        'nb-sj' => ',| |33', // nb-SJ · #,##0.### · decimal=U+002C group=U+00A0
        'nd' => '.|,|33', // nd · #,##0.### · decimal=U+002E group=U+002C
        'nds' => ',|.|33', // nds · #,##0.### · decimal=U+002C group=U+002E
        'nds-nl' => ',|.|33', // nds-NL · #,##0.### · decimal=U+002C group=U+002E
        'ne' => '.|,|32', // ne · #,##,##0.### · decimal=U+002E group=U+002C
        'ne-in' => '.|,|32', // ne-IN · #,##,##0.### · decimal=U+002E group=U+002C
        'nl' => ',|.|33', // nl · #,##0.### · decimal=U+002C group=U+002E
        'nl-aw' => ',|.|33', // nl-AW · #,##0.### · decimal=U+002C group=U+002E
        'nl-be' => ',|.|33', // nl-BE · #,##0.### · decimal=U+002C group=U+002E
        'nl-bq' => ',|.|33', // nl-BQ · #,##0.### · decimal=U+002C group=U+002E
        'nl-cw' => ',|.|33', // nl-CW · #,##0.### · decimal=U+002C group=U+002E
        'nl-sr' => ',|.|33', // nl-SR · #,##0.### · decimal=U+002C group=U+002E
        'nl-sx' => ',|.|33', // nl-SX · #,##0.### · decimal=U+002C group=U+002E
        'nmg' => ',| |33', // nmg · #,##0.### · decimal=U+002C group=U+00A0
        'nn' => ',| |33', // nn · #,##0.### · decimal=U+002C group=U+00A0
        'nnh' => ',|.|33', // nnh · #,##0.### · decimal=U+002C group=U+002E
        'no' => ',| |33', // no · #,##0.### · decimal=U+002C group=U+00A0
        'nqo' => '.|،|33', // nqo · #,##0.### · decimal=U+002E group=U+060C
        'nso' => '.|,|33', // nso · #,##0.### · decimal=U+002E group=U+002C
        'nus' => '.|,|33', // nus · #,##0.### · decimal=U+002E group=U+002C
        'nyn' => '.|,|33', // nyn · #,##0.### · decimal=U+002E group=U+002C
        'oc' => ',| |33', // oc · #,##0.### · decimal=U+002C group=U+00A0
        'oc-es' => ',| |33', // oc-ES · #,##0.### · decimal=U+002C group=U+00A0
        'om' => '.|,|33', // om · #,##0.### · decimal=U+002E group=U+002C
        'om-ke' => '.|,|33', // om-KE · #,##0.### · decimal=U+002E group=U+002C
        'or' => '.|,|32', // or · #,##,##0.### · decimal=U+002E group=U+002C
        'os' => ',| |33', // os · #,##0.### · decimal=U+002C group=U+00A0
        'os-ru' => ',| |33', // os-RU · #,##0.### · decimal=U+002C group=U+00A0
        'pa' => '.|,|32', // pa · #,##,##0.### · decimal=U+002E group=U+002C
        'pa-arab' => '.|,|33', // pa-Arab · #,##0.### · decimal=U+002E group=U+002C
        'pa-guru' => '.|,|32', // pa-Guru · #,##,##0.### · decimal=U+002E group=U+002C
        'pcm' => '.|,|33', // pcm · #,##0.### · decimal=U+002E group=U+002C
        'pl' => ',| |33', // pl · #,##0.### · decimal=U+002C group=U+00A0
        'pms' => ',|.|33', // pms · #,##0.### · decimal=U+002C group=U+002E
        'prg' => ',| |33', // prg · #,##0.### · decimal=U+002C group=U+00A0
        'ps' => ',|.|33', // ps · #,##0.### · decimal=U+002C group=U+002E
        'ps-pk' => ',|.|33', // ps-PK · #,##0.### · decimal=U+002C group=U+002E
        'pt' => ',|.|33', // pt · #,##0.### · decimal=U+002C group=U+002E
        'pt-ao' => ',| |33', // pt-AO · #,##0.### · decimal=U+002C group=U+00A0
        'pt-ch' => ',| |33', // pt-CH · #,##0.### · decimal=U+002C group=U+00A0
        'pt-cv' => ',| |33', // pt-CV · #,##0.### · decimal=U+002C group=U+00A0
        'pt-gq' => ',| |33', // pt-GQ · #,##0.### · decimal=U+002C group=U+00A0
        'pt-gw' => ',| |33', // pt-GW · #,##0.### · decimal=U+002C group=U+00A0
        'pt-lu' => ',| |33', // pt-LU · #,##0.### · decimal=U+002C group=U+00A0
        'pt-mo' => ',| |33', // pt-MO · #,##0.### · decimal=U+002C group=U+00A0
        'pt-mz' => ',| |33', // pt-MZ · #,##0.### · decimal=U+002C group=U+00A0
        'pt-pt' => ',| |33', // pt-PT · #,##0.### · decimal=U+002C group=U+00A0
        'pt-st' => ',| |33', // pt-ST · #,##0.### · decimal=U+002C group=U+00A0
        'pt-tl' => ',| |33', // pt-TL · #,##0.### · decimal=U+002C group=U+00A0
        'qu' => '.|,|33', // qu · #,##0.### · decimal=U+002E group=U+002C
        'qu-bo' => ',|.|33', // qu-BO · #,##0.### · decimal=U+002C group=U+002E
        'qu-ec' => '.|,|33', // qu-EC · #,##0.### · decimal=U+002E group=U+002C
        'quc' => '.|,|33', // quc · #,##0.### · decimal=U+002E group=U+002C
        'raj' => '.|,|33', // raj · #,##0.### · decimal=U+002E group=U+002C
        'rm' => ',| |33', // rm · #,##0.### · decimal=U+002C group=U+202F
        'rn' => ',|.|33', // rn · #,##0.### · decimal=U+002C group=U+002E
        'ro' => ',|.|33', // ro · #,##0.### · decimal=U+002C group=U+002E
        'ro-md' => ',|.|33', // ro-MD · #,##0.### · decimal=U+002C group=U+002E
        'rof' => '.|,|33', // rof · #,##0.### · decimal=U+002E group=U+002C
        'ru' => ',| |33', // ru · #,##0.### · decimal=U+002C group=U+00A0
        'ru-by' => ',| |33', // ru-BY · #,##0.### · decimal=U+002C group=U+00A0
        'ru-kg' => ',| |33', // ru-KG · #,##0.### · decimal=U+002C group=U+00A0
        'ru-kz' => ',| |33', // ru-KZ · #,##0.### · decimal=U+002C group=U+00A0
        'ru-md' => ',| |33', // ru-MD · #,##0.### · decimal=U+002C group=U+00A0
        'ru-ua' => ',| |33', // ru-UA · #,##0.### · decimal=U+002C group=U+00A0
        'rw' => ',|.|33', // rw · #,##0.### · decimal=U+002C group=U+002E
        'rwk' => '.|,|33', // rwk · #,##0.### · decimal=U+002E group=U+002C
        'sa' => '.|,|32', // sa · #,##,##0.### · decimal=U+002E group=U+002C
        'sah' => ',| |33', // sah · #,##0.### · decimal=U+002C group=U+00A0
        'saq' => '.|,|33', // saq · #,##0.### · decimal=U+002E group=U+002C
        'sat' => '.|,|33', // sat · #,##0.### · decimal=U+002E group=U+002C
        'sat-olck' => '.|,|33', // sat-Olck · #,##0.### · decimal=U+002E group=U+002C
        'sbp' => '.|,|33', // sbp · #,##0.### · decimal=U+002E group=U+002C
        'sc' => ',|.|33', // sc · #,##0.### · decimal=U+002C group=U+002E
        'scn' => ',|.|33', // scn · #,##0.### · decimal=U+002C group=U+002E
        'sd' => '.|,|33', // sd · #,##0.### · decimal=U+002E group=U+002C
        'sd-arab' => '.|,|33', // sd-Arab · #,##0.### · decimal=U+002E group=U+002C
        'sd-deva' => '.|,|33', // sd-Deva · #,##0.### · decimal=U+002E group=U+002C
        'se' => ',| |33', // se · #,##0.### · decimal=U+002C group=U+00A0
        'se-fi' => ',| |33', // se-FI · #,##0.### · decimal=U+002C group=U+00A0
        'se-se' => ',| |33', // se-SE · #,##0.### · decimal=U+002C group=U+00A0
        'seh' => ',|.|33', // seh · #,##0.### · decimal=U+002C group=U+002E
        'ses' => '.| |33', // ses · #,##0.### · decimal=U+002E group=U+00A0
        'sg' => ',|.|33', // sg · #,##0.### · decimal=U+002C group=U+002E
        'shi' => ',| |33', // shi · #,##0.### · decimal=U+002C group=U+00A0
        'shi-latn' => ',| |33', // shi-Latn · #,##0.### · decimal=U+002C group=U+00A0
        'shi-tfng' => ',| |33', // shi-Tfng · #,##0.### · decimal=U+002C group=U+00A0
        'shn' => '.|,|33', // shn · #,##0.### · decimal=U+002E group=U+002C
        'shn-th' => '.|,|33', // shn-TH · #,##0.### · decimal=U+002E group=U+002C
        'si' => '.|,|33', // si · #,##0.### · decimal=U+002E group=U+002C
        'sk' => ',| |33', // sk · #,##0.### · decimal=U+002C group=U+00A0
        'sl' => ',|.|33', // sl · #,##0.### · decimal=U+002C group=U+002E
        'smn' => ',| |33', // smn · #,##0.### · decimal=U+002C group=U+00A0
        'sn' => '.|,|33', // sn · #,##0.### · decimal=U+002E group=U+002C
        'so' => '.|,|33', // so · #,##0.### · decimal=U+002E group=U+002C
        'so-dj' => '.|,|33', // so-DJ · #,##0.### · decimal=U+002E group=U+002C
        'so-et' => '.|,|33', // so-ET · #,##0.### · decimal=U+002E group=U+002C
        'so-ke' => '.|,|33', // so-KE · #,##0.### · decimal=U+002E group=U+002C
        'sq' => ',| |33', // sq · #,##0.### · decimal=U+002C group=U+00A0
        'sq-mk' => ',| |33', // sq-MK · #,##0.### · decimal=U+002C group=U+00A0
        'sq-xk' => ',| |33', // sq-XK · #,##0.### · decimal=U+002C group=U+00A0
        'sr' => ',|.|33', // sr · #,##0.### · decimal=U+002C group=U+002E
        'sr-cyrl' => ',|.|33', // sr-Cyrl · #,##0.### · decimal=U+002C group=U+002E
        'sr-cyrl-ba' => ',|.|33', // sr-Cyrl-BA · #,##0.### · decimal=U+002C group=U+002E
        'sr-cyrl-me' => ',|.|33', // sr-Cyrl-ME · #,##0.### · decimal=U+002C group=U+002E
        'sr-cyrl-xk' => ',|.|33', // sr-Cyrl-XK · #,##0.### · decimal=U+002C group=U+002E
        'sr-latn' => ',|.|33', // sr-Latn · #,##0.### · decimal=U+002C group=U+002E
        'sr-latn-ba' => ',|.|33', // sr-Latn-BA · #,##0.### · decimal=U+002C group=U+002E
        'sr-latn-me' => ',|.|33', // sr-Latn-ME · #,##0.### · decimal=U+002C group=U+002E
        'sr-latn-xk' => ',|.|33', // sr-Latn-XK · #,##0.### · decimal=U+002C group=U+002E
        'st' => '.|,|33', // st · #,##0.### · decimal=U+002E group=U+002C
        'st-ls' => '.|,|33', // st-LS · #,##0.### · decimal=U+002E group=U+002C
        'su' => ',|.|33', // su · #,##0.### · decimal=U+002C group=U+002E
        'su-latn' => ',|.|33', // su-Latn · #,##0.### · decimal=U+002C group=U+002E
        'suz-sunu' => '.|,|33', // suz-Sunu · #,##0.### · decimal=U+002E group=U+002C
        'sv' => ',| |33', // sv · #,##0.### · decimal=U+002C group=U+00A0
        'sv-ax' => ',| |33', // sv-AX · #,##0.### · decimal=U+002C group=U+00A0
        'sv-fi' => ',| |33', // sv-FI · #,##0.### · decimal=U+002C group=U+00A0
        'sw' => '.|,|33', // sw · #,##0.### · decimal=U+002E group=U+002C
        'sw-cd' => ',|.|33', // sw-CD · #,##0.### · decimal=U+002C group=U+002E
        'sw-ke' => '.|,|33', // sw-KE · #,##0.### · decimal=U+002E group=U+002C
        'sw-ug' => '.|,|33', // sw-UG · #,##0.### · decimal=U+002E group=U+002C
        'syr' => '.|,|33', // syr · #,##0.### · decimal=U+002E group=U+002C
        'syr-sy' => '.|,|33', // syr-SY · #,##0.### · decimal=U+002E group=U+002C
        'szl' => ',| |33', // szl · #,##0.### · decimal=U+002C group=U+00A0
        'ta' => '.|,|32', // ta · #,##,##0.### · decimal=U+002E group=U+002C
        'ta-lk' => '.|,|32', // ta-LK · #,##,##0.### · decimal=U+002E group=U+002C
        'ta-my' => '.|,|33', // ta-MY · #,##0.### · decimal=U+002E group=U+002C
        'ta-sg' => '.|,|33', // ta-SG · #,##0.### · decimal=U+002E group=U+002C
        'te' => '.|,|32', // te · #,##,##0.### · decimal=U+002E group=U+002C
        'teo' => '.|,|33', // teo · #,##0.### · decimal=U+002E group=U+002C
        'teo-ke' => '.|,|33', // teo-KE · #,##0.### · decimal=U+002E group=U+002C
        'tg' => ',| |33', // tg · #,##0.### · decimal=U+002C group=U+00A0
        'th' => '.|,|33', // th · #,##0.### · decimal=U+002E group=U+002C
        'ti' => '.|,|33', // ti · #,##0.### · decimal=U+002E group=U+002C
        'ti-er' => '.|,|33', // ti-ER · #,##0.### · decimal=U+002E group=U+002C
        'tk' => ',| |33', // tk · #,##0.### · decimal=U+002C group=U+00A0
        'tn' => '.|,|33', // tn · #,##0.### · decimal=U+002E group=U+002C
        'tn-bw' => '.|,|33', // tn-BW · #,##0.### · decimal=U+002E group=U+002C
        'to' => '.| |33', // to · #,##0.### · decimal=U+002E group=U+00A0
        'tok' => ',| |22', // tok · #,#0.### · decimal=U+002C group=U+00A0
        'tr' => ',|.|33', // tr · #,##0.### · decimal=U+002C group=U+002E
        'tr-cy' => ',|.|33', // tr-CY · #,##0.### · decimal=U+002C group=U+002E
        'tt' => ',| |33', // tt · #,##0.### · decimal=U+002C group=U+00A0
        'twq' => '.| |33', // twq · #,##0.### · decimal=U+002E group=U+00A0
        'tyv' => '.| |33', // tyv · #,##0.### · decimal=U+002E group=U+00A0
        'tzm' => ',| |33', // tzm · #,##0.### · decimal=U+002C group=U+00A0
        'ug' => '.|,|33', // ug · #,##0.### · decimal=U+002E group=U+002C
        'uk' => ',| |33', // uk · #,##0.### · decimal=U+002C group=U+00A0
        'und' => '.|,|33', // und · #,##0.### · decimal=U+002E group=U+002C
        'ur' => '.|,|33', // ur · #,##0.### · decimal=U+002E group=U+002C
        'ur-in' => '.|,|33', // ur-IN · #,##0.### · decimal=U+002E group=U+002C
        'uz' => ',| |33', // uz · #,##0.### · decimal=U+002C group=U+00A0
        'uz-arab' => ',|.|33', // uz-Arab · #,##0.### · decimal=U+002C group=U+002E
        'uz-cyrl' => ',| |33', // uz-Cyrl · #,##0.### · decimal=U+002C group=U+00A0
        'uz-latn' => ',| |33', // uz-Latn · #,##0.### · decimal=U+002C group=U+00A0
        'vai' => '.|,|33', // vai · #,##0.### · decimal=U+002E group=U+002C
        'vai-latn' => '.|,|33', // vai-Latn · #,##0.### · decimal=U+002E group=U+002C
        'vai-vaii' => '.|,|33', // vai-Vaii · #,##0.### · decimal=U+002E group=U+002C
        'vec' => ',| |33', // vec · #,##0.### · decimal=U+002C group=U+202F
        'vi' => ',|.|33', // vi · #,##0.### · decimal=U+002C group=U+002E
        'vmw' => ',|.|33', // vmw · #,##0.### · decimal=U+002C group=U+002E
        'vun' => '.|,|33', // vun · #,##0.### · decimal=U+002E group=U+002C
        'wae' => ',|\'|33', // wae · #,##0.### · decimal=U+002C group=U+0027
        'wo' => ',|.|33', // wo · #,##0.### · decimal=U+002C group=U+002E
        'xh' => '.| |33', // xh · #,##0.### · decimal=U+002E group=U+00A0
        'xnr' => '.|,|32', // xnr · #,##,##0.### · decimal=U+002E group=U+002C
        'xog' => '.|,|33', // xog · #,##0.### · decimal=U+002E group=U+002C
        'yav' => ',| |33', // yav · #,##0.### · decimal=U+002C group=U+00A0
        'yi' => '.|,|33', // yi · #,##0.### · decimal=U+002E group=U+002C
        'yo' => '.|,|33', // yo · #,##0.### · decimal=U+002E group=U+002C
        'yo-bj' => '.|,|33', // yo-BJ · #,##0.### · decimal=U+002E group=U+002C
        'yrl' => ',|.|33', // yrl · #,##0.### · decimal=U+002C group=U+002E
        'yrl-co' => ',|.|33', // yrl-CO · #,##0.### · decimal=U+002C group=U+002E
        'yrl-ve' => ',|.|33', // yrl-VE · #,##0.### · decimal=U+002C group=U+002E
        'yue' => '.|,|33', // yue · #,##0.### · decimal=U+002E group=U+002C
        'yue-hans' => '.|,|33', // yue-Hans · #,##0.### · decimal=U+002E group=U+002C
        'yue-hant' => '.|,|33', // yue-Hant · #,##0.### · decimal=U+002E group=U+002C
        'yue-hant-cn' => '.|,|33', // yue-Hant-CN · #,##0.### · decimal=U+002E group=U+002C
        'yue-hant-mo' => '.|,|33', // yue-Hant-MO · #,##0.### · decimal=U+002E group=U+002C
        'za' => '.|,|33', // za · #,##0.### · decimal=U+002E group=U+002C
        'zgh' => ',| |33', // zgh · #,##0.### · decimal=U+002C group=U+00A0
        'zh' => '.|,|33', // zh · #,##0.### · decimal=U+002E group=U+002C
        'zh-hans' => '.|,|33', // zh-Hans · #,##0.### · decimal=U+002E group=U+002C
        'zh-hans-hk' => '.|,|33', // zh-Hans-HK · #,##0.### · decimal=U+002E group=U+002C
        'zh-hans-mo' => '.|,|33', // zh-Hans-MO · #,##0.### · decimal=U+002E group=U+002C
        'zh-hans-my' => '.|,|33', // zh-Hans-MY · #,##0.### · decimal=U+002E group=U+002C
        'zh-hans-sg' => '.|,|33', // zh-Hans-SG · #,##0.### · decimal=U+002E group=U+002C
        'zh-hant' => '.|,|33', // zh-Hant · #,##0.### · decimal=U+002E group=U+002C
        'zh-hant-hk' => '.|,|33', // zh-Hant-HK · #,##0.### · decimal=U+002E group=U+002C
        'zh-hant-mo' => '.|,|33', // zh-Hant-MO · #,##0.### · decimal=U+002E group=U+002C
        'zh-hant-my' => '.|,|33', // zh-Hant-MY · #,##0.### · decimal=U+002E group=U+002C
        'zu' => '.|,|33', // zu · #,##0.### · decimal=U+002E group=U+002C
    ];
}
