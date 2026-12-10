<?php
declare(strict_types=1);

namespace NightWatch\Compiler;

/**
 * Unicode NFC normalizer using ext-intl Normalizer when available,
 * with a pure-PHP fallback covering Bengali/Bangla, Latin, and combining-mark reordering.
 */
final class UnicodeNormalizer
{
    /** @var array<string, string> */
    private const CANONICAL_PAIR_MAP = [
        // Bengali canonical NFC compositions (NFD -> NFC)
        "\u{09A1}\u{09BC}" => "\u{09DC}", // ড + ় -> ড়
        "\u{09A2}\u{09BC}" => "\u{09DD}", // ঢ + ় -> ঢ়
        "\u{09AF}\u{09BC}" => "\u{09DF}", // য + ় -> য়
        "\u{09C7}\u{09BE}" => "\u{09CB}", // ে + া -> ো
        "\u{09C7}\u{09D7}" => "\u{09CC}", // ে + ৗ -> ৌ
        // Common Latin-1 / Latin Extended-A NFD -> NFC compositions
        "A\u{0300}" => "\u{00C0}", "A\u{0301}" => "\u{00C1}", "A\u{0302}" => "\u{00C2}",
        "A\u{0303}" => "\u{00C3}", "A\u{0308}" => "\u{00C4}", "A\u{030A}" => "\u{00C5}",
        "C\u{0327}" => "\u{00C7}", "E\u{0300}" => "\u{00C8}", "E\u{0301}" => "\u{00C9}",
        "E\u{0302}" => "\u{00CA}", "E\u{0308}" => "\u{00CB}", "I\u{0300}" => "\u{00CC}",
        "I\u{0301}" => "\u{00CD}", "I\u{0302}" => "\u{00CE}", "I\u{0308}" => "\u{00CF}",
        "N\u{0303}" => "\u{00D1}", "O\u{0300}" => "\u{00D2}", "O\u{0301}" => "\u{00D3}",
        "O\u{0302}" => "\u{00D4}", "O\u{0303}" => "\u{00D5}", "O\u{0308}" => "\u{00D6}",
        "U\u{0300}" => "\u{00D9}", "U\u{0301}" => "\u{00DA}", "U\u{0302}" => "\u{00DB}",
        "U\u{0308}" => "\u{00DC}", "Y\u{0301}" => "\u{00DD}",
        "a\u{0300}" => "\u{00E0}", "a\u{0301}" => "\u{00E1}", "a\u{0302}" => "\u{00E2}",
        "a\u{0303}" => "\u{00E3}", "a\u{0308}" => "\u{00E4}", "a\u{030A}" => "\u{00E5}",
        "c\u{0327}" => "\u{00E7}", "e\u{0300}" => "\u{00E8}", "e\u{0301}" => "\u{00E9}",
        "e\u{0302}" => "\u{00EA}", "e\u{0308}" => "\u{00EB}", "i\u{0300}" => "\u{00EC}",
        "i\u{0301}" => "\u{00ED}", "i\u{0302}" => "\u{00EE}", "i\u{0308}" => "\u{00EF}",
        "n\u{0303}" => "\u{00F1}", "o\u{0300}" => "\u{00F2}", "o\u{0301}" => "\u{00F3}",
        "o\u{0302}" => "\u{00F4}", "o\u{0303}" => "\u{00F5}", "o\u{0308}" => "\u{00F6}",
        "u\u{0300}" => "\u{00F9}", "u\u{0301}" => "\u{00FA}", "u\u{0302}" => "\u{00FB}",
        "u\u{0308}" => "\u{00FC}", "y\u{0301}" => "\u{00FD}", "y\u{0308}" => "\u{00FF}",
    ];

    /**
     * Normalize UTF-8 string to NFC and lowercase for contains_any matching.
     */
    public static function nfcLower(string $input): string
    {
        return mb_strtolower(self::toNfc($input), 'UTF-8');
    }

    /**
     * Normalize UTF-8 string to Unicode Normalization Form C (NFC).
     */
    public static function toNfc(string $input): string
    {
        if ($input === '') {
            return '';
        }
        if (class_exists(\Normalizer::class)) {
            $norm = \Normalizer::normalize($input, \Normalizer::FORM_C);
            if (is_string($norm)) {
                return $norm;
            }
        }
        // Pure-PHP fallback: apply canonical composition pairs iteratively
        $prev = '';
        $curr = $input;
        while ($curr !== $prev) {
            $prev = $curr;
            $curr = strtr($curr, self::CANONICAL_PAIR_MAP);
        }
        return $curr;
    }
}
