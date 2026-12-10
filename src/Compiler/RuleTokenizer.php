<?php
declare(strict_types=1);

namespace NightWatch\Compiler;

/**
 * Extracts double-quoted literals, separates outcome + stop flag from condition text,
 * and parses outcome fields per Rule Language §1.7.
 */
final class RuleTokenizer
{
    /**
     * @return array{
     *   condition_text: string,
     *   then: array{decision: string, reason: string, freeze: bool},
     *   stop: bool,
     *   quotes: array<int, string>
     * }
     * @throws CompilationFailedException
     */
    public static function splitRule(string $text): array
    {
        $quotes = [];
        $masked = self::maskQuotes($text, $quotes);
        $masked = trim(preg_replace('/\s+/u', ' ', $masked) ?? $masked);

        // Step 1: Extract stop flag (always present at end of rule text)
        [$withoutStop, $stop] = self::extractStopFlag($masked);

        // Step 2: Separate outcome clause and condition clause (outcome may be first or last)
        [$conditionText, $outcomeText] = self::separateConditionAndOutcome($withoutStop);

        $then = self::parseOutcome($outcomeText);

        return [
            'condition_text' => trim($conditionText),
            'then' => $then,
            'stop' => $stop,
            'quotes' => $quotes,
        ];
    }

    /**
     * Restore __Q#__ quote placeholders inside an arbitrary string (never needed for values, helpful for debug).
     *
     * @param array<int, string> $quotes
     */
    public static function maskQuotes(string $text, array &$quotes): string
    {
        $out = '';
        $len = strlen($text);
        $i = 0;
        while ($i < $len) {
            if ($text[$i] === '"') {
                $j = $i + 1;
                $buf = '';
                $closed = false;
                while ($j < $len) {
                    if ($text[$j] === '\\' && $j + 1 < $len) {
                        $buf .= $text[$j + 1];
                        $j += 2;
                        continue;
                    }
                    if ($text[$j] === '"') {
                        $closed = true;
                        $j++;
                        break;
                    }
                    $buf .= $text[$j];
                    $j++;
                }
                if (!$closed) {
                    throw new CompilationFailedException('Unclosed string literal in rule text');
                }
                $idx = count($quotes);
                $quotes[$idx] = $buf;
                $out .= ' __Q' . $idx . '__ ';
                $i = $j;
                continue;
            }
            $out .= $text[$i];
            $i++;
        }
        $collapsed = preg_replace('/\s+/u', ' ', trim($out)) ?? trim($out);
        return preg_replace('/\s+([,.;:])/u', '$1', $collapsed) ?? $collapsed;
    }

    /**
     * @return array{0: string, 1: bool}
     * @throws CompilationFailedException
     */
    private static function extractStopFlag(string $text): array
    {
        $stopPatterns = [
            '/[.,;\s]*(?:once (?:that|this|it) matches,?\s*|when (?:that|this|it) matches,?\s*|if so,?\s*|then\s+)?(?:and\s+)?(?:don\'t|do not)\s+check\s+any\s+(?:further|more|other)\s+rules\.?$/iu' => true,
            '/[.,;\s]*(?:once (?:that|this|it) matches,?\s*|when (?:that|this|it) matches,?\s*|if so,?\s*|then\s+)?(?:and\s+)?keep\s+checking\s+the\s+rest\.?$/iu' => false,
        ];

        foreach ($stopPatterns as $regex => $stopVal) {
            if (preg_match($regex, $text, $m, PREG_OFFSET_CAPTURE)) {
                $prefix = substr($text, 0, (int)$m[0][1]);
                return [trim($prefix, " \t\n\r\0\x0B.,;"), $stopVal];
            }
        }

        throw new CompilationFailedException('Missing stop directive in rule text: ' . $text);
    }

    /**
     * @return array{0: string, 1: string}
     * @throws CompilationFailedException
     */
    private static function separateConditionAndOutcome(string $text): array
    {
        // Case A: Outcome-first (starts with Approve/Hold/Decline)
        if (preg_match('/^(?:approve|hold|decline)\b/iu', $text)) {
            if (preg_match('/\b(whenever|when|if)\b/iu', $text, $m, PREG_OFFSET_CAPTURE)) {
                $pos = (int)$m[0][1];
                $outcome = trim(substr($text, 0, $pos), " \t\n\r\0\x0B,.;:");
                $cond = trim(substr($text, $pos + strlen($m[0][0])), " \t\n\r\0\x0B,.;:");
                return [$cond, $outcome];
            }
            throw new CompilationFailedException('Outcome-first rule missing when/if condition separator');
        }

        // Case B: Condition-first starting with If / When / Whenever
        $stripped = preg_replace('/^(?:if|whenever|when)\s+/iu', '', $text) ?? $text;

        // Split on ", then <outcome>" or " then <outcome>" or trailing ", <decision> it ..."
        if (preg_match('/[,;.]?\s+\bthen\b\s+((?:approve|hold|decline)\b.+)$/iu', $stripped, $m, PREG_OFFSET_CAPTURE)) {
            $pos = (int)$m[0][1];
            $cond = trim(substr($stripped, 0, $pos), " \t\n\r\0\x0B,.;:");
            $outcome = trim($m[1][0], " \t\n\r\0\x0B,.;:");
            return [$cond, $outcome];
        }

        if (preg_match('/[,;.]\s*((?:approve|hold|decline)\s+(?:(?:it|the\s+(?:event|transaction|transfer|payment))\s+)?(?:for\s+the\s+analysts\s+)?(?:as|with)\b.+)$/iu', $stripped, $m, PREG_OFFSET_CAPTURE)) {
            $pos = (int)$m[0][1];
            $cond = trim(substr($stripped, 0, $pos), " \t\n\r\0\x0B,.;:");
            $outcome = trim($m[1][0], " \t\n\r\0\x0B,.;:");
            return [$cond, $outcome];
        }

        if (preg_match('/[.;]\s*((?:approve|hold|decline)\b.+)$/iu', $stripped, $m, PREG_OFFSET_CAPTURE)) {
            $pos = (int)$m[0][1];
            $cond = trim(substr($stripped, 0, $pos), " \t\n\r\0\x0B,.;:");
            $outcome = trim($m[1][0], " \t\n\r\0\x0B,.;:");
            return [$cond, $outcome];
        }

        throw new CompilationFailedException('Could not separate condition and outcome in rule: ' . $text);
    }

    /**
     * @return array{decision: string, reason: string, freeze: bool}
     * @throws CompilationFailedException
     */
    private static function parseOutcome(string $outcomeText): array
    {
        $lower = strtolower($outcomeText);

        if (preg_match('/\bdecline\b/i', $lower)) {
            $decision = 'DECLINE';
        } elseif (preg_match('/\bhold\b/i', $lower)) {
            $decision = 'HOLD';
        } elseif (preg_match('/\bapprove\b/i', $lower)) {
            $decision = 'APPROVE';
        } else {
            throw new CompilationFailedException('Missing valid decision in outcome: ' . $outcomeText);
        }

        $reasonMap = [
            'account takeover' => 'ACCOUNT_TAKEOVER',
            'mule activity' => 'MULE_ACTIVITY',
            'social engineering scam' => 'SOCIAL_ENGINEERING_SCAM',
            'card testing' => 'CARD_TESTING',
            'dormant reactivation' => 'DORMANT_REACTIVATION',
            'no fraud reason' => 'NONE',
        ];
        $reason = null;
        foreach ($reasonMap as $phrase => $code) {
            if (str_contains($lower, $phrase)) {
                $reason = $code;
                break;
            }
        }
        if ($reason === null) {
            throw new CompilationFailedException('Missing valid reason in outcome: ' . $outcomeText);
        }

        $freeze = ($decision === 'DECLINE') && (bool)preg_match('/\bfreeze\s+the\s+account\b/i', $lower);

        return [
            'decision' => $decision,
            'reason' => $reason,
            'freeze' => $freeze,
        ];
    }
}
