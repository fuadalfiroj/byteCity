<?php
declare(strict_types=1);

namespace NightWatch\Compiler;

/**
 * Recursive-descent parser turning normalized rule condition text into AST nodes
 * matching Rule Language §1.1 & §1.7.
 */
final class ConditionParser
{
    /** @var array<int, string> */
    private array $quotes = [];

    /** @var array<int, string> */
    private array $parens = [];

    /** @var array<int, array<int, mixed>> */
    private array $lists = [];

    private string $src = '';
    private int $pos = 0;
    private int $len = 0;

    /**
     * @param array<int, string> $quotes
     * @return array<string, mixed>
     * @throws CompilationFailedException
     */
    public function parse(string $conditionText, array $quotes): array
    {
        $this->quotes = $quotes;
        $this->parens = [];
        $this->lists = [];

        $prep = $this->preprocess($conditionText);
        $this->src = trim($prep);
        $this->pos = 0;
        $this->len = strlen($this->src);

        if ($this->src === '') {
            throw new CompilationFailedException('Empty condition text');
        }

        $ast = $this->parseTopLevel();
        $this->skipSeparators();
        if ($this->pos < $this->len) {
            throw new CompilationFailedException('Unexpected trailing condition text: ' . substr($this->src, $this->pos));
        }

        return $ast;
    }

    private function preprocess(string $text): string
    {
        // 1. Mask parenthetical clarifications (e.g., outgoing payment type lists)
        $text = preg_replace_callback('/\(([^()]+)\)/u', function (array $m): string {
            $idx = count($this->parens);
            $this->parens[$idx] = $m[1];
            return ' __PAREN_' . $idx . '__ ';
        }, $text) ?? $text;

        // 2. Mask empty condition group texts before comma/list masking
        $text = preg_replace(
            '/\ball of an empty list of conditions(?:\s+are met)?(?:,\s*which is always true)?\b/iu',
            ' __EMPTY_ALL__ ',
            $text
        ) ?? $text;
        $text = preg_replace(
            '/\b(?:any|any one) of an empty list of conditions(?:\s+is met)?(?:,\s*which is always false)?\b/iu',
            ' __EMPTY_ANY__ ',
            $text
        ) ?? $text;

        // 3. Mask value lists after contains_any / is one of / is none of
        $text = $this->maskValueLists($text);

        // 4. Protect multi-word idioms containing "and" / "or" / commas inside single leaves
        $text = preg_replace('/,\s+whose\b/iu', ' whose', $text) ?? $text;
        $text = preg_replace('/,\s+(?=(?:both ends of the window included|including the current|the current event also counts)\b)/iu', ' ', $text) ?? $text;
        $text = preg_replace('/\baged\s+60\s+or\s+(?:more|older)\b/iu', '__AGE_60PLUS__', $text) ?? $text;
        $text = preg_replace('/\b60\s+or\s+more\b(?=\s*(?:years|age))/iu', '__AGE_60PLUS__', $text) ?? $text;
        $text = preg_replace('/\bis\s+missing\s+or\s+null\b/iu', '__OP_IS_MISSING__', $text) ?? $text;
        $text = preg_replace('/\b(-?\d+)(\s+(?:Taka|minutes?(?:\s+ago)?|days?(?:\s+ago)?|times?))?\s+or\s+more\b/iu', '__OP_GTE_$1__$2', $text) ?? $text;
        $text = preg_replace('/\b(-?\d+)(\s+(?:Taka|minutes?(?:\s+ago)?|days?(?:\s+ago)?|times?))?\s+or\s+less\b/iu', '__OP_LTE_$1__$2', $text) ?? $text;
        $text = preg_replace('/\bat\s+least\s+(-?\d+)\b/iu', '__OP_ATLEAST_$1__', $text) ?? $text;
        $text = preg_replace('/\bno\s+more\s+than\s+(-?\d+)\b/iu', '__OP_NOMORE_$1__', $text) ?? $text;
        $text = preg_replace('/\bat\s+most\s+(-?\d+)\b/iu', '__OP_ATMOST_$1__', $text) ?? $text;

        $text = preg_replace(
            '/\b(?:transfers,\s*MFS cash-outs,\s*card payments,?\s+or\s+bill payments|(?:a\s+)?transfer,\s*MFS cash-out,\s*card payment,?\s+or\s+bill payment)\b/iu',
            '__EVT_OUT4__',
            $text
        ) ?? $text;
        $text = preg_replace(
            '/\b(?:transfers\s+or\s+MFS cash-outs|(?:a\s+)?transfer\s+or\s+MFS cash-out)\b/iu',
            '__EVT_TR_CASH__',
            $text
        ) ?? $text;
        $text = preg_replace(
            '/\b(?:transfers\s+or\s+logins|logins\s+or\s+transfers|(?:a\s+)?transfer\s+or\s+login)\b/iu',
            '__EVT_TR_LOGIN__',
            $text
        ) ?? $text;

        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    private function maskValueLists(string $text): string
    {
        // Empty value lists first
        $text = preg_replace_callback(
            '/\b(?:is\s+)?(one|none)\s+of\s+an\s+empty\s+list\s+of\s+values(?:,\s*which\s+is\s+(?:never\s+true|always\s+true))?\b/iu',
            function (array $m): string {
                $idx = count($this->lists);
                $this->lists[$idx] = [];
                $op = strtolower($m[1]) === 'one' ? '__OP_IN_' : '__OP_NOT_IN_';
                return $op . $idx . '__';
            },
            $text
        ) ?? $text;

        $text = preg_replace_callback(
            '/\bcontains\s+any\s+of\s+an\s+empty\s+list\s+of\s+values(?:,\s*which\s+is\s+never\s+true)?\b/iu',
            function (): string {
                $idx = count($this->lists);
                $this->lists[$idx] = [];
                return '__OP_CONTAINS_ANY_' . $idx . '__';
            },
            $text
        ) ?? $text;

        // Scan explicit lists: "contains any of these, ignoring case: ...", "is one of ...", "is none of ..."
        $pattern = '/\b(contains\s+any\s+of(?:\s+these)?(?:,\s*ignoring\s+case)?\s*:?|is\s+(?:one|none)\s+of(?:\s+these)?\s*:?)\s+/iu';
        $offset = 0;
        while (preg_match($pattern, $text, $m, PREG_OFFSET_CAPTURE, $offset)) {
            $fullStart = (int)$m[0][1];
            $tailStart = $fullStart + strlen($m[0][0]);
            $kwLower = strtolower($m[1][0]);

            $tag = str_starts_with($kwLower, 'contains')
                ? '__OP_CONTAINS_ANY_'
                : (str_contains($kwLower, 'none') ? '__OP_NOT_IN_' : '__OP_IN_');

            [$items, $consumedLen] = $this->consumeValueList(substr($text, $tailStart));
            $idx = count($this->lists);
            $this->lists[$idx] = $items;
            $replacement = $tag . $idx . '__ ';

            $text = substr($text, 0, $fullStart) . $replacement . substr($text, $tailStart + $consumedLen);
            $offset = $fullStart + strlen($replacement);
        }

        return $text;
    }

    /**
     * Consume comma / "or" separated values from the start of $tail until a non-value clause begins.
     *
     * @return array{0: array<int, mixed>, 1: int}
     */
    private function consumeValueList(string $tail): array
    {
        $items = [];
        $pos = 0;
        $len = strlen($tail);

        while ($pos < $len) {
            $rem = substr($tail, $pos);
            $matchedLen = 0;
            $item = $this->matchSingleValueToken($rem, $matchedLen);
            if ($matchedLen === 0) {
                break;
            }
            $items[] = $item;
            $pos += $matchedLen;

            // Check separator: ", or ", " or ", ", " (allowing optional whitespace before comma from quote masking)
            $after = substr($tail, $pos);
            if (preg_match('/^(?:\s*,\s*or\s+|\s+or\s+|\s*,\s*)/iu', $after, $sep)) {
                $nextPos = $pos + strlen($sep[0]);
                // Verify the next token is actually another list value (not a new condition clause like ", the amount...")
                $nextRem = substr($tail, $nextPos);
                $probeLen = 0;
                $this->matchSingleValueToken($nextRem, $probeLen);
                if ($probeLen > 0) {
                    $pos = $nextPos;
                    continue;
                }
            }
            break;
        }

        return [$items, $pos];
    }

    private function matchSingleValueToken(string $s, int &$matchedLen): mixed
    {
        $matchedLen = 0;
        if (preg_match('/^__Q(\d+)__/', $s, $m)) {
            $matchedLen = strlen($m[0]);
            return $this->quotes[(int)$m[1]] ?? '';
        }
        if (preg_match('/^the\s+string\s+__Q(\d+)__/i', $s, $m)) {
            $matchedLen = strlen($m[0]);
            return $this->quotes[(int)$m[1]] ?? '';
        }
        // Published enum literals (must run BEFORE bare integer match so 18-25 / 60+ are not sliced!)
        $enumRegex = '/^(NPSB|BEFTN|RTGS|INTERNAL|ONLINE|POS|STUDENT|SALARIED|BUSINESS|ELDERLY|EXPAT_FAMILY|GENERAL|18-25|26-35|36-45|46-59|60\+|FRAUD|LEGIT|LOGIN|DEVICE_CHANGE|SIM_SWAP|PASSWORD_RESET|BENEFICIARY_ADD|TRANSFER|MFS_CASHOUT|CARD_TXN|BILL_PAY|SALARY_CREDIT|REMITTANCE_IN|ANALYST_VERDICT)(?![a-z0-9_])/i';
        if (preg_match($enumRegex, $s, $m)) {
            $matchedLen = strlen($m[0]);
            return strtoupper($m[1]);
        }
        if (preg_match('/^the\s+number\s+(-?\d+)\b(?!-|\+)/i', $s, $m)) {
            $matchedLen = strlen($m[0]);
            return (int)$m[1];
        }
        if (preg_match('/^(-?\d+)\b(?!-|\+)(?!\s*(?:or\s+more|or\s+less|minutes?|Taka|times?))/i', $s, $m)) {
            $matchedLen = strlen($m[0]);
            return (int)$m[1];
        }
        if (preg_match('/^(?:true|false|null)\b/i', $s, $m)) {
            $matchedLen = strlen($m[0]);
            $l = strtolower($m[0]);
            return $l === 'null' ? null : ($l === 'true');
        }
        $plainEnums = [
            'a transfer' => 'TRANSFER', 'transfers' => 'TRANSFER', 'transfer' => 'TRANSFER',
            'an MFS cash-out' => 'MFS_CASHOUT', 'MFS cash-outs' => 'MFS_CASHOUT', 'MFS cash-out' => 'MFS_CASHOUT',
            'a card payment' => 'CARD_TXN', 'card payments' => 'CARD_TXN', 'card payment' => 'CARD_TXN',
            'a bill payment' => 'BILL_PAY', 'bill payments' => 'BILL_PAY', 'bill payment' => 'BILL_PAY',
            'a salary credit' => 'SALARY_CREDIT', 'salary credit' => 'SALARY_CREDIT',
            'an incoming remittance' => 'REMITTANCE_IN', 'incoming remittance' => 'REMITTANCE_IN',
            'a login' => 'LOGIN', 'login' => 'LOGIN',
            'a device change' => 'DEVICE_CHANGE', 'device change' => 'DEVICE_CHANGE',
            'a SIM swap' => 'SIM_SWAP', 'SIM swap' => 'SIM_SWAP',
            'a password reset' => 'PASSWORD_RESET', 'password reset' => 'PASSWORD_RESET',
            'a beneficiary add' => 'BENEFICIARY_ADD', 'beneficiary add' => 'BENEFICIARY_ADD',
            'an analyst verdict' => 'ANALYST_VERDICT', 'analyst verdict' => 'ANALYST_VERDICT',
            'point of sale' => 'POS', 'online' => 'ONLINE', 'internal' => 'INTERNAL',
            'expat family customers' => 'EXPAT_FAMILY', 'expat family customer' => 'EXPAT_FAMILY', 'expat family' => 'EXPAT_FAMILY',
            'elderly customers' => 'ELDERLY', 'elderly customer' => 'ELDERLY', 'elderly' => 'ELDERLY',
            'salaried customers' => 'SALARIED', 'salaried customer' => 'SALARIED', 'salaried' => 'SALARIED',
            'student customers' => 'STUDENT', 'student customer' => 'STUDENT', 'student' => 'STUDENT',
            'business customers' => 'BUSINESS', 'business customer' => 'BUSINESS', 'business' => 'BUSINESS',
            'general customers' => 'GENERAL', 'general customer' => 'GENERAL', 'general' => 'GENERAL',
        ];
        foreach ($plainEnums as $phrase => $code) {
            if (preg_match('/^' . preg_quote($phrase, '/') . '(?=\s*(?:,|or\b|$))/iu', $s, $m)) {
                $matchedLen = strlen($m[0]);
                return $code;
            }
        }
        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function parseTopLevel(): array
    {
        $first = $this->parseNode();
        $this->skipWhitespace();

        // Check for top-level chain of "and" / "or" siblings
        $items = [$first];
        $combinator = null;

        while ($this->pos < $this->len) {
            $sep = $this->peekTopSeparator();
            if ($sep === null) {
                break;
            }
            if ($combinator === null) {
                $combinator = $sep['kind'];
            } elseif ($combinator !== $sep['kind']) {
                // Should never happen per §1.7 ("Never a bare A and B or C")
                break;
            }
            $this->pos += $sep['len'];
            $items[] = $this->parseNode();
            $this->skipWhitespace();
        }

        if (count($items) === 1) {
            return $items[0];
        }
        return [$combinator === 'or' ? 'any' : 'all' => $items];
    }

    /**
     * @return array<string, mixed>
     */
    private function parseNode(): array
    {
        $this->skipWhitespace();
        $rem = substr($this->src, $this->pos);

        if (preg_match('/^__EMPTY_ALL__/i', $rem, $m)) {
            $this->pos += strlen($m[0]);
            return ['all' => []];
        }
        if (preg_match('/^__EMPTY_ANY__/i', $rem, $m)) {
            $this->pos += strlen($m[0]);
            return ['any' => []];
        }

        // Negation: "it is not the case that ..."
        if (preg_match('/^it\s+is\s+not\s+the\s+case\s+that\s+/iu', $rem, $m)) {
            $this->pos += strlen($m[0]);
            return ['not' => $this->parseNode()];
        }

        // Prefix all group: "all of these:", "N things come together:", etc.
        if (preg_match('/^(?:all\s+of\s+(?:these(?:\s+conditions)?|the\s+following)(?:\s+(?:hold|are\s+(?:true|met)))?|(?:the\s+following\s+)?(\d+|two|three|four|five|six|seven|eight|nine|ten)\s+(?:things|conditions|checks)(?:\s+(?:come\s+together|hold|are\s+(?:true|met)))?)\s*:\s*/iu', $rem, $m)) {
            $this->pos += strlen($m[0]);
            $limit = null;
            if (!empty($m[1])) {
                $wordMap = ['two'=>2,'three'=>3,'four'=>4,'five'=>5,'six'=>6,'seven'=>7,'eight'=>8,'nine'=>9,'ten'=>10];
                $rawCnt = strtolower($m[1]);
                $limit = $wordMap[$rawCnt] ?? (int)$rawCnt;
            }
            return ['all' => $this->parseColonGroup('all', $limit)];
        }

        // Prefix any group: "any one of these:", "any of these:", etc.
        if (preg_match('/^(?:any\s+(?:one\s+)?of\s+(?:these(?:\s+conditions)?|the\s+following)(?:\s+(?:hold|holds|is\s+true|is\s+met|are\s+met))?|at\s+least\s+one\s+of\s+(?:these|the\s+following)(?:\s+(?:hold|holds|is\s+true))?)\s*:\s*/iu', $rem, $m)) {
            $this->pos += strlen($m[0]);
            return ['any' => $this->parseColonGroup('any')];
        }

        // Binary "both <A> and <B>"
        if (preg_match('/^both\s+/iu', $rem, $m)) {
            $this->pos += strlen($m[0]);
            $left = $this->parseNode();
            $this->skipWhitespace();
            $afterLeft = substr($this->src, $this->pos);
            if (!preg_match('/^(?:,?\s*and\s+(?:on\s+top\s+of\s+(?:that|both\s+of\s+those)\s+)?|,\s*)/iu', $afterLeft, $conj)) {
                throw new CompilationFailedException('Expected "and" after "both" child near: ' . $afterLeft);
            }
            $this->pos += strlen($conj[0]);
            $right = $this->parseNode();
            return ['all' => [$left, $right]];
        }

        // Binary "either <A> or <B>"
        if (preg_match('/^either\s+/iu', $rem, $m)) {
            $this->pos += strlen($m[0]);
            $left = $this->parseNode();
            $this->skipWhitespace();
            $afterLeft = substr($this->src, $this->pos);
            if (!preg_match('/^(?:,?\s*or\s+|,\s*)/iu', $afterLeft, $disj)) {
                throw new CompilationFailedException('Expected "or" after "either" child near: ' . $afterLeft);
            }
            $this->pos += strlen($disj[0]);
            $right = $this->parseNode();
            return ['any' => [$left, $right]];
        }

        // Atomic leaf: scan up to next combinator boundary
        return $this->parseLeafNode();
    }

    /**
     * Parse items inside an explicit colon group ("three things come together: A, B, and C").
     *
     * @return array<int, array<string, mixed>>
     */
    private function parseColonGroup(string $kind, ?int $expectedCount = null): array
    {
        $items = [];
        $items[] = $this->parseNode();

        while ($this->pos < $this->len) {
            if ($expectedCount !== null && count($items) >= $expectedCount) {
                break;
            }
            $this->skipWhitespace();
            $rem = substr($this->src, $this->pos);

            // End of sentence/group check
            if ($rem === '' || $rem[0] === '.') {
                if ($rem !== '' && $rem[0] === '.') {
                    $this->pos++;
                }
                break;
            }

            if ($kind === 'all') {
                if (preg_match('/^(?:,?\s*and\s+(?:on\s+top\s+of\s+(?:that|both\s+of\s+those)\s+)?|,\s*)/iu', $rem, $m)) {
                    $this->pos += strlen($m[0]);
                    $items[] = $this->parseNode();
                    continue;
                }
            } else {
                if (preg_match('/^(?:,?\s*or\s+|,\s*)/iu', $rem, $m)) {
                    $this->pos += strlen($m[0]);
                    $items[] = $this->parseNode();
                    continue;
                }
            }
            break;
        }

        return $items;
    }

    /**
     * @return array<string, mixed>
     */
    private function parseLeafNode(): array
    {
        $start = $this->pos;
        $end = $this->len;

        // Scan forward for the earliest combinator delimiter
        $delimiters = [
            '/,\s*and\s+(?:on\s+top\s+of\s+(?:that|both\s+of\s+those)\s+)?/iu',
            '/\s+and\s+(?:on\s+top\s+of\s+(?:that|both\s+of\s+those)\s+)?/iu',
            '/,\s*or\s+/iu',
            '/\s+or\s+/iu',
            '/,\s*/u',
            '/\.(?:\s+|$)/u',
        ];

        $slice = substr($this->src, $start);
        foreach ($delimiters as $rx) {
            if (preg_match($rx, $slice, $m, PREG_OFFSET_CAPTURE)) {
                $candidate = $start + (int)$m[0][1];
                if ($candidate < $end) {
                    $end = $candidate;
                }
            }
        }

        $rawLeaf = trim(substr($this->src, $start, $end - $start));
        $this->pos = $end;

        if ($rawLeaf === '') {
            throw new CompilationFailedException('Empty leaf near offset ' . $start);
        }

        $expanded = $this->restoreMasked($rawLeaf);
        $mapper = new LeafMapper($this->quotes, $this->lists);
        return $mapper->map($expanded);
    }

    /**
     * @return array{kind: string, len: int}|null
     */
    private function peekTopSeparator(): ?array
    {
        $rem = substr($this->src, $this->pos);
        if (preg_match('/^,?\s*and\s+(?:on\s+top\s+of\s+(?:that|both\s+of\s+those)\s+)?/iu', $rem, $m)) {
            return ['kind' => 'and', 'len' => strlen($m[0])];
        }
        if (preg_match('/^,?\s*or\s+/iu', $rem, $m)) {
            return ['kind' => 'or', 'len' => strlen($m[0])];
        }
        if (preg_match('/^,\s*/u', $rem, $m)) {
            // Bare comma between clauses in an English list
            return ['kind' => 'and', 'len' => strlen($m[0])];
        }
        return null;
    }

    private function skipWhitespace(): void
    {
        while ($this->pos < $this->len && ctype_space($this->src[$this->pos])) {
            $this->pos++;
        }
    }

    private function skipSeparators(): void
    {
        while ($this->pos < $this->len && (ctype_space($this->src[$this->pos]) || $this->src[$this->pos] === '.' || $this->src[$this->pos] === ',')) {
            $this->pos++;
        }
    }

    private function restoreMasked(string $leaf): string
    {
        $leaf = preg_replace_callback('/__PAREN_(\d+)__/', function (array $m): string {
            return '(' . ($this->parens[(int)$m[1]] ?? '') . ')';
        }, $leaf) ?? $leaf;

        return str_replace(
            ['__EVT_OUT4__', '__EVT_TR_CASH__', '__EVT_TR_LOGIN__'],
            ['transfers, MFS cash-outs, card payments or bill payments', 'transfers or MFS cash-outs', 'transfers or logins'],
            $leaf
        );
    }
}
