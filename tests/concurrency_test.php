<?php
declare(strict_types=1);

/**
 * Concurrency, rush-hour serialization, gap-timeout OOO skipping, duplicate-while-pending,
 * late copy STALE_SEQ, and multi-session isolation stress tests against live Apache + MySQL.
 */

$baseUrl = $argv[1] ?? 'http://127.0.0.1/byteCity';
$decide = $baseUrl . '/decide';
$passed = 0;
$failed = 0;

function postOne(string $url, array $payload): array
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

function runMulti(array $requests): array
{
    $mh = curl_multi_init();
    $handles = [];
    foreach ($requests as $key => $req) {
        if (!empty($req['delay_us'])) {
            usleep((int)$req['delay_us']);
        }
        $ch = curl_init($req['url']);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($req['payload'], JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT => 12,
        ]);
        curl_multi_add_handle($mh, $ch);
        $handles[$key] = $ch;
        do {
            $mrc = curl_multi_exec($mh, $running);
        } while ($mrc === CURLM_CALL_MULTI_PERFORM);
    }

    do {
        $mrc = curl_multi_exec($mh, $running);
        if ($running > 0) {
            curl_multi_select($mh, 0.05);
        }
    } while ($running > 0);

    $results = [];
    foreach ($handles as $key => $ch) {
        $raw = (string)curl_multi_getcontent($ch);
        $st = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $results[$key] = [$st, json_decode($raw, true), $raw];
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }
    curl_multi_close($mh);
    return $results;
}

function assertCheck(bool $cond, string $label, mixed $detail = null): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        return;
    }
    $failed++;
    echo "[FAIL] {$label}" . ($detail !== null ? ' => ' . json_encode($detail, JSON_UNESCAPED_UNICODE) : '') . "\n";
}

$c1 = ['id' => 'C-1', 'segment' => 'SALARIED', 'age_band' => '26-35', 'account_age_days' => 500, 'last_active_days' => 1, 'avg_monthly_out' => 50000, 'home_geo' => 'Dhaka'];

// =========================================================================
// TEST 1: 30-request rush hour on ONE account with balance 10000 (each 1000)
// Shuffled arrival order! Zero overdrafts allowed!
// =========================================================================
$sidRush = 'S-RUSH-' . bin2hex(random_bytes(4));
[$st] = postOne($decide, [
    'session_id' => $sidRush, 'seq' => 1, 'type' => 'SESSION_START',
    'ts' => '2026-12-10T22:00:00+06:00', 'received_at' => '2026-12-10T22:00:00+06:00',
    'config' => [
        'night_start' => '2026-12-10T22:00:00+06:00', 'night_end' => '2026-12-11T04:00:00+06:00',
        'hold_capacity_per_hour' => 5, 'gap_timeout_ms' => 1500,
        'accounts' => [['account_id' => 'A-1', 'customer_id' => 'C-1', 'balance' => 10000]],
        'rules' => ['version' => 'R1', 'default' => ['decision' => 'APPROVE', 'reason' => 'NONE'], 'rules' => []],
    ],
]);
assertCheck($st === 200, 'Rush session start');

$seqs = range(2, 31);
shuffle($seqs);
$rushReqs = [];
foreach ($seqs as $s) {
    $sec = str_pad((string)$s, 2, '0', STR_PAD_LEFT);
    $rushReqs[$s] = [
        'url' => $decide,
        'payload' => [
            'session_id' => $sidRush, 'seq' => $s, 'type' => 'BILL_PAY',
            'ts' => "2026-12-10T22:01:{$sec}+06:00",
            'received_at' => "2026-12-10T22:01:{$sec}+06:00",
            'customer' => $c1, 'account_id' => 'A-1', 'amount' => 1000, 'biller_category' => 'GAS',
        ],
    ];
}
$t0 = microtime(true);
$rushRes = runMulti($rushReqs);
$rushElapsed = microtime(true) - $t0;
assertCheck($rushElapsed < 6.0, "30-request shuffled rush hour completed in " . round($rushElapsed, 2) . "s (<6s)");

$approvedCount = 0;
$insufficientCount = 0;
for ($s = 2; $s <= 31; $s++) {
    [$rst, $rbody, $rraw] = $rushRes[$s];
    assertCheck($rst === 200, "Rush seq {$s} HTTP 200", [$rst, substr((string)$rraw, 0, 200)]);
    if ($s <= 11) {
        $expectedBal = 10000 - (($s - 1) * 1000);
        if (($rbody['decision'] ?? '') === 'APPROVE' && ($rbody['balance_after'] ?? -1) === $expectedBal) {
            $approvedCount++;
        }
    } else {
        if (($rbody['decision'] ?? '') === 'DECLINE' && ($rbody['reason_codes'] ?? []) === ['INSUFFICIENT_FUNDS'] && ($rbody['balance_after'] ?? -1) === 0) {
            $insufficientCount++;
        }
    }
}
assertCheck($approvedCount === 10 && $insufficientCount === 20, "Rush hour exact balances: 10 APPROVE + 20 INSUFFICIENT_FUNDS (got {$approvedCount}/{$insufficientCount})");

// =========================================================================
// TEST 2: Consecutive dropped seqs [2, 3, 4] + waiting [5, 6] + late copy 409 STALE_SEQ
// =========================================================================
$sidDrop = 'S-DROP-' . bin2hex(random_bytes(4));
[$st] = postOne($decide, [
    'session_id' => $sidDrop, 'seq' => 1, 'type' => 'SESSION_START',
    'ts' => '2026-12-10T22:00:00+06:00', 'received_at' => '2026-12-10T22:00:00+06:00',
    'config' => [
        'night_start' => '2026-12-10T22:00:00+06:00', 'night_end' => '2026-12-11T04:00:00+06:00',
        'hold_capacity_per_hour' => 5, 'gap_timeout_ms' => 1500,
        'accounts' => [['account_id' => 'A-1', 'customer_id' => 'C-1', 'balance' => 5000]],
        'rules' => ['version' => 'R1', 'default' => ['decision' => 'APPROVE', 'reason' => 'NONE'], 'rules' => []],
    ],
]);
assertCheck($st === 200, 'Drop session start');

$tDrop0 = microtime(true);
$dropRes = runMulti([
    5 => [
        'url' => $decide,
        'payload' => [
            'session_id' => $sidDrop, 'seq' => 5, 'type' => 'BILL_PAY',
            'ts' => '2026-12-10T22:05:00+06:00', 'received_at' => '2026-12-10T22:05:00+06:00',
            'customer' => $c1, 'account_id' => 'A-1', 'amount' => 1000, 'biller_category' => 'GAS',
        ],
    ],
    6 => [
        'url' => $decide, 'delay_us' => 50000,
        'payload' => [
            'session_id' => $sidDrop, 'seq' => 6, 'type' => 'BILL_PAY',
            'ts' => '2026-12-10T22:06:00+06:00', 'received_at' => '2026-12-10T22:06:00+06:00',
            'customer' => $c1, 'account_id' => 'A-1', 'amount' => 500, 'biller_category' => 'GAS',
        ],
    ],
]);
$dropElapsed = microtime(true) - $tDrop0;
assertCheck($dropElapsed >= 1.4 && $dropElapsed < 3.5, "Multi-dropped seqs [2,3,4] resolved in " . round($dropElapsed, 2) . "s (~1.5s, <8s)");
assertCheck($dropRes[5][0] === 200 && ($dropRes[5][1]['balance_after'] ?? null) === 4000, 'seq 5 ran after gap give-up -> bal 4000', $dropRes[5]);
assertCheck($dropRes[6][0] === 200 && ($dropRes[6][1]['balance_after'] ?? null) === 3500, 'seq 6 ran immediately after seq 5 -> bal 3500', $dropRes[6]);

// Late copy of dropped seq 3 arrives -> 409 STALE_SEQ
[$lateSt, $lateBody] = postOne($decide, [
    'session_id' => $sidDrop, 'seq' => 3, 'type' => 'BILL_PAY',
    'ts' => '2026-12-10T22:03:00+06:00', 'received_at' => '2026-12-10T22:10:00+06:00',
    'customer' => $c1, 'account_id' => 'A-1', 'amount' => 1000, 'biller_category' => 'GAS',
]);
assertCheck($lateSt === 409 && ($lateBody['error'] ?? '') === 'STALE_SEQ', 'Late copy of dropped seq 3 returns 409 STALE_SEQ', [$lateSt, $lateBody]);

// =========================================================================
// TEST 3: Duplicate arriving while original is PENDING on an OOO gap
// =========================================================================
$sidDup = 'S-DUPW-' . bin2hex(random_bytes(4));
[$st] = postOne($decide, [
    'session_id' => $sidDup, 'seq' => 1, 'type' => 'SESSION_START',
    'ts' => '2026-12-10T22:00:00+06:00', 'received_at' => '2026-12-10T22:00:00+06:00',
    'config' => [
        'night_start' => '2026-12-10T22:00:00+06:00', 'night_end' => '2026-12-11T04:00:00+06:00',
        'hold_capacity_per_hour' => 5, 'gap_timeout_ms' => 1500,
        'accounts' => [['account_id' => 'A-1', 'customer_id' => 'C-1', 'balance' => 5000]],
        'rules' => ['version' => 'R1', 'default' => ['decision' => 'APPROVE', 'reason' => 'NONE'], 'rules' => []],
    ],
]);
assertCheck($st === 200, 'Dup-while-pending session start');

$seq3Payload = [
    'session_id' => $sidDup, 'seq' => 3, 'type' => 'BILL_PAY',
    'ts' => '2026-12-10T22:03:00+06:00', 'received_at' => '2026-12-10T22:03:00+06:00',
    'customer' => $c1, 'account_id' => 'A-1', 'amount' => 700, 'biller_category' => 'GAS',
];
$dupRes = runMulti([
    '3a' => ['url' => $decide, 'payload' => $seq3Payload],
    '3b' => ['url' => $decide, 'delay_us' => 80000, 'payload' => $seq3Payload],
    '2' => [
        'url' => $decide, 'delay_us' => 120000,
        'payload' => [
            'session_id' => $sidDup, 'seq' => 2, 'type' => 'BILL_PAY',
            'ts' => '2026-12-10T22:02:00+06:00', 'received_at' => '2026-12-10T22:02:00+06:00',
            'customer' => $c1, 'account_id' => 'A-1', 'amount' => 1000, 'biller_category' => 'GAS',
        ],
    ],
]);
assertCheck($dupRes['2'][0] === 200 && ($dupRes['2'][1]['balance_after'] ?? null) === 4000, 'seq 2 ran -> bal 4000');
assertCheck($dupRes['3a'][0] === 200 && ($dupRes['3a'][1]['balance_after'] ?? null) === 3300, 'seq 3a ran once -> bal 3300');
assertCheck($dupRes['3b'][1] === $dupRes['3a'][1], 'Duplicate 3b while 3a pending got exact same response', [$dupRes['3a'], $dupRes['3b']]);

// =========================================================================
// TEST 4: Concurrent multi-session isolation (5 parallel nights, same A-1/C-1)
// =========================================================================
$isoStarts = [];
$isoEvents = [];
for ($i = 1; $i <= 5; $i++) {
    $sId = 'S-ISO-' . $i . '-' . bin2hex(random_bytes(3));
    $bal = $i * 10000;
    $isoStarts[$i] = [
        'url' => $decide,
        'payload' => [
            'session_id' => $sId, 'seq' => 1, 'type' => 'SESSION_START',
            'ts' => '2026-12-10T22:00:00+06:00', 'received_at' => '2026-12-10T22:00:00+06:00',
            'config' => [
                'night_start' => '2026-12-10T22:00:00+06:00', 'night_end' => '2026-12-11T04:00:00+06:00',
                'hold_capacity_per_hour' => 5, 'gap_timeout_ms' => 1500,
                'accounts' => [['account_id' => 'A-1', 'customer_id' => 'C-1', 'balance' => $bal]],
                'rules' => ['version' => 'R1', 'default' => ['decision' => 'APPROVE', 'reason' => 'NONE'], 'rules' => []],
            ],
        ],
    ];
    $isoEvents[$i] = [
        'url' => $decide,
        'payload' => [
            'session_id' => $sId, 'seq' => 2, 'type' => 'BILL_PAY',
            'ts' => '2026-12-10T22:05:00+06:00', 'received_at' => '2026-12-10T22:05:00+06:00',
            'customer' => $c1, 'account_id' => 'A-1', 'amount' => 1000, 'biller_category' => 'GAS',
        ],
    ];
}
runMulti($isoStarts);
$isoRes = runMulti($isoEvents);
for ($i = 1; $i <= 5; $i++) {
    $expected = ($i * 10000) - 1000;
    assertCheck($isoRes[$i][0] === 200 && ($isoRes[$i][1]['balance_after'] ?? null) === $expected, "Isolated session {$i} balance {$expected}", $isoRes[$i]);
}

echo "Concurrency & isolation tests: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
