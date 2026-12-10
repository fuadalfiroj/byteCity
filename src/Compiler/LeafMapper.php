<?php
declare(strict_types=1);

namespace NightWatch\Compiler;

/**
 * Maps a natural-English atomic leaf clause to {fact, op, value} using Rule Language §1.4–§2.
 * Undefined metrics or windows intentionally compile to "__undefined__" (treated as missing fact),
 * never failing compilation.
 */
final class LeafMapper
{
    /**
     * @param array<int, string> $quotes
     * @param array<int, array<int, mixed>> $lists
     */
    public function __construct(
        private readonly array $quotes,
        private readonly array $lists
    ) {
    }

    /**
     * @return array{fact: string, op: string, value: mixed}
     */
    public function map(string $rawLeaf): array
    {
        $leaf = trim($rawLeaf, " \t\n\r\0\x0B.,;");

        // Protect inner feature filter thresholds before outer operator extraction
        $leaf = preg_replace(
            '/(?:whose\s+(?:event\.)?amount\s+is\s+|of\s+|for\s+)(?:__OP_ATLEAST_10000__|__OP_GTE_10000__)(?:\s*Taka)?/iu',
            '__INNER_BIG__',
            $leaf
        ) ?? $leaf;
        $leaf = preg_replace(
            '/(?:whose\s+(?:event\.)?amount\s+is\s+|of\s+|for\s+)(?:__OP_ATMOST_100__|__OP_LTE_100__|__OP_NOMORE_100__)(?:\s*Taka)?/iu',
            '__INNER_SMALL__',
            $leaf
        ) ?? $leaf;

        // Special published age-band enum phrasing: "aged 60 or more"
        if (str_contains($leaf, '__AGE_60PLUS__')) {
            return ['fact' => 'event.customer.age_band', 'op' => 'eq', 'value' => '60+'];
        }

        // 1. Check list / missing operators
        if (preg_match('/^(.*)\b__OP_IS_MISSING__\s*$/iu', $leaf, $m)) {
            $fact = $this->resolveFact(trim($m[1]));
            return ['fact' => $fact, 'op' => 'is_missing', 'value' => null];
        }
        if (preg_match('/^(.*)\b__OP_CONTAINS_ANY_(\d+)__\s*$/iu', $leaf, $m)) {
            $fact = $this->resolveFact(trim($m[1]));
            $vals = array_map(static fn($v): string => (string)$v, $this->lists[(int)$m[2]] ?? []);
            return ['fact' => $fact, 'op' => 'contains_any', 'value' => $vals];
        }
        if (preg_match('/^(.*)\b__OP_IN_(\d+)__\s*$/iu', $leaf, $m)) {
            $fact = $this->resolveFact(trim($m[1]));
            return ['fact' => $fact, 'op' => 'in', 'value' => $this->lists[(int)$m[2]] ?? []];
        }
        if (preg_match('/^(.*)\b__OP_NOT_IN_(\d+)__\s*$/iu', $leaf, $m)) {
            $fact = $this->resolveFact(trim($m[1]));
            return ['fact' => $fact, 'op' => 'not_in', 'value' => $this->lists[(int)$m[2]] ?? []];
        }

        // 2. Explicit neq / eq
        if (preg_match('/^(.*?)\s+(?:is\s+not\s+equal\s+to|is\s+something\s+other\s+than|does\s+not\s+equal|is\s+not)\s+(.+)$/iu', $leaf, $m)) {
            $subj = trim($m[1]);
            $valText = trim($m[2]);
            // Guard against "is not the case" or "is not in" (already handled)
            $fact = $this->resolveFact($subj);
            return ['fact' => $fact, 'op' => 'neq', 'value' => $this->parseTypedValue($valText, $fact)];
        }
        if (preg_match('/^(.*?)\s+(?:is\s+equal\s+to|equals)\s+(.+)$/iu', $leaf, $m)) {
            $subj = trim($m[1]);
            $valText = trim($m[2]);
            $fact = $this->resolveFact($subj);
            return ['fact' => $fact, 'op' => 'eq', 'value' => $this->parseTypedValue($valText, $fact)];
        }

        // 3. Numeric boundary operators (__OP_GTE_X__, __OP_ATLEAST_X__, __OP_LTE_X__, __OP_NOMORE_X__, more than X, less than X)
        $boundaryPatterns = [
            ['/__OP_(?:GTE|ATLEAST)_(-?\d+)__/u', 'gte'],
            ['/__OP_(?:LTE|NOMORE|ATMOST)_(-?\d+)__/u', 'lte'],
            ['/\bmore\s+than\s+(-?\d+)\b/iu', 'gt'],
            ['/\bless\s+than\s+(-?\d+)\b/iu', 'lt'],
        ];
        foreach ($boundaryPatterns as [$rx, $op]) {
            if (preg_match($rx, $leaf, $m, PREG_OFFSET_CAPTURE)) {
                $val = (int)$m[1][0];
                $subjectWithoutThresh = trim(
                    substr($leaf, 0, (int)$m[0][1]) . ' ' . substr($leaf, (int)$m[0][1] + strlen($m[0][0]))
                );
                $subjectWithoutThresh = preg_replace('/\s+/u', ' ', $subjectWithoutThresh) ?? $subjectWithoutThresh;
                $fact = $this->resolveFact($subjectWithoutThresh);
                return ['fact' => $fact, 'op' => $op, 'value' => $val];
            }
        }

        // 4. Plain "is <value>" comparison (e.g. "the rail is RTGS", "the amount is 5000", "the memo is __Q0__")
        if (preg_match('/^(.*?)\s+(?:is|was)\s+(.+)$/iu', $leaf, $m)) {
            $subj = trim($m[1]);
            $rhs = trim($m[2]);

            // Check if this is actually an implicit phrase like "the customer's SIM was swapped ..." (without numeric threshold? unlikely, handled below)
            $shorthand = $this->tryImplicitShorthand($leaf);
            if ($shorthand !== null) {
                return $shorthand;
            }

            $fact = $this->resolveFact($subj);
            if ($fact !== '__undefined__' || $this->looksLikeExplicitValue($rhs)) {
                return ['fact' => $fact, 'op' => 'eq', 'value' => $this->parseTypedValue($rhs, $fact)];
            }
        }

        // 5. Implicit boolean / enum shorthand phrases
        $shorthand = $this->tryImplicitShorthand($leaf);
        if ($shorthand !== null) {
            return $shorthand;
        }

        // Fallback: undefined fact check (treated as missing)
        return ['fact' => '__undefined__', 'op' => 'eq', 'value' => true];
    }

    /**
     * @return array{fact: string, op: string, value: mixed}|null
     */
    private function tryImplicitShorthand(string $leaf): ?array
    {
        $l = strtolower($leaf);

        // Counterparty new / confirmed fraud
        if (preg_match('/\bpayee\b.*\bnever\s+paid\s+before\b/i', $l) || preg_match('/\bpayee\s+is\s+new\b/i', $l)) {
            return ['fact' => 'counterparty.is_new', 'op' => 'eq', 'value' => true];
        }
        if (preg_match('/\bconfirmed\b.*\bfraud/i', $l) || preg_match('/\bpayee\s+is\s+(?:a\s+)?fraudster\b/i', $l)) {
            return ['fact' => 'counterparty.confirmed_fraud', 'op' => 'eq', 'value' => true];
        }

        // Home geo boolean
        if (preg_match('/\b(?:outside|not\s+(?:in|from)|differs\s+from|different\s+from|isn\'?t\s+(?:in|from))\s+(?:the\s+|their\s+|this\s+customer\'?s\s+|the\s+customer\'?s\s+)?(?:(?:usual\s+)?home\s+(?:city|district|geo)|usual\s+(?:home\s+)?(?:city|district|geo))\b/i', $l)) {
            return ['fact' => 'txn.geo_is_home', 'op' => 'eq', 'value' => false];
        }
        if (preg_match('/\b(?:in|from|at|matches)\s+(?:the\s+|their\s+|this\s+customer\'?s\s+|the\s+customer\'?s\s+)?(?:(?:usual\s+)?home\s+(?:city|district|geo)|usual\s+(?:home\s+)?(?:city|district|geo))\b/i', $l)
            && !preg_match('/\b(?:equals|is\s+equal\s+to|is\s+not|is\s+one\s+of|is\s+none\s+of|is\s+missing)\b/i', $l)
        ) {
            return ['fact' => 'txn.geo_is_home', 'op' => 'eq', 'value' => true];
        }

        // Login success/fail
        if (preg_match('/\blogin\s+failed\b|\blog\s+in\s+failed\b/i', $l)) {
            return ['fact' => 'event.success', 'op' => 'eq', 'value' => false];
        }
        if (preg_match('/\blogin\s+succeeded\b|\blogin\s+worked\b/i', $l)) {
            return ['fact' => 'event.success', 'op' => 'eq', 'value' => true];
        }

        // Rail shorthands ("sent by RTGS", "over NPSB", "internal transfer")
        if (preg_match('/\b(?:sent\s+(?:by|via|over)|via|over|by)\s+(NPSB|BEFTN|RTGS|INTERNAL)\b/i', $leaf, $m)) {
            return ['fact' => 'event.rail', 'op' => 'eq', 'value' => strtoupper($m[1])];
        }
        if (preg_match('/\binternal\s+transfer\b/i', $l)) {
            return ['fact' => 'event.rail', 'op' => 'eq', 'value' => 'INTERNAL'];
        }

        // Entry mode shorthands
        if (preg_match('/\bonline\s+card\s+payment\b|\bcard\s+was\s+used\s+online\b|\bonline\s+entry\b/i', $l)) {
            return ['fact' => 'event.entry_mode', 'op' => 'eq', 'value' => 'ONLINE'];
        }
        if (preg_match('/\bpoint\s+of\s+sale\b|\bPOS\s+card\s+payment\b/i', $leaf)) {
            return ['fact' => 'event.entry_mode', 'op' => 'eq', 'value' => 'POS'];
        }

        // Customer segment shorthands
        $segPhrases = [
            'elderly' => 'ELDERLY',
            'salaried' => 'SALARIED',
            'student' => 'STUDENT',
            'business' => 'BUSINESS',
            'expat family' => 'EXPAT_FAMILY',
            'general' => 'GENERAL',
        ];
        if (preg_match('/\bcustomer\b/i', $l)) {
            foreach ($segPhrases as $phrase => $enum) {
                if (preg_match('/\b' . preg_quote($phrase, '/') . '\b/i', $l) && !str_contains($l, 'segment')) {
                    return ['fact' => 'event.customer.segment', 'op' => 'eq', 'value' => $enum];
                }
            }
        }

        // Age bands like "aged 18-25"
        if (preg_match('/\b(?:aged?|age\s+(?:band|group))\s+(18-25|26-35|36-45|46-59|60\+)\b/i', $leaf, $m)) {
            return ['fact' => 'event.customer.age_band', 'op' => 'eq', 'value' => $m[1]];
        }

        // Event type shorthands ("it is a transfer", "this event is a card payment", etc.)
        if (preg_match('/^(?:it(?:\'s|\s+is)|this(?:\s+(?:event|transaction|payment))?\s+is|the\s+(?:event|transaction|payment)\s+is)\s+(?:an?\s+)?(.+)$/i', $l, $m)) {
            $rhs = trim($m[1]);
            $evtMap = [
                'transfer' => 'TRANSFER',
                'mfs cash-out' => 'MFS_CASHOUT',
                'mfs cashout' => 'MFS_CASHOUT',
                'card payment' => 'CARD_TXN',
                'bill payment' => 'BILL_PAY',
                'salary credit' => 'SALARY_CREDIT',
                'incoming remittance' => 'REMITTANCE_IN',
                'login' => 'LOGIN',
                'device change' => 'DEVICE_CHANGE',
                'sim swap' => 'SIM_SWAP',
                'password reset' => 'PASSWORD_RESET',
                'beneficiary add' => 'BENEFICIARY_ADD',
                'analyst verdict' => 'ANALYST_VERDICT',
            ];
            if (isset($evtMap[$rhs])) {
                return ['fact' => 'event.type', 'op' => 'eq', 'value' => $evtMap[$rhs]];
            }
        }

        return null;
    }

    private function resolveFact(string $subject): string
    {
        $s = trim($subject, " \t\n\r\0\x0B.,:");
        $l = strtolower($s);

        // 1. Built-in facts (8 keywords) checked before feature-window heuristics
        if (str_contains($l, 'beneficiary') && (str_contains($l, 'minute') || str_contains($l, 'since') || str_contains($l, 'ago') || str_contains($l, 'added'))) {
            if (!preg_match('/\b(?:bank|name)\b/i', $l) && !preg_match('/\b(?:saved\s+payee\'?s|beneficiary\'?s)\s+account/i', $l)) {
                return 'counterparty.mins_since_beneficiary_add';
            }
        }
        if (preg_match('/\b(?:available\s+balance|could\s+still\s+spend|balance\s+(?:just\s+)?before)\b/i', $l)) {
            return 'account.balance';
        }
        if (preg_match('/\bdhaka\b.*\bhour\b|\bhour\b.*\bdhaka\b|\bhour\s+of\s+(?:the\s+)?(?:event|transaction)\b|\btxn\.hour\b/i', $l)) {
            return 'txn.hour';
        }
        if (preg_match('/\bwhether\b.*\b(?:home\s+(?:geo|city|district)|usual\s+(?:city|district))\b|\bgeo\s+is\s+(?:the\s+)?(?:customer\'?s\s+)?home\b/i', $l)) {
            return 'txn.geo_is_home';
        }
        if (preg_match('/\b(?:percent|percentage|%)\b.*\bmonthly\b|\bmonthly\b.*\b(?:percent|percentage)\b|\bpct\s+of\s+monthly\b/i', $l)) {
            return 'txn.amount_pct_of_monthly_avg';
        }
        if (!preg_match('/\b(?:sum\s+of|earlier|minutes?)\b/i', $l) && preg_match('/\bwhether\b.*\bpayee\b.*\b(?:new|never\s+paid\s+before)\b|\bpayee\s+is\s+new\b/i', $l)) {
            return 'counterparty.is_new';
        }
        if (preg_match('/\bdays\s+ago\b.*\bfirst\s+paid\b|\bhow\s+many\s+days\s+ago\b.*\bpayee\b|\bdays\s+since\s+first\s+paid\b/i', $l)) {
            return 'counterparty.first_seen_days';
        }
        if (preg_match('/\bconfirmed\b.*\bfraud|\bwhether\b.*\bfraudster\b/i', $l)) {
            return 'counterparty.confirmed_fraud';
        }

        // 2. Check if it is a feature f.* when rolling-window, mins-since, or aggregate cues appear
        $feature = $this->tryResolveFeature($s, $l);
        if ($feature !== null) {
            return $feature;
        }

        // 3. Event fields (36 keywords; specific phrases before general ones)
        $fieldPatterns = [
            '/\b(?:the\s+)?event\s+type\b|\bkind\s+of\s+event\b/i' => 'event.type',
            '/\b(?:the\s+)?(?:customer\'?s\s+)?account\s+age(?:\s+in\s+days)?\b|\bdays\s+since\s+(?:the\s+)?account\s+was\s+opened\b/i' => 'event.customer.account_age_days',
            '/\blast\s+active\s+days\b|\bdays\s+since\s+(?:the\s+customer\'?s\s+)?last\s+activity\b/i' => 'event.customer.last_active_days',
            '/\baverage\s+monthly\s+outgoing\b|\bmonthly\s+average\s+outgoing\b/i' => 'event.customer.avg_monthly_out',
            '/\b(?:the\s+)?(?:transfer|payment|cash-out|card|bill|transaction)?\s*amount\b/i' => 'event.amount',
            '/\b(?:the\s+)?(?:customer\'?s\s+)?own\s+account(?:\s+(?:id|identifier|number))?\b|\b(?:the\s+)?account\s+(?:id|identifier|number)\b|\bevent\.account_id\b|^the\s+account$/i' => 'event.account_id',
            '/\b(?:the\s+)?customer\s*(?:id|identifier)\b/i' => 'event.customer.id',
            '/\b(?:the\s+)?(?:customer\'?s\s+)?segment\b/i' => 'event.customer.segment',
            '/\b(?:the\s+)?(?:customer\'?s\s+)?age\s*(?:band|group|bracket)\b/i' => 'event.customer.age_band',
            '/\b(?:customer\'?s\s+)?(?:home\s+(?:geo|city|district)|usual\s+(?:city|district))\b/i' => 'event.customer.home_geo',
            '/\b(?:where\s+this\s+event\s+was\s+made|city\s+or\s+district\s+where|(?:event\'?s|transaction\'?s)\s+(?:city|location|geo)|the\s+geo|the\s+location)\b/i' => 'event.geo',
            '/\b(?:the\s+)?device\s+used\b|\b(?:the\s+)?current\s+device\b|\b(?:the\s+)?device\s+id\b/i' => 'event.device_id',
            '/\b(?:the\s+)?(?:transfer\s+|payment\s+)?rail\b/i' => 'event.rail',
            '/\b(?:the\s+)?(?:free\s+text\s+)?memo\b|\b(?:the\s+)?payment\s+note\b/i' => 'event.memo',
            '/\b(?:payee\'?s|counterparty\'?s|recipient\'?s)\s+account(?:\s+id)?\b/i' => 'event.counterparty.account_id',
            '/\b(?:payee\'?s|counterparty\'?s|recipient\'?s)\s+bank\b/i' => 'event.counterparty.bank',
            '/\b(?:payee\'?s|counterparty\'?s|recipient\'?s)\s+name\b/i' => 'event.counterparty.name',
            '/\b(?:date\s+(?:this\s+customer\s+)?first\s+paid|first\s+seen\s+date)\b/i' => 'event.counterparty.first_seen',
            '/\b(?:the\s+)?(?:MFS\s+)?agent(?:\s+id)?\b/i' => 'event.agent_id',
            '/\b(?:the\s+)?card(?:\s+id|\s+used)?\b/i' => 'event.card_id',
            '/\b(?:the\s+)?merchant(?:\'s)?\s+category\b|\bwhat\s+the\s+merchant\s+sells\b/i' => 'event.merchant.category',
            '/\b(?:the\s+)?merchant(?:\'s)?\s+country\b/i' => 'event.merchant.country',
            '/\b(?:the\s+)?merchant(?:\s+id)?\b/i' => 'event.merchant.id',
            '/\b(?:the\s+)?entry\s+mode\b|\bhow\s+the\s+card\s+was\s+used\b/i' => 'event.entry_mode',
            '/\b(?:the\s+)?biller\s+category\b|\bkind\s+of\s+bill\b/i' => 'event.biller_category',
            '/\b(?:the\s+)?(?:salary\s+)?source\s+country\b|\bwhere\s+the\s+remittance\s+came\s+from\b/i' => 'event.source_country',
            '/\b(?:who\s+paid\s+the\s+salary|(?:the\s+)?salary\s+source)\b/i' => 'event.source',
            '/\bwhether\s+the\s+login\s+(?:worked|succeeded)\b|\blogin\s+success\b/i' => 'event.success',
            '/\b(?:the\s+)?old\s+device(?:\s+id)?\b|\bdevice\s+before\s+the\s+change\b/i' => 'event.old_device_id',
            '/\b(?:the\s+)?new\s+device(?:\s+id)?\b|\bdevice\s+after\s+the\s+change\b/i' => 'event.new_device_id',
            '/\b(?:how\s+the\s+password\s+was\s+reset|(?:the\s+)?(?:password\s+)?reset\s+method)\b/i' => 'event.method',
            '/\b(?:saved\s+payee\'?s|beneficiary\'?s)\s+account(?:\s+id)?\b/i' => 'event.beneficiary.account_id',
            '/\b(?:saved\s+payee\'?s|beneficiary\'?s)\s+bank\b/i' => 'event.beneficiary.bank',
            '/\b(?:saved\s+payee\'?s|beneficiary\'?s)\s+name\b/i' => 'event.beneficiary.name',
            '/\b(?:referenced\s+seq|earlier\s+event\s+(?:seq\s+)?the\s+verdict\s+is\s+about)\b/i' => 'event.ref_seq',
            '/\b(?:the\s+)?(?:analyst\s+)?verdict\b/i' => 'event.verdict',
        ];
        foreach ($fieldPatterns as $rx => $kw) {
            if (preg_match($rx, $l)) {
                return $kw;
            }
        }

        return '__undefined__';
    }

    private function tryResolveFeature(string $s, string $l): ?string
    {
        // Quick check: does this phrase describe a historical feature (vs current event field / built-in fact)?
        $isHistorical = (bool)preg_match(
            '/\b(earlier|before\s+this|minutes\s+before|minutes\s+ago|latest|most\s+recent|was\s+swapped|was\s+reset|logged\s+in|(?:changed|switched)\s+(?:to\s+a\s+)?(?:new|different)?\s*device|failed\s+to\s+log\s+in|failed\s+logins|already\s+(?:sent|made)|number\s+of|sum\s+of|total\s+(?:amount|outgoing)|largest|maximum|different\s+values|distinct|unique|minutes\s+since|last\s+(?:earlier|transfer|outgoing|password\s+reset|memo)|moved\s+(?:the|their|this\s+customer\'?s)\s+account)\b/i',
            $l
        );

        // Guard against counterparty.mins_since_beneficiary_add (built-in fact, handled in resolveFact)
        if (str_contains($l, 'beneficiary')) {
            return null;
        }
        // Guard against event.customer.last_active_days / account_age_days / first_seen_days
        if (preg_match('/\blast\s+active\s+days\b|\bfirst\s+paid\b|\baccount\s+was\s+opened\b/i', $l)) {
            return null;
        }

        if (!$isHistorical) {
            return null;
        }

        // 1. Determine metric
        $metric = null;
        if (preg_match('/\b(?:(?:number\s+of|how\s+many|count\s+of)\s+(?:different|distinct|unique)|(?:different\s+values\s+of|distinct|unique))(?:\s+values\s+of)?\s+(?:event\.)?([a-z0-9_.]+)/i', $l, $dm)) {
            $targetWord = $dm[1];
            if (preg_match('/^agent/i', $targetWord)) {
                $metric = 'COUNT_DISTINCT:agent_id';
            } elseif (preg_match('/^(?:customer|people|person|user)/i', $targetWord)) {
                $metric = 'COUNT_DISTINCT:customer.id';
            } elseif (preg_match('/^device/i', $targetWord)) {
                $metric = 'COUNT_DISTINCT:device_id';
            } elseif (preg_match('/^(?:account|sender|payer)/i', $targetWord)) {
                $metric = 'COUNT_DISTINCT:account_id';
            }
        } elseif (preg_match('/\b(?:minutes?\s+since|minutes?\s+ago|was\s+swapped)\b/i', $l)) {
            $metric = 'MINS_SINCE';
        } elseif (preg_match('/\b(?:largest|biggest|maximum|highest)\b/i', $l)) {
            $metric = 'MAX';
        } elseif (preg_match('/\b(?:sum\s+of|total\s+(?:amount|outgoing|spent|sent|of)|combined\s+amount)\b/i', $l)) {
            $metric = 'SUM';
        } elseif (preg_match('/\b(?:latest|most\s+recent|last)\b/i', $l) && preg_match('/\b(?:memo|method|new\s+device|device\s+after)\b/i', $l)) {
            if (str_contains($l, 'memo')) {
                $metric = 'LATEST:memo';
            } elseif (str_contains($l, 'method')) {
                $metric = 'LATEST:method';
            } elseif (str_contains($l, 'new device') || str_contains($l, 'device after')) {
                $metric = 'LATEST:new_device_id';
            }
        } elseif (preg_match('/\b(?:number\s+of|how\s+many|count\s+of|times|already\s+(?:sent|made)|failed\s+to\s+log\s+in|attempts)\b/i', $l)) {
            $metric = 'COUNT';
        }

        if ($metric === null) {
            return '__undefined__';
        }

        // 2. Determine events set
        $events = [];
        if (
            str_contains($l, 'outgoing payment')
            || (str_contains($l, 'transfers') && str_contains($l, 'mfs cash-outs') && str_contains($l, 'card payments') && str_contains($l, 'bill payments'))
            || (str_contains($l, 'transfer') && str_contains($l, 'mfs cash-out') && str_contains($l, 'card payment') && str_contains($l, 'bill payment'))
        ) {
            $events = ['BILL_PAY', 'CARD_TXN', 'MFS_CASHOUT', 'TRANSFER'];
        } elseif (str_contains($l, 'transfer') && str_contains($l, 'mfs cash-out')) {
            $events = ['MFS_CASHOUT', 'TRANSFER'];
        } elseif (str_contains($l, 'transfer') && str_contains($l, 'login')) {
            $events = ['LOGIN', 'TRANSFER'];
        } elseif (str_contains($l, 'sim swap') || str_contains($l, 'sim was swapped')) {
            $events = ['SIM_SWAP'];
        } elseif (str_contains($l, 'device change') || preg_match('/\bmoved\s+(?:the|their|this\s+customer\'?s)\s+account\b/i', $l) || str_contains($l, 'changed device') || str_contains($l, 'changed to a new device') || str_contains($l, 'switched to a different device') || (str_contains($l, 'device') && str_contains($l, 'change'))) {
            $events = ['DEVICE_CHANGE'];
        } elseif (str_contains($l, 'password reset') || (str_contains($l, 'password') && str_contains($l, 'reset'))) {
            $events = ['PASSWORD_RESET'];
        } elseif (preg_match('/\bfailed\b.*\blog\s*in|\blog\s*in\b.*\bfailed|\blogged\s+in\b.*\bfailed|\bevent\.success\s+equals\s+false\b/i', $l)) {
            $events = ['LOGIN_FAIL'];
        } elseif (preg_match('/\bsuccessful\b.*\blog\s*in|\blog\s*in\b.*\bsucceeded|\blogged\s+in\b|\bevent\.success\s+equals\s+true\b/i', $l)) {
            $events = ($metric === 'MINS_SINCE') ? ['LOGIN_OK'] : ['LOGIN'];
        } elseif (str_contains($l, 'login') || str_contains($l, 'log in')) {
            $events = ($metric === 'MINS_SINCE') ? ['LOGIN_OK'] : ['LOGIN'];
        } elseif (str_contains($l, 'bill payment')) {
            $events = ['BILL_PAY'];
        } elseif (str_contains($l, 'card payment') || str_contains($l, 'card transaction')) {
            $events = ['CARD_TXN'];
        } elseif (str_contains($l, 'mfs cash-out') || str_contains($l, 'cash-out') || str_contains($l, 'cashout')) {
            $events = ['MFS_CASHOUT'];
        } elseif (str_contains($l, 'transfer')) {
            $events = ['TRANSFER'];
        }

        if ($events === []) {
            return '__undefined__';
        }

        // 3. Determine filter
        $filter = 'none';
        if (str_contains($l, '__inner_big__') || preg_match('/\bamount\s+is\s+at\s+least\s+10000\b/i', $l)) {
            $filter = 'amount_gte_10000';
        } elseif (str_contains($l, '__inner_small__') || preg_match('/\bamount\s+is\s+(?:at\s+most|no\s+more\s+than)\s+100\b/i', $l)) {
            $filter = 'amount_lte_100';
        } elseif (str_contains($l, 'first_seen') && (str_contains($l, 'missing') || str_contains($l, 'null')) || preg_match('/\bnew\s+payee|\bnever\s+paid\s+before\b/i', $l)) {
            $filter = 'first_seen_null';
        }

        // 4. Determine key field (check specific keys before generic customer/account)
        $key = null;
        if (preg_match('/\b(?:same\s+payee|same\s+counterparty|same\s+recipient|this\s+recipient|to\s+this\s+(?:same\s+)?payee|to\s+the\s+same\s+payee|to\s+the\s+payee|for\s+the\s+same\s+payee|counterparty\.account_id)\b/i', $l)) {
            $key = 'counterparty.account_id';
        } elseif (preg_match('/\b(?:of\s+the\s+same\s+device|from\s+the\s+same\s+device|on\s+the\s+same\s+device|on\s+this\s+device)\b/i', $l) || ($events === ['LOGIN_FAIL'] && str_contains($l, 'device') && !str_contains($l, 'different'))) {
            $key = 'device_id';
        } elseif (preg_match('/\b(?:of\s+the\s+same\s+card|on\s+the\s+same\s+card|same\s+card|this\s+card)\b/i', $l)) {
            $key = 'card_id';
        } elseif (preg_match('/\b(?:of\s+the\s+same\s+account|from\s+the\s+same\s+account|this\s+account|the\s+account)\b/i', $l)) {
            $key = 'account_id';
        } elseif (preg_match('/\b(?:of\s+the\s+same\s+customer|this\s+customer|the\s+customer|their\s+sim|their\s+latest)\b/i', $l)) {
            $key = 'customer.id';
        } else {
            // Unambiguous defaults by event type
            $key = match (true) {
                $events === ['CARD_TXN'] => 'card_id',
                $events === ['BILL_PAY'] => 'account_id',
                in_array('SIM_SWAP', $events, true),
                in_array('DEVICE_CHANGE', $events, true),
                in_array('PASSWORD_RESET', $events, true),
                in_array('LOGIN_FAIL', $events, true),
                in_array('LOGIN_OK', $events, true),
                in_array('LOGIN', $events, true) => 'customer.id',
                default => 'account_id',
            };
        }

        // 5. Window in minutes (0 for MINS_SINCE / LATEST)
        $window = 0;
        if ($metric !== 'MINS_SINCE' && !str_starts_with($metric, 'LATEST:')) {
            if (preg_match('/\b(\d+)\s+minutes?\b/i', $l, $wm)) {
                $window = (int)$wm[1];
            } else {
                return '__undefined__';
            }
        }

        // 6. Inclusivity of current event
        $inclusive = false;
        if (
            preg_match('/\bcurrent\s+(?:event|one|transfer|payment|cash-out)\s+also\s+counts\b/i', $l)
            || preg_match('/\bincluding\s+(?:the\s+current|this)\b/i', $l)
        ) {
            if (!preg_match('/\bdoes\s+not\s+count\b/i', $l)) {
                $inclusive = true;
            }
        }

        $sig = KeywordCatalog::signatureKey($metric, $events, $key, $filter, $window, $inclusive);
        return KeywordCatalog::FEATURE_SIGNATURES[$sig] ?? '__undefined__';
    }

    private function looksLikeExplicitValue(string $rhs): bool
    {
        $l = strtolower(trim($rhs));
        return str_starts_with($rhs, '__Q')
            || str_starts_with($l, 'the string ')
            || str_starts_with($l, 'the number ')
            || preg_match('/^-?\d+$/', $rhs) === 1
            || in_array($l, ['true', 'false', 'null'], true);
    }

    private function parseTypedValue(string $rhs, string $fact): mixed
    {
        $trimmed = trim($rhs, " \t\n\r\0\x0B.,");

        if (preg_match('/^__Q(\d+)__$/', $trimmed, $m)) {
            return $this->quotes[(int)$m[1]] ?? '';
        }
        if (preg_match('/^the\s+string\s+__Q(\d+)__$/i', $trimmed, $m)) {
            return $this->quotes[(int)$m[1]] ?? '';
        }
        if (preg_match('/^the\s+number\s+(-?\d+)$/i', $trimmed, $m)) {
            return (int)$m[1];
        }
        if (preg_match('/^(-?\d+)(?:\s*(?:Taka|minutes?|days?))?$/i', $trimmed, $m)) {
            return (int)$m[1];
        }
        $lower = strtolower($trimmed);
        if ($lower === 'true') {
            return true;
        }
        if ($lower === 'false') {
            return false;
        }
        if ($lower === 'null') {
            return null;
        }

        // Published enum plain-English mapping
        $enumMap = [
            'npsb' => 'NPSB', 'beftn' => 'BEFTN', 'rtgs' => 'RTGS', 'internal' => 'INTERNAL',
            'online' => 'ONLINE', 'pos' => 'POS', 'point of sale' => 'POS',
            'expat family customers' => 'EXPAT_FAMILY', 'expat family customer' => 'EXPAT_FAMILY', 'expat family' => 'EXPAT_FAMILY', 'expat_family' => 'EXPAT_FAMILY',
            'elderly customers' => 'ELDERLY', 'elderly customer' => 'ELDERLY', 'elderly' => 'ELDERLY',
            'salaried customers' => 'SALARIED', 'salaried customer' => 'SALARIED', 'salaried' => 'SALARIED',
            'student customers' => 'STUDENT', 'student customer' => 'STUDENT', 'student' => 'STUDENT',
            'business customers' => 'BUSINESS', 'business customer' => 'BUSINESS', 'business' => 'BUSINESS',
            'general customers' => 'GENERAL', 'general customer' => 'GENERAL', 'general' => 'GENERAL',
            '18-25' => '18-25', '26-35' => '26-35', '36-45' => '36-45', '46-59' => '46-59', '60+' => '60+',
            'fraud' => 'FRAUD', 'legit' => 'LEGIT',
            'a transfer' => 'TRANSFER', 'transfer' => 'TRANSFER',
            'an mfs cash-out' => 'MFS_CASHOUT', 'mfs cash-out' => 'MFS_CASHOUT', 'mfs_cashout' => 'MFS_CASHOUT',
            'a card payment' => 'CARD_TXN', 'card payment' => 'CARD_TXN', 'card_txn' => 'CARD_TXN',
            'a bill payment' => 'BILL_PAY', 'bill payment' => 'BILL_PAY', 'bill_pay' => 'BILL_PAY',
            'a salary credit' => 'SALARY_CREDIT', 'salary credit' => 'SALARY_CREDIT', 'salary_credit' => 'SALARY_CREDIT',
            'an incoming remittance' => 'REMITTANCE_IN', 'incoming remittance' => 'REMITTANCE_IN', 'remittance_in' => 'REMITTANCE_IN',
            'a login' => 'LOGIN', 'login' => 'LOGIN',
            'a device change' => 'DEVICE_CHANGE', 'device change' => 'DEVICE_CHANGE', 'device_change' => 'DEVICE_CHANGE',
            'a sim swap' => 'SIM_SWAP', 'sim swap' => 'SIM_SWAP', 'sim_swap' => 'SIM_SWAP',
            'a password reset' => 'PASSWORD_RESET', 'password reset' => 'PASSWORD_RESET', 'password_reset' => 'PASSWORD_RESET',
            'a beneficiary add' => 'BENEFICIARY_ADD', 'beneficiary add' => 'BENEFICIARY_ADD', 'beneficiary_add' => 'BENEFICIARY_ADD',
            'an analyst verdict' => 'ANALYST_VERDICT', 'analyst verdict' => 'ANALYST_VERDICT', 'analyst_verdict' => 'ANALYST_VERDICT',
        ];
        if (isset($enumMap[$lower])) {
            return $enumMap[$lower];
        }

        return $trimmed;
    }
}
