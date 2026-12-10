<?php
declare(strict_types=1);

/**
 * End-to-end mechanics, bank pipeline, all 8 built-in facts, tricky f.* features,
 * hold capacity, analyst verdicts, freezes, >32-bit integers, and Bangla NFC tests.
 */

$baseUrl = $argv[1] ?? 'http://127.0.0.1/byteCity';
$decide = $baseUrl . '/decide';
$passed = 0;
$failed = 0;

function post(string $url, array $payload): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT => 10,
    ]);
    $raw = (string)curl_exec($ch);
    $st = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$st, json_decode($raw, true), $raw];
}

function assertTrue(bool $cond, string $label, mixed $detail = null): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        return;
    }
    $failed++;
    echo "[FAIL] {$label}" . ($detail !== null ? ' => ' . json_encode($detail, JSON_UNESCAPED_UNICODE) : '') . "\n";
}

$sid = 'S-MECH-' . bin2hex(random_bytes(4));
$c1 = ['id' => 'C-1', 'segment' => 'ELDERLY', 'age_band' => '60+', 'account_age_days' => 2000, 'last_active_days' => 5, 'avg_monthly_out' => 0, 'home_geo' => 'Rajshahi'];
$c2 = ['id' => 'C-2', 'segment' => 'BUSINESS', 'age_band' => '36-45', 'account_age_days' => 900, 'last_active_days' => 0, 'avg_monthly_out' => 100000, 'home_geo' => 'Dhaka'];

// Opening balance exceeds 32-bit INT (> 2,147,483,647)
$bigBalance = 5000000000;

[$st, $b] = post($decide, [
    'session_id' => $sid, 'seq' => 1, 'type' => 'SESSION_START',
    'ts' => '2026-12-10T22:30:00+06:00', 'received_at' => '2026-12-10T22:30:00+06:00',
    'config' => [
        'night_start' => '2026-12-10T22:30:00+06:00',
        'night_end' => '2026-12-11T04:00:00+06:00',
        'hold_capacity_per_hour' => 2,
        'gap_timeout_ms' => 1500,
        'accounts' => [
            ['account_id' => 'A-1', 'customer_id' => 'C-1', 'balance' => $bigBalance],
            ['account_id' => 'A-2', 'customer_id' => 'C-2', 'balance' => 1000],
        ],
        'rules' => [
            'version' => 'R-1',
            'default' => ['decision' => 'APPROVE', 'reason' => 'NONE'],
            'rules' => [
                [
                    'id' => 'R-DISABLED', 'priority' => 1, 'enabled' => false,
                    'text' => 'If the number of earlier bill payments of the same account in the 20 minutes before this event is 1 or more, then decline it as card testing, and don\'t check any further rules.'
                ],
                [
                    'id' => 'R-CONFIRMED', 'priority' => 5, 'enabled' => true,
                    'text' => 'If analysts have confirmed this payee as a fraudster, then decline it as a social engineering scam, freeze the account, and don\'t check any further rules.'
                ],
                [
                    'id' => 'R-MEMO-NFC', 'priority' => 10, 'enabled' => true,
                    'text' => "If both the memo contains any of these, ignoring case: \"কোড\" and the customer's available balance just before this event is 1000 or more, then hold it for the analysts as a social engineering scam, and keep checking the rest."
                ],
                [
                    'id' => 'R-FACTS-PROBE', 'priority' => 20, 'enabled' => true,
                    'text' => 'If all of these: the hour in Dhaka is 99 or more, the percentage of average monthly outgoing is 999999999999 or more, whether the geo is the customer\'s home geo equals false, days ago the customer first paid this payee is 999 or more, the minutes since this customer last added this payee as a beneficiary is 0 or more, the number of earlier card payments of the same card in the 30 minutes before this event is 1 or more, the memo of the latest earlier transfer of the same account is not equal to "nope", and it is not the case that the customer\'s risk score is more than 10, then hold it for the analysts as mule activity, and keep checking the rest.'
                ],
            ],
        ],
    ],
]);
assertTrue($st === 200, 'SESSION_START', $b);

// seq 2: BENEFICIARY_ADD C-1 adds A-2 at 22:40:00
[$st, $b] = post($decide, [
    'session_id' => $sid, 'seq' => 2, 'type' => 'BENEFICIARY_ADD',
    'ts' => '2026-12-10T22:40:00+06:00', 'received_at' => '2026-12-10T22:40:00+06:00',
    'customer' => $c1,
    'beneficiary' => ['account_id' => 'A-2', 'bank' => 'Byte City', 'name' => 'Bob']
]);
assertTrue($st === 200 && $b['decision'] === 'ACK', 'BENEFICIARY_ADD', $b);

// seq 3: TRANSFER from A-1 to A-2 (INTERNAL) with NFD decomposed Bangla memo "ক\u{09C7}\u{09BE}ড"
// Should match R-MEMO-NFC (HOLD #1 in hour 22), AND R-FACTS-PROBE checks all facts including not(undefined > 10) = true?
// Wait: R-FACTS-PROBE requires ALL conditions including hour >= 99, so R-FACTS-PROBE won't match,
// BUT all enabled rules' non-event.* facts MUST be in `facts`, while R-DISABLED's `f.bills_20m` MUST NOT be in `facts`!
$nfdMemo = "জরুরি \u{0995}\u{09C7}\u{09BE}\u{09A1} দিন"; // ক + ে + া + ড -> NFC কোড
[$st, $b] = post($decide, [
    'session_id' => $sid, 'seq' => 3, 'type' => 'TRANSFER',
    'ts' => '2026-12-10T22:55:30+06:00', 'received_at' => '2026-12-10T22:55:31+06:00',
    'customer' => $c1, 'account_id' => 'A-1', 'amount' => 500, 'rail' => 'INTERNAL',
    'device_id' => 'D-1', 'geo' => 'Dhaka',
    'counterparty' => ['account_id' => 'A-2', 'bank' => 'Byte City', 'name' => 'Bob', 'first_seen' => '2026-12-09'],
    'memo' => $nfdMemo,
]);
assertTrue($st === 200 && $b['decision'] === 'HOLD', 'NFD Bangla memo HOLD #1', $b);
assertTrue($b['matched_rules'] === ['R-MEMO-NFC'], 'Matched R-MEMO-NFC', $b);
assertTrue($b['balance_after'] === $bigBalance - 500, '64-bit balance_after after hold', $b);
assertTrue(($b['facts']['account.balance'] ?? null) === $bigBalance, 'account.balance > 32-bit', $b['facts']);
assertTrue(($b['facts']['txn.hour'] ?? null) === 22, 'txn.hour == 22', $b['facts']);
assertTrue(($b['facts']['txn.geo_is_home'] ?? null) === false, 'txn.geo_is_home == false', $b['facts']);
assertTrue(($b['facts']['txn.amount_pct_of_monthly_avg'] ?? null) === 50000, 'avg_monthly_out=0 -> max(1,0)=1 => 500*100=50000', $b['facts']);
assertTrue(($b['facts']['counterparty.first_seen_days'] ?? null) === 1, 'Dhaka calendar day diff == 1', $b['facts']);
assertTrue(($b['facts']['counterparty.mins_since_beneficiary_add'] ?? null) === 15, '15m30s rounded down == 15', $b['facts']);
assertTrue(($b['facts']['counterparty.confirmed_fraud'] ?? null) === false, 'confirmed_fraud == false', $b['facts']);
assertTrue(array_key_exists('f.card_30m', $b['facts']) && $b['facts']['f.card_30m'] === null, 'f.card_30m on TRANSFER (no card_id) MUST be null', $b['facts']);
assertTrue(array_key_exists('f.last_memo', $b['facts']) && $b['facts']['f.last_memo'] === null, 'f.last_memo null when no earlier transfer', $b['facts']);
assertTrue(!array_key_exists('f.bills_20m', $b['facts']), 'Disabled rule fact f.bills_20m omitted', $b['facts']);

// seq 4: Check receiver A-2 still has 1000 because seq 3 is HELD (not yet LEGIT)
// Also test BILL_PAY on A-2 where txn.geo_is_home is missing (null), f.last_memo is null (no card_id/etc.), and not(missing)
[$st, $b] = post($decide, [
    'session_id' => $sid, 'seq' => 4, 'type' => 'BILL_PAY',
    'ts' => '2026-12-10T22:56:00+06:00', 'received_at' => '2026-12-10T22:56:00+06:00',
    'customer' => $c2, 'account_id' => 'A-2', 'amount' => 200, 'biller_category' => 'ELECTRICITY',
]);
assertTrue($st === 200 && $b['decision'] === 'APPROVE' && $b['balance_after'] === 800, 'A-2 held transfer not credited yet', $b);
assertTrue(array_key_exists('txn.geo_is_home', $b['facts']) && $b['facts']['txn.geo_is_home'] === null, 'txn.geo_is_home missing on BILL_PAY', $b['facts']);

// seq 5: ANALYST_VERDICT LEGIT on seq 3 -> credits A-2 by 500 (800 + 500 = 1300)
[$st, $b] = post($decide, [
    'session_id' => $sid, 'seq' => 5, 'type' => 'ANALYST_VERDICT',
    'ts' => '2026-12-10T22:57:00+06:00', 'received_at' => '2026-12-10T22:57:00+06:00',
    'ref_seq' => 3, 'verdict' => 'LEGIT',
]);
assertTrue($st === 200 && $b['decision'] === 'ACK', 'ANALYST_VERDICT LEGIT ACK', $b);

// seq 6: Second HOLD in hour 22 (seq 6, uses capacity slot 2 of 2) - also tests f.last_memo from seq 3!
[$st, $b] = post($decide, [
    'session_id' => $sid, 'seq' => 6, 'type' => 'TRANSFER',
    'ts' => '2026-12-10T22:58:00+06:00', 'received_at' => '2026-12-10T22:58:00+06:00',
    'customer' => $c2, 'account_id' => 'A-2', 'amount' => 1100, 'rail' => 'NPSB',
    'device_id' => 'D-2', 'geo' => 'Dhaka',
    'counterparty' => ['account_id' => 'X-FRAUD', 'bank' => 'External', 'name' => 'Scam', 'first_seen' => null],
    'memo' => $nfdMemo,
]);
assertTrue($st === 200 && $b['decision'] === 'HOLD' && $b['balance_after'] === 200, 'A-2 credited to 1300 then held 1100 -> 200', $b);

// seq 7: ANALYST_VERDICT FRAUD on seq 6 -> returns 1100 to A-2 (back to 1300) & marks X-FRAUD confirmed_fraud,
// BUT hold capacity in hour 22 does NOT come back!
[$st, $b] = post($decide, [
    'session_id' => $sid, 'seq' => 7, 'type' => 'ANALYST_VERDICT',
    'ts' => '2026-12-10T22:58:30+06:00', 'received_at' => '2026-12-10T22:58:30+06:00',
    'ref_seq' => 6, 'verdict' => 'FRAUD',
]);
assertTrue($st === 200, 'ANALYST_VERDICT FRAUD on seq 6', $b);

// seq 8: Another HOLD in hour 22 (to non-fraud X-OK) -> hold capacity (2/2) exceeded -> APPROVE with HOLD_CAPACITY_EXCEEDED!
// Also verifies f.last_memo of A-2 is $nfdMemo from seq 6!
[$st, $b] = post($decide, [
    'session_id' => $sid, 'seq' => 8, 'type' => 'TRANSFER',
    'ts' => '2026-12-10T22:59:00+06:00', 'received_at' => '2026-12-10T22:59:00+06:00',
    'customer' => $c2, 'account_id' => 'A-2', 'amount' => 100, 'rail' => 'NPSB',
    'device_id' => 'D-2', 'geo' => 'Dhaka',
    'counterparty' => ['account_id' => 'X-OK', 'bank' => 'External', 'name' => 'Ok', 'first_seen' => null],
    'memo' => $nfdMemo,
]);
assertTrue(
    $st === 200 && $b['decision'] === 'APPROVE' && $b['reason_codes'] === ['HOLD_CAPACITY_EXCEEDED']
    && $b['matched_rules'] === ['R-MEMO-NFC'] && $b['balance_after'] === 1200,
    'Hold capacity exceeded -> APPROVE + HOLD_CAPACITY_EXCEEDED + matched_rules kept',
    $b
);
assertTrue(($b['facts']['f.last_memo'] ?? null) === $nfdMemo, 'f.last_memo from seq 6', $b['facts']);

// seq 9: Transfer in NEW Dhaka hour (23:00:00) to X-FRAUD -> triggers R-CONFIRMED (DECLINE + FREEZE)
[$st, $b] = post($decide, [
    'session_id' => $sid, 'seq' => 9, 'type' => 'TRANSFER',
    'ts' => '2026-12-10T23:00:00+06:00', 'received_at' => '2026-12-10T23:00:00+06:00',
    'customer' => $c2, 'account_id' => 'A-2', 'amount' => 100, 'rail' => 'NPSB',
    'device_id' => 'D-2', 'geo' => 'Dhaka',
    'counterparty' => ['account_id' => 'X-FRAUD', 'bank' => 'External', 'name' => 'Scam', 'first_seen' => null],
    'memo' => null,
]);
assertTrue(
    $st === 200 && $b['decision'] === 'DECLINE' && $b['reason_codes'] === ['SOCIAL_ENGINEERING_SCAM']
    && $b['actions'] === [['type' => 'FREEZE', 'account_id' => 'A-2']] && $b['balance_after'] === 1200,
    'Confirmed fraud triggers DECLINE + FREEZE on A-2',
    $b
);

// seq 10: Later money-out on frozen A-2 -> Step 2 DECLINE ACCOUNT_FROZEN
[$st, $b] = post($decide, [
    'session_id' => $sid, 'seq' => 10, 'type' => 'BILL_PAY',
    'ts' => '2026-12-10T23:01:00+06:00', 'received_at' => '2026-12-10T23:01:00+06:00',
    'customer' => $c2, 'account_id' => 'A-2', 'amount' => 50, 'biller_category' => 'GAS',
]);
assertTrue($st === 200 && $b['decision'] === 'DECLINE' && $b['reason_codes'] === ['ACCOUNT_FROZEN'] && $b['matched_rules'] === [] && $b['actions'] === [], 'Frozen account Step 2 DECLINE', $b);

// seq 11: Money-in (SALARY_CREDIT) into frozen A-2 MUST still credit!
[$st, $b] = post($decide, [
    'session_id' => $sid, 'seq' => 11, 'type' => 'SALARY_CREDIT',
    'ts' => '2026-12-10T23:02:00+06:00', 'received_at' => '2026-12-10T23:02:00+06:00',
    'customer' => $c2, 'account_id' => 'A-2', 'amount' => 5000, 'source' => 'TechCorp',
]);
assertTrue($st === 200 && $b['decision'] === 'APPROVE' && $b['balance_after'] === 6200, 'Money-in into frozen account still credits', $b);

// seq 12: Insufficient funds on A-1? Wait: A-1 has ~5B. Update rules to test empty facts {} and code-point tie-break + inclusive features!
[$st, $b] = post($decide, [
    'session_id' => $sid, 'seq' => 12, 'type' => 'RULES_UPDATE',
    'ts' => '2026-12-10T23:05:00+06:00', 'received_at' => '2026-12-10T23:05:00+06:00',
    'rules' => [
        'version' => 'R-2',
        'default' => ['decision' => 'APPROVE', 'reason' => 'NONE'],
        'rules' => [
            [
                'id' => 'R-b', 'priority' => 10, 'enabled' => true,
                'text' => 'If the amount is 10 or more, then hold it for the analysts as mule activity, and keep checking the rest.'
            ],
            [
                'id' => 'R-A', 'priority' => 10, 'enabled' => true,
                'text' => 'If the amount is 10 or more, then approve it with no fraud reason, and keep checking the rest.'
            ],
        ],
    ],
]);
assertTrue($st === 200, 'RULES_UPDATE R-2', $b);

// seq 13: Only event.amount referenced -> facts MUST be "{}" (JSON object!), R-A (codepoint 'A' < 'b') precedes R-b, HOLD > APPROVE -> HOLD
[$st, $b, $raw13] = post($decide, [
    'session_id' => $sid, 'seq' => 13, 'type' => 'MFS_CASHOUT',
    'ts' => '2026-12-10T23:06:00+06:00', 'received_at' => '2026-12-10T23:06:00+06:00',
    'customer' => $c1, 'account_id' => 'A-1', 'amount' => 100, 'agent_id' => 'AG-1', 'geo' => 'Rajshahi',
]);
assertTrue($st === 200 && $b['matched_rules'] === ['R-A', 'R-b'] && $b['decision'] === 'HOLD', 'Codepoint tie-break R-A before R-b', $b);
assertTrue(str_contains($raw13, '"facts":{}'), 'Empty facts encoded as JSON object {} (not [])', $raw13);

// seq 14: Insufficient funds on A-1 (amount > balance) -> Step 3 DECLINE INSUFFICIENT_FUNDS
[$st, $b] = post($decide, [
    'session_id' => $sid, 'seq' => 14, 'type' => 'BILL_PAY',
    'ts' => '2026-12-10T23:07:00+06:00', 'received_at' => '2026-12-10T23:07:00+06:00',
    'customer' => $c1, 'account_id' => 'A-1', 'amount' => $bigBalance + 1000, 'biller_category' => 'GAS',
]);
assertTrue($st === 200 && $b['decision'] === 'DECLINE' && $b['reason_codes'] === ['INSUFFICIENT_FUNDS'] && $b['matched_rules'] === [], 'Insufficient funds Step 3', $b);

// seq 15: ANALYST_VERDICT FRAUD on seq 8 (which was APPROVE, NOT HOLD!) -> still marks X-OK as confirmed_fraud!
[$st, $b] = post($decide, [
    'session_id' => $sid, 'seq' => 15, 'type' => 'ANALYST_VERDICT',
    'ts' => '2026-12-10T23:08:00+06:00', 'received_at' => '2026-12-10T23:08:00+06:00',
    'ref_seq' => 8, 'verdict' => 'FRAUD',
]);
assertTrue($st === 200, 'ANALYST_VERDICT FRAUD on approved seq 8', $b);

// Verify X-OK is now confirmed_fraud via RULES_UPDATE back to confirmed_fraud check
[$st, $b] = post($decide, [
    'session_id' => $sid, 'seq' => 16, 'type' => 'RULES_UPDATE',
    'ts' => '2026-12-10T23:09:00+06:00', 'received_at' => '2026-12-10T23:09:00+06:00',
    'rules' => [
        'version' => 'R-3',
        'default' => ['decision' => 'APPROVE', 'reason' => 'NONE'],
        'rules' => [
            [
                'id' => 'R-CF', 'priority' => 1, 'enabled' => true,
                'text' => 'If analysts have confirmed this payee as a fraudster, then decline it as a social engineering scam, and don\'t check any further rules.'
            ],
        ],
    ],
]);
assertTrue($st === 200, 'RULES_UPDATE R-3', $b);

[$st, $b] = post($decide, [
    'session_id' => $sid, 'seq' => 17, 'type' => 'TRANSFER',
    'ts' => '2026-12-10T23:10:00+06:00', 'received_at' => '2026-12-10T23:10:00+06:00',
    'customer' => $c1, 'account_id' => 'A-1', 'amount' => 100, 'rail' => 'NPSB',
    'device_id' => 'D-1', 'geo' => 'Rajshahi',
    'counterparty' => ['account_id' => 'X-OK', 'bank' => 'External', 'name' => 'Ok', 'first_seen' => null],
]);
assertTrue($st === 200 && $b['decision'] === 'DECLINE' && ($b['facts']['counterparty.confirmed_fraud'] ?? null) === true, 'FRAUD verdict on approved transfer sets confirmed_fraud=true', $b);

// seq 18-19: Test strict operator/type mismatches, not(missing), empty "", and post-stop enabled rule facts!
[$st, $b] = post($decide, [
    'session_id' => $sid, 'seq' => 18, 'type' => 'RULES_UPDATE',
    'ts' => '2026-12-10T23:11:00+06:00', 'received_at' => '2026-12-10T23:11:00+06:00',
    'rules' => [
        'version' => 'R-4',
        'default' => ['decision' => 'APPROVE', 'reason' => 'NONE'],
        'rules' => [
            [
                'id' => 'R-OPS-FALSE', 'priority' => 1, 'enabled' => true,
                'text' => 'If any one of these: whether the payee is new equals the number 1, whether the payee is new is not equal to the number 1, the amount equals the string "100", the amount is one of the string "100", the amount contains any of these, ignoring case: "10", the memo is missing or null, or the memo contains any of an empty list of values, which is never true, then decline it as mule activity, and don\'t check any further rules.'
            ],
            [
                'id' => 'R-OPS-TRUE', 'priority' => 2, 'enabled' => true,
                'text' => 'If all of these: the amount is none of the string "100" or true, the memo contains any of these, ignoring case: "", the amount is none of an empty list of values, which is always true, and it is not the case that the memo of the latest earlier transfer of the same account is not equal to "nope", then hold it for the analysts as card testing, and don\'t check any further rules.'
            ],
            [
                'id' => 'R-AFTER-STOP', 'priority' => 3, 'enabled' => true,
                'text' => 'If the number of earlier bill payments of the same account in the 20 minutes before this event is 1 or more, then decline it as card testing, and don\'t check any further rules.'
            ],
        ],
    ],
]);
assertTrue($st === 200, 'RULES_UPDATE R-4', $b);

[$st, $b] = post($decide, [
    'session_id' => $sid, 'seq' => 19, 'type' => 'TRANSFER',
    'ts' => '2026-12-10T23:12:00+06:00', 'received_at' => '2026-12-10T23:12:00+06:00',
    'customer' => $c1, 'account_id' => 'A-1', 'amount' => 100, 'rail' => 'NPSB',
    'device_id' => 'D-1', 'geo' => 'Rajshahi',
    'counterparty' => ['account_id' => 'X-NEW', 'bank' => 'External', 'name' => 'New', 'first_seen' => null],
    'memo' => '',
]);
assertTrue(
    $st === 200 && $b['decision'] === 'HOLD' && $b['matched_rules'] === ['R-OPS-TRUE'],
    'Strict type checks + empty string memo + not(missing neq) match R-OPS-TRUE only',
    $b
);
assertTrue(
    array_key_exists('f.bills_20m', $b['facts']),
    'Fact f.bills_20m from enabled rule AFTER stop:true still included in facts',
    $b['facts']
);

// seq 20-23: Several matched rules (DECLINE > HOLD > APPROVE) and reason_codes ONLY from winning decision rules!
[$st, $b] = post($decide, [
    'session_id' => $sid, 'seq' => 20, 'type' => 'RULES_UPDATE',
    'ts' => '2026-12-10T23:13:00+06:00', 'received_at' => '2026-12-10T23:13:00+06:00',
    'rules' => [
        'version' => 'R-5',
        'default' => ['decision' => 'APPROVE', 'reason' => 'NONE'],
        'rules' => [
            [
                'id' => 'R-H1', 'priority' => 1, 'enabled' => true,
                'text' => 'If the amount is 50 or more, then hold it for the analysts as mule activity, and keep checking the rest.'
            ],
            [
                'id' => 'R-D1', 'priority' => 2, 'enabled' => true,
                'text' => 'If the amount is 100 or more, then decline it as account takeover, and keep checking the rest.'
            ],
            [
                'id' => 'R-H2', 'priority' => 3, 'enabled' => true,
                'text' => 'If the amount is 50 or more, then hold it for the analysts as card testing, and keep checking the rest.'
            ],
            [
                'id' => 'R-D2', 'priority' => 4, 'enabled' => true,
                'text' => 'If the amount is 100 or more, then decline it as dormant reactivation, and don\'t check any further rules.'
            ],
        ],
    ],
]);
assertTrue($st === 200, 'RULES_UPDATE R-5', $b);

[$st, $b] = post($decide, [
    'session_id' => $sid, 'seq' => 21, 'type' => 'BILL_PAY',
    'ts' => '2026-12-10T23:14:00+06:00', 'received_at' => '2026-12-10T23:14:00+06:00',
    'customer' => $c1, 'account_id' => 'A-1', 'amount' => 100, 'biller_category' => 'GAS',
]);
assertTrue(
    $st === 200 && $b['decision'] === 'DECLINE'
    && $b['matched_rules'] === ['R-H1', 'R-D1', 'R-H2', 'R-D2']
    && $b['reason_codes'] === ['ACCOUNT_TAKEOVER', 'DORMANT_REACTIVATION'],
    'Multi-match winning decision DECLINE filters reason_codes to DECLINE rules only',
    $b
);

[$st, $b] = post($decide, [
    'session_id' => $sid, 'seq' => 22, 'type' => 'RULES_UPDATE',
    'ts' => '2026-12-10T23:15:00+06:00', 'received_at' => '2026-12-10T23:15:00+06:00',
    'rules' => [
        'version' => 'R-6',
        'default' => ['decision' => 'APPROVE', 'reason' => 'NONE'],
        'rules' => [
            [
                'id' => 'R-H-ONLY', 'priority' => 1, 'enabled' => true,
                'text' => 'If the amount is 50 or more, then hold it for the analysts as mule activity, and keep checking the rest.'
            ],
            [
                'id' => 'R-D-NONE', 'priority' => 2, 'enabled' => true,
                'text' => 'If the amount is 100 or more, then decline it with no fraud reason, and keep checking the rest.'
            ],
        ],
    ],
]);
assertTrue($st === 200, 'RULES_UPDATE R-6', $b);

[$st, $b] = post($decide, [
    'session_id' => $sid, 'seq' => 23, 'type' => 'BILL_PAY',
    'ts' => '2026-12-10T23:16:00+06:00', 'received_at' => '2026-12-10T23:16:00+06:00',
    'customer' => $c1, 'account_id' => 'A-1', 'amount' => 100, 'biller_category' => 'GAS',
]);
assertTrue(
    $st === 200 && $b['decision'] === 'DECLINE'
    && $b['matched_rules'] === ['R-H-ONLY', 'R-D-NONE']
    && $b['reason_codes'] === ['NONE'],
    'Winning DECLINE with NONE reason does NOT fall back to HOLD rule reason MULE_ACTIVITY',
    $b
);

echo "Mechanics tests: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
