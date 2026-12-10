<?php
declare(strict_types=1);

/**
 * Exhaustive validation, 400/409/422 error-code, idempotency, and seq-non-consumption tests.
 */

$baseUrl = $argv[1] ?? 'http://127.0.0.1/byteCity';
$passed = 0;
$failed = 0;

function req(string $method, string $url, ?string $rawBody = null): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    ]);
    if ($rawBody !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $rawBody);
    }
    $raw = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$status, $raw];
}

function assertError(string $label, int $expectedStatus, string $expectedCode, array $resp): void
{
    global $passed, $failed;
    [$st, $raw] = $resp;
    $json = json_decode($raw, true);
    if ($st === $expectedStatus && is_array($json) && ($json['error'] ?? null) === $expectedCode) {
        $passed++;
        return;
    }
    $failed++;
    echo "[FAIL] {$label}: expected {$expectedStatus} {$expectedCode}, got {$st} {$raw}\n";
}

function assertStatus(string $label, int $expectedStatus, array $resp): array
{
    global $passed, $failed;
    [$st, $raw] = $resp;
    $json = json_decode($raw, true);
    if ($st === $expectedStatus && is_array($json)) {
        $passed++;
        return $json;
    }
    $failed++;
    echo "[FAIL] {$label}: expected HTTP {$expectedStatus}, got {$st} {$raw}\n";
    return [];
}

$sid = 'S-VAL-' . bin2hex(random_bytes(4));
$decide = $baseUrl . '/decide';

// 1. MALFORMED_JSON cases
assertError('empty body', 400, 'MALFORMED_JSON', req('POST', $decide, ''));
assertError('bad json', 400, 'MALFORMED_JSON', req('POST', $decide, '{bad'));
assertError('top-level array', 400, 'MALFORMED_JSON', req('POST', $decide, '[]'));
assertError('top-level string', 400, 'MALFORMED_JSON', req('POST', $decide, '"hello"'));
assertError('top-level null', 400, 'MALFORMED_JSON', req('POST', $decide, 'null'));

// 2. Envelope MISSING_FIELD / INVALID_FIELD / UNKNOWN_TYPE / UNKNOWN_SESSION
assertError('missing seq', 400, 'MISSING_FIELD', req('POST', $decide, json_encode([
    'session_id' => $sid, 'type' => 'SESSION_END', 'ts' => '2026-12-10T22:30:00+06:00', 'received_at' => '2026-12-10T22:30:00+06:00'
])));
assertError('null ts', 400, 'MISSING_FIELD', req('POST', $decide, json_encode([
    'session_id' => $sid, 'seq' => 1, 'type' => 'SESSION_END', 'ts' => null, 'received_at' => '2026-12-10T22:30:00+06:00'
])));
assertError('unknown type', 400, 'UNKNOWN_TYPE', req('POST', $decide, json_encode([
    'session_id' => $sid, 'seq' => 1, 'type' => 'CRYPTO_SWAP', 'ts' => '2026-12-10T22:30:00+06:00', 'received_at' => '2026-12-10T22:30:00+06:00'
])));
assertError('non-string type', 400, 'INVALID_FIELD', req('POST', $decide, json_encode([
    'session_id' => $sid, 'seq' => 1, 'type' => 99, 'ts' => '2026-12-10T22:30:00+06:00', 'received_at' => '2026-12-10T22:30:00+06:00'
])));
assertError('invalid calendar date', 400, 'INVALID_FIELD', req('POST', $decide, json_encode([
    'session_id' => $sid, 'seq' => 2, 'type' => 'SESSION_END', 'ts' => '2026-02-30T22:30:00+06:00', 'received_at' => '2026-02-30T22:30:00+06:00'
])));
assertError('non-+06:00 tz', 400, 'INVALID_FIELD', req('POST', $decide, json_encode([
    'session_id' => $sid, 'seq' => 2, 'type' => 'SESSION_END', 'ts' => '2026-12-10T22:30:00Z', 'received_at' => '2026-12-10T22:30:00+06:00'
])));
assertError('received_at < ts', 400, 'INVALID_FIELD', req('POST', $decide, json_encode([
    'session_id' => $sid, 'seq' => 2, 'type' => 'SESSION_END', 'ts' => '2026-12-10T22:30:05+06:00', 'received_at' => '2026-12-10T22:30:00+06:00'
])));
assertError('SESSION_START seq != 1', 400, 'INVALID_FIELD', req('POST', $decide, json_encode([
    'session_id' => $sid, 'seq' => 2, 'type' => 'SESSION_START', 'ts' => '2026-12-10T22:30:00+06:00', 'received_at' => '2026-12-10T22:30:00+06:00',
    'config' => [
        'night_start' => '2026-12-10T22:30:00+06:00', 'night_end' => '2026-12-11T04:00:00+06:00',
        'hold_capacity_per_hour' => 5, 'gap_timeout_ms' => 1500, 'accounts' => [],
        'rules' => ['version' => 'R1', 'default' => ['decision' => 'APPROVE', 'reason' => 'NONE'], 'rules' => []]
    ]
])));
assertError('unknown session', 400, 'UNKNOWN_SESSION', req('POST', $decide, json_encode([
    'session_id' => $sid, 'seq' => 2, 'type' => 'SESSION_END', 'ts' => '2026-12-10T22:30:00+06:00', 'received_at' => '2026-12-10T22:30:00+06:00'
])));

// 3. Create valid session
$startPayload = [
    'session_id' => $sid,
    'seq' => 1,
    'type' => 'SESSION_START',
    'ts' => '2026-12-10T22:30:00+06:00',
    'received_at' => '2026-12-10T22:30:00+06:00',
    'config' => [
        'night_start' => '2026-12-10T22:30:00+06:00',
        'night_end' => '2026-12-11T04:00:00+06:00',
        'hold_capacity_per_hour' => 5,
        'gap_timeout_ms' => 1500,
        'accounts' => [
            ['account_id' => 'A-1', 'customer_id' => 'C-1', 'balance' => 50000],
        ],
        'rules' => [
            'version' => 'R-1',
            'default' => ['decision' => 'APPROVE', 'reason' => 'NONE'],
            'rules' => [],
        ],
    ],
];
assertStatus('valid SESSION_START', 200, req('POST', $decide, json_encode($startPayload)));

$cust = [
    'id' => 'C-1', 'segment' => 'SALARIED', 'age_band' => '26-35',
    'account_age_days' => 100, 'last_active_days' => 1, 'avg_monthly_out' => 10000, 'home_geo' => 'Dhaka'
];

// 4. Invalid events at seq=2 MUST NOT consume seq=2
assertError('float amount 100.0', 400, 'INVALID_FIELD', req('POST', $decide, '{"session_id":"'.$sid.'","seq":2,"type":"BILL_PAY","ts":"2026-12-10T22:31:00+06:00","received_at":"2026-12-10T22:31:00+06:00","customer":'.json_encode($cust).',"account_id":"A-1","amount":100.0,"biller_category":"GAS"}'));
assertError('zero amount', 400, 'INVALID_FIELD', req('POST', $decide, json_encode([
    'session_id' => $sid, 'seq' => 2, 'type' => 'BILL_PAY', 'ts' => '2026-12-10T22:31:00+06:00', 'received_at' => '2026-12-10T22:31:00+06:00',
    'customer' => $cust, 'account_id' => 'A-1', 'amount' => 0, 'biller_category' => 'GAS'
])));
assertError('int for bool login.success', 400, 'INVALID_FIELD', req('POST', $decide, json_encode([
    'session_id' => $sid, 'seq' => 2, 'type' => 'LOGIN', 'ts' => '2026-12-10T22:31:00+06:00', 'received_at' => '2026-12-10T22:31:00+06:00',
    'customer' => $cust, 'device_id' => 'D-1', 'geo' => 'Dhaka', 'success' => 1
])));
assertError('missing counterparty.first_seen key', 400, 'MISSING_FIELD', req('POST', $decide, json_encode([
    'session_id' => $sid, 'seq' => 2, 'type' => 'TRANSFER', 'ts' => '2026-12-10T22:31:00+06:00', 'received_at' => '2026-12-10T22:31:00+06:00',
    'customer' => $cust, 'account_id' => 'A-1', 'amount' => 500, 'rail' => 'NPSB', 'device_id' => 'D-1', 'geo' => 'Dhaka',
    'counterparty' => ['account_id' => 'X-1', 'bank' => 'B', 'name' => 'N']
])));
assertError('invalid counterparty.first_seen date', 400, 'INVALID_FIELD', req('POST', $decide, json_encode([
    'session_id' => $sid, 'seq' => 2, 'type' => 'TRANSFER', 'ts' => '2026-12-10T22:31:00+06:00', 'received_at' => '2026-12-10T22:31:00+06:00',
    'customer' => $cust, 'account_id' => 'A-1', 'amount' => 500, 'rail' => 'NPSB', 'device_id' => 'D-1', 'geo' => 'Dhaka',
    'counterparty' => ['account_id' => 'X-1', 'bank' => 'B', 'name' => 'N', 'first_seen' => '2026-02-29']
])));
assertError('UNKNOWN_ACCOUNT sender', 400, 'UNKNOWN_ACCOUNT', req('POST', $decide, json_encode([
    'session_id' => $sid, 'seq' => 2, 'type' => 'BILL_PAY', 'ts' => '2026-12-10T22:31:00+06:00', 'received_at' => '2026-12-10T22:31:00+06:00',
    'customer' => $cust, 'account_id' => 'A-999', 'amount' => 500, 'biller_category' => 'GAS'
])));
assertError('UNKNOWN_ACCOUNT internal receiver', 400, 'UNKNOWN_ACCOUNT', req('POST', $decide, json_encode([
    'session_id' => $sid, 'seq' => 2, 'type' => 'TRANSFER', 'ts' => '2026-12-10T22:31:00+06:00', 'received_at' => '2026-12-10T22:31:00+06:00',
    'customer' => $cust, 'account_id' => 'A-1', 'amount' => 500, 'rail' => 'INTERNAL', 'device_id' => 'D-1', 'geo' => 'Dhaka',
    'counterparty' => ['account_id' => 'A-999', 'bank' => 'Byte City', 'name' => 'N', 'first_seen' => null]
])));

// 5. Valid seq=2 with absent memo + extra unknown field must succeed (meaning prior 400s did not consume seq=2)
$validSeq2 = [
    'session_id' => $sid, 'seq' => 2, 'type' => 'TRANSFER', 'ts' => '2026-12-10T22:31:00+06:00', 'received_at' => '2026-12-10T22:31:01+06:00',
    'customer' => $cust, 'account_id' => 'A-1', 'amount' => 500, 'rail' => 'NPSB', 'device_id' => 'D-1', 'geo' => 'Dhaka',
    'counterparty' => ['account_id' => 'X-1', 'bank' => 'B', 'name' => 'N', 'first_seen' => null],
    'extra_ignored_field' => ['nested' => 123]
];
$r2 = assertStatus('valid seq=2 after 400 errors', 200, req('POST', $decide, json_encode($validSeq2)));
if (($r2['balance_after'] ?? null) !== 49500) {
    $failed++;
    echo "[FAIL] balance_after seq=2 expected 49500, got " . json_encode($r2) . "\n";
} else {
    $passed++;
}

// 6. Reordered keys duplicate -> 200 idempotent; different payload -> 409 PAYLOAD_MISMATCH
$reorderedSeq2 = [
    'extra_ignored_field' => ['nested' => 123],
    'counterparty' => ['first_seen' => null, 'name' => 'N', 'bank' => 'B', 'account_id' => 'X-1'],
    'geo' => 'Dhaka', 'device_id' => 'D-1', 'rail' => 'NPSB', 'amount' => 500, 'account_id' => 'A-1',
    'customer' => $cust, 'received_at' => '2026-12-10T22:45:00+06:00', 'ts' => '2026-12-10T22:31:00+06:00',
    'type' => 'TRANSFER', 'seq' => 2, 'session_id' => $sid
];
$r2Dup = assertStatus('reordered keys duplicate seq=2 with different received_at', 200, req('POST', $decide, json_encode($reorderedSeq2)));
if ($r2Dup === $r2) {
    $passed++;
} else {
    $failed++;
    echo "[FAIL] reordered duplicate differed\n";
}

$dupStartDiffRecv = $startPayload;
$dupStartDiffRecv['received_at'] = '2026-12-10T22:46:00+06:00';
$r1Dup = assertStatus('SESSION_START duplicate with different received_at', 200, req('POST', $decide, json_encode($dupStartDiffRecv)));
if (($r1Dup['decision'] ?? '') === 'ACK') {
    $passed++;
} else {
    $failed++;
    echo "[FAIL] SESSION_START duplicate with different received_at\n";
}

$mismatchSeq2 = $validSeq2;
$mismatchSeq2['amount'] = 501;
assertError('PAYLOAD_MISMATCH on seq=2', 409, 'PAYLOAD_MISMATCH', req('POST', $decide, json_encode($mismatchSeq2)));
$mismatchTsSeq2 = $validSeq2;
$mismatchTsSeq2['ts'] = '2026-12-10T22:31:01+06:00';
assertError('PAYLOAD_MISMATCH on changed ts even when valid received_at', 409, 'PAYLOAD_MISMATCH', req('POST', $decide, json_encode($mismatchTsSeq2)));

// 7. COMPILATION_FAILED (422) on SESSION_START & RULES_UPDATE behavior
$sid422 = 'S-422-' . bin2hex(random_bytes(4));
$badStart = $startPayload;
$badStart['session_id'] = $sid422;
$badStart['config']['rules'] = [
    'version' => 'R-BAD',
    'default' => ['decision' => 'HOLD', 'reason' => 'CARD_TESTING'],
    'rules' => [
        ['id' => 'R-1', 'priority' => 1, 'enabled' => true, 'text' => 'Unparseable nonsense without stop or outcome.']
    ],
];
assertError('422 on invalid SESSION_START ruleset', 422, 'COMPILATION_FAILED', req('POST', $decide, json_encode($badStart)));
// Duplicate of 422 must also return 422
assertError('422 duplicate returns 422', 422, 'COMPILATION_FAILED', req('POST', $decide, json_encode($badStart)));
// Night still exists with accounts and default rule!
$after422 = assertStatus('money event after 422 SESSION_START uses default HOLD', 200, req('POST', $decide, json_encode([
    'session_id' => $sid422, 'seq' => 2, 'type' => 'BILL_PAY', 'ts' => '2026-12-10T22:32:00+06:00', 'received_at' => '2026-12-10T22:32:00+06:00',
    'customer' => $cust, 'account_id' => 'A-1', 'amount' => 1000, 'biller_category' => 'GAS'
])));
if (($after422['decision'] ?? '') === 'HOLD' && ($after422['reason_codes'] ?? []) === ['CARD_TESTING'] && ($after422['balance_after'] ?? null) === 49000) {
    $passed++;
} else {
    $failed++;
    echo "[FAIL] post-422 SESSION_START default behavior: " . json_encode($after422) . "\n";
}

// 8. COMPILATION_FAILED (422) on RULES_UPDATE keeps previous ruleset in force & consumes seq
$sidUpd422 = 'S-U422-' . bin2hex(random_bytes(4));
$updStart = $startPayload;
$updStart['session_id'] = $sidUpd422;
$updStart['config']['rules'] = [
    'version' => 'R-GOOD',
    'default' => ['decision' => 'APPROVE', 'reason' => 'NONE'],
    'rules' => [
        ['id' => 'R-KEEP', 'priority' => 1, 'enabled' => true, 'text' => 'If the amount is 500 or more, then hold it for the analysts as card testing, and don\'t check any further rules.']
    ],
];
assertStatus('RULES_UPDATE 422 setup', 200, req('POST', $decide, json_encode($updStart)));
$badUpdate = [
    'session_id' => $sidUpd422, 'seq' => 2, 'type' => 'RULES_UPDATE',
    'ts' => '2026-12-10T22:31:00+06:00', 'received_at' => '2026-12-10T22:31:00+06:00',
    'rules' => [
        'version' => 'R-BAD',
        'default' => ['decision' => 'DECLINE', 'reason' => 'NONE'],
        'rules' => [['id' => 'X', 'priority' => 1, 'enabled' => true, 'text' => 'broken rule text']],
    ],
];
assertError('422 on invalid RULES_UPDATE', 422, 'COMPILATION_FAILED', req('POST', $decide, json_encode($badUpdate)));
assertError('422 duplicate RULES_UPDATE', 422, 'COMPILATION_FAILED', req('POST', $decide, json_encode($badUpdate)));
$afterUpd422 = assertStatus('post-422 RULES_UPDATE keeps old ruleset R-KEEP', 200, req('POST', $decide, json_encode([
    'session_id' => $sidUpd422, 'seq' => 3, 'type' => 'BILL_PAY',
    'ts' => '2026-12-10T22:32:00+06:00', 'received_at' => '2026-12-10T22:32:00+06:00',
    'customer' => $cust, 'account_id' => 'A-1', 'amount' => 500, 'biller_category' => 'GAS'
])));
if (($afterUpd422['decision'] ?? '') === 'HOLD' && ($afterUpd422['matched_rules'] ?? []) === ['R-KEEP']) {
    $passed++;
} else {
    $failed++;
    echo "[FAIL] post-422 RULES_UPDATE behavior: " . json_encode($afterUpd422) . "\n";
}

echo "Validation tests: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
