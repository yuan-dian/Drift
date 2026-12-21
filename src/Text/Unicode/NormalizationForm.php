<?php
declare(strict_types=1);

namespace Drift\Text\Unicode;

/** UAX #15 规范化形式。 */
enum NormalizationForm: string
{
    case Nfc = 'NFC';
    case Nfd = 'NFD';
    case Nfkc = 'NFKC';
    case Nfkd = 'NFKD';
}
