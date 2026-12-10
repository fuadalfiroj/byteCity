<?php
declare(strict_types=1);

/**
 * Live HTTP verification of ALL 49 f.* features, inclusive/non-inclusive twins,
 * [t-W, t] exact boundary inclusion, empty-string vs null memo, and 0 hold capacity.
 */

$baseUrl = $argv[1] ?? 'http://127.0.0.1/byteCity';
$decide = $baseUrl . '/decide';
$passed = 0;
$failed = 0;

function postJson(string $url, array $payload): array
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

function assertEq(mixed $actual, mixed $expected, string $label): void
{
    global $passed, $failed;
    if ($actual === $expected) {
        $passed++;
        return;
    }
    $failed++;
    echo "[FAIL] {$label}: expected " . json_encode($expected, JSON_UNESCAPED_UNICODE) . ", got " . json_encode($actual, JSON_UNESCAPED_UNICODE) . "\n";
}

$sid = 'S-FEAT-' . bin2hex(random_bytes(4));
$c1 = ['id' => 'C-1', 'segment' => 'SALARIED', 'age_band' => '26-35', 'account_age_days' => 500, 'last_active_days' => 1, 'avg_monthly_out' => 50000, 'home_geo' => 'Dhaka'];
$c2 = ['id' => 'C-2', 'segment' => 'GENERAL', 'age_band' => '18-25', 'account_age_days' => 200, 'last_active_days' => 2, 'avg_monthly_out' => 20000, 'home_geo' => 'Sylhet'];

// Build a ruleset reading EVERY single remaining f.* feature (all 49!)
$allFeatureRules = [
    ['id' => 'F01', 'priority' => 1, 'enabled' => true, 'text' => 'If the number of different values of event.agent_id among the earlier MFS cash-outs of the same account in the 90 minutes before this event (the current event also counts) is 99 or more, then hold it for the analysts as mule activity, and keep checking the rest.'],
    ['id' => 'F02', 'priority' => 2, 'enabled' => true, 'text' => 'If the number of earlier bill payments of the same account in the 20 minutes before this event is 99 or more, then hold it for the analysts as mule activity, and keep checking the rest.'],
    ['id' => 'F03', 'priority' => 3, 'enabled' => true, 'text' => 'If the number of earlier card payments of the same card in the 5 minutes before this event is 99 or more, then hold it for the analysts as card testing, and keep checking the rest.'],
    ['id' => 'F04', 'priority' => 4, 'enabled' => true, 'text' => 'If the number of earlier card payments of the same card in the 10 minutes before this event is 99 or more, then hold it for the analysts as card testing, and keep checking the rest.'],
    ['id' => 'F05', 'priority' => 5, 'enabled' => true, 'text' => 'If the number of earlier card payments of the same card in the 15 minutes before this event is 99 or more, then hold it for the analysts as card testing, and keep checking the rest.'],
    ['id' => 'F06', 'priority' => 6, 'enabled' => true, 'text' => 'If the number of earlier card payments of the same card in the 30 minutes before this event is 99 or more, then hold it for the analysts as card testing, and keep checking the rest.'],
    ['id' => 'F07', 'priority' => 7, 'enabled' => true, 'text' => 'If the largest amount among the earlier card payments of the same card in the 120 minutes before this event (including the current event) is 999999 or more, then hold it for the analysts as card testing, and keep checking the rest.'],
    ['id' => 'F08', 'priority' => 8, 'enabled' => true, 'text' => 'If the largest amount among the earlier card payments of the same card in the 30 minutes before this event is 999999 or more, then hold it for the analysts as card testing, and keep checking the rest.'],
    ['id' => 'F09', 'priority' => 9, 'enabled' => true, 'text' => 'If the number of earlier MFS cash-outs of the same customer in the 60 minutes before this event is 99 or more, then hold it for the analysts as mule activity, and keep checking the rest.'],
    ['id' => 'F10', 'priority' => 10, 'enabled' => true, 'text' => 'If the largest amount among the earlier MFS cash-outs of the same account in the 45 minutes before this event is 999999 or more, then hold it for the analysts as mule activity, and keep checking the rest.'],
    ['id' => 'F11', 'priority' => 11, 'enabled' => true, 'text' => 'If the number of earlier MFS cash-outs of the same account in the 10 minutes before this event is 99 or more, then hold it for the analysts as mule activity, and keep checking the rest.'],
    ['id' => 'F12', 'priority' => 12, 'enabled' => true, 'text' => 'If the number of different accounts among the earlier transfers to the same payee account in the 30 minutes before this event (current event also counts) is 99 or more, then hold it for the analysts as mule activity, and keep checking the rest.'],
    ['id' => 'F13', 'priority' => 13, 'enabled' => true, 'text' => 'If the sum of amount over the earlier transfers or logins of the same customer in the 60 minutes before this event is 999999 or more, then hold it for the analysts as mule activity, and keep checking the rest.'],
    ['id' => 'F14', 'priority' => 14, 'enabled' => true, 'text' => 'If the number of earlier transfers or MFS cash-outs of the same device whose amount is at least 10000 in the 60 minutes before this event is 99 or more, then hold it for the analysts as mule activity, and keep checking the rest.'],
    ['id' => 'F15', 'priority' => 15, 'enabled' => true, 'text' => 'If the number of earlier failed logins on the same device in the 30 minutes before this event is 99 or more, then hold it for the analysts as an account takeover, and keep checking the rest.'],
    ['id' => 'F16', 'priority' => 16, 'enabled' => true, 'text' => 'If the number of different customers among the earlier logins or transfers of the same device in the 60 minutes before this event is 99 or more, then hold it for the analysts as mule activity, and keep checking the rest.'],
    ['id' => 'F17', 'priority' => 17, 'enabled' => true, 'text' => 'If the number of different devices among the earlier logins of the same customer in the 60 minutes before this event is 99 or more, then hold it for the analysts as an account takeover, and keep checking the rest.'],
    ['id' => 'F18', 'priority' => 18, 'enabled' => true, 'text' => 'If the number of earlier failed logins of the same customer in the 25 minutes before this event is 99 or more, then hold it for the analysts as an account takeover, and keep checking the rest.'],
    ['id' => 'F19', 'priority' => 19, 'enabled' => true, 'text' => 'If the number of earlier failed logins of the same customer in the 20 minutes before this event is 99 or more, then hold it for the analysts as an account takeover, and keep checking the rest.'],
    ['id' => 'F20', 'priority' => 20, 'enabled' => true, 'text' => 'If the number of earlier failed logins of the same customer in the 30 minutes before this event is 99 or more, then hold it for the analysts as an account takeover, and keep checking the rest.'],
    ['id' => 'F21', 'priority' => 21, 'enabled' => true, 'text' => 'If the number of earlier failed logins of the same customer in the 45 minutes before this event is 99 or more, then hold it for the analysts as an account takeover, and keep checking the rest.'],
    ['id' => 'F22', 'priority' => 22, 'enabled' => true, 'text' => 'If the number of earlier failed logins of the same customer in the 60 minutes before this event is 99 or more, then hold it for the analysts as an account takeover, and keep checking the rest.'],
    ['id' => 'F23', 'priority' => 23, 'enabled' => true, 'text' => 'If the memo of the latest earlier transfer of the same account equals "ZZZ", then hold it for the analysts as mule activity, and keep checking the rest.'],
    ['id' => 'F24', 'priority' => 24, 'enabled' => true, 'text' => 'If the memo of the latest earlier transfer or MFS cash-out of the same account equals "ZZZ", then hold it for the analysts as mule activity, and keep checking the rest.'],
    ['id' => 'F25', 'priority' => 25, 'enabled' => true, 'text' => 'If the reset method of the latest earlier password reset of the same customer equals "ZZZ", then hold it for the analysts as an account takeover, and keep checking the rest.'],
    ['id' => 'F26', 'priority' => 26, 'enabled' => true, 'text' => 'If the minutes since the latest earlier device change of the same customer is 0 or less, then hold it for the analysts as an account takeover, and keep checking the rest.'],
    ['id' => 'F27', 'priority' => 27, 'enabled' => true, 'text' => 'If the minutes since the latest earlier failed login of the same customer is 0 or less, then hold it for the analysts as an account takeover, and keep checking the rest.'],
    ['id' => 'F28', 'priority' => 28, 'enabled' => true, 'text' => 'If the minutes since the latest earlier successful login of the same customer is 0 or less, then hold it for the analysts as an account takeover, and keep checking the rest.'],
    ['id' => 'F29', 'priority' => 29, 'enabled' => true, 'text' => 'If the minutes since the latest earlier outgoing payment (transfer, MFS cash-out, card payment or bill payment) of the same account is 0 or less, then hold it for the analysts as mule activity, and keep checking the rest.'],
    ['id' => 'F30', 'priority' => 30, 'enabled' => true, 'text' => 'If the minutes since the latest earlier password reset of the same customer is 0 or less, then hold it for the analysts as an account takeover, and keep checking the rest.'],
    ['id' => 'F31', 'priority' => 31, 'enabled' => true, 'text' => 'If the minutes since the latest earlier SIM swap of the same customer is 0 or less, then hold it for the analysts as an account takeover, and keep checking the rest.'],
    ['id' => 'F32', 'priority' => 32, 'enabled' => true, 'text' => 'If the new device from the latest earlier device change of the same customer equals "ZZZ", then hold it for the analysts as an account takeover, and keep checking the rest.'],
    ['id' => 'F33', 'priority' => 33, 'enabled' => true, 'text' => 'If the number of earlier outgoing payments (transfers, MFS cash-outs, card payments or bill payments) of the same account in the 60 minutes before this event is 99 or more, then hold it for the analysts as mule activity, and keep checking the rest.'],
    ['id' => 'F34', 'priority' => 34, 'enabled' => true, 'text' => 'If the number of earlier outgoing payments (transfers, MFS cash-outs, card payments or bill payments) of the same account in the 10 minutes before this event is 99 or more, then hold it for the analysts as mule activity, and keep checking the rest.'],
    ['id' => 'F35', 'priority' => 35, 'enabled' => true, 'text' => 'If the number of earlier outgoing payments (transfers, MFS cash-outs, card payments or bill payments) of the same account in the 15 minutes before this event is 99 or more, then hold it for the analysts as mule activity, and keep checking the rest.'],
    ['id' => 'F36', 'priority' => 36, 'enabled' => true, 'text' => 'If the number of earlier outgoing payments (transfers, MFS cash-outs, card payments or bill payments) of the same account in the 20 minutes before this event is 99 or more, then hold it for the analysts as mule activity, and keep checking the rest.'],
    ['id' => 'F37', 'priority' => 37, 'enabled' => true, 'text' => 'If the number of earlier outgoing payments (transfers, MFS cash-outs, card payments or bill payments) of the same account in the 25 minutes before this event is 99 or more, then hold it for the analysts as mule activity, and keep checking the rest.'],
    ['id' => 'F38', 'priority' => 38, 'enabled' => true, 'text' => 'If the number of earlier outgoing payments (transfers, MFS cash-outs, card payments or bill payments) of the same account in the 30 minutes before this event is 99 or more, then hold it for the analysts as mule activity, and keep checking the rest.'],
    ['id' => 'F39', 'priority' => 39, 'enabled' => true, 'text' => 'If the sum of amount over the earlier transfers of the same account whose first_seen is missing or null, whose time is in the 90 minutes before this event is 999999 or more, then hold it for the analysts as mule activity, and keep checking the rest.'],
    ['id' => 'F40', 'priority' => 40, 'enabled' => true, 'text' => 'If the sum of amount over the earlier outgoing payments (transfers, MFS cash-outs, card payments or bill payments) of the same account in the 30 minutes before this event (the current event also counts) is 999999 or more, then hold it for the analysts as mule activity, and keep checking the rest.'],
    ['id' => 'F41', 'priority' => 41, 'enabled' => true, 'text' => 'If the sum of amount over the earlier outgoing payments (transfers, MFS cash-outs, card payments or bill payments) of the same account in the 15 minutes before this event is 999999 or more, then hold it for the analysts as mule activity, and keep checking the rest.'],
    ['id' => 'F42', 'priority' => 42, 'enabled' => true, 'text' => 'If the sum of amount over the earlier outgoing payments (transfers, MFS cash-outs, card payments or bill payments) of the same account in the 30 minutes before this event is 999999 or more, then hold it for the analysts as mule activity, and keep checking the rest.'],
    ['id' => 'F43', 'priority' => 43, 'enabled' => true, 'text' => 'If the sum of amount over the earlier outgoing payments (transfers, MFS cash-outs, card payments or bill payments) of the same account in the 60 minutes before this event is 999999 or more, then hold it for the analysts as mule activity, and keep checking the rest.'],
    ['id' => 'F44', 'priority' => 44, 'enabled' => true, 'text' => 'If the sum of amount over the earlier outgoing payments (transfers, MFS cash-outs, card payments or bill payments) of the same account in the 90 minutes before this event is 999999 or more, then hold it for the analysts as mule activity, and keep checking the rest.'],
    ['id' => 'F45', 'priority' => 45, 'enabled' => true, 'text' => 'If the number of different accounts among the earlier transfers of the same payee account in the 60 minutes before this event is 99 or more, then hold it for the analysts as mule activity, and keep checking the rest.'],
    ['id' => 'F46', 'priority' => 46, 'enabled' => true, 'text' => 'If the number of different accounts among the earlier transfers of the same payee account in the 15 minutes before this event (the current event also counts) is 99 or more, then hold it for the analysts as mule activity, and keep checking the rest.'],
    ['id' => 'F47', 'priority' => 47, 'enabled' => true, 'text' => 'If the number of different accounts among the earlier transfers of the same payee account in the 60 minutes before this event (the current event also counts) is 99 or more, then hold it for the analysts as mule activity, and keep checking the rest.'],
    ['id' => 'F48', 'priority' => 48, 'enabled' => true, 'text' => 'If the number of earlier card payments of the same card whose amount is at most 100 in the 10 minutes before this event is 99 or more, then hold it for the analysts as card testing, and keep checking the rest.'],
    ['id' => 'F49', 'priority' => 49, 'enabled' => true, 'text' => 'If the largest amount among the earlier transfers of the same account in the 60 minutes before this event is 999999 or more, then hold it for the analysts as mule activity, and keep checking the rest.'],
];

[$st, $b] = postJson($decide, [
    'session_id' => $sid, 'seq' => 1, 'type' => 'SESSION_START',
    'ts' => '2026-12-10T22:00:00+06:00', 'received_at' => '2026-12-10T22:00:00+06:00',
    'config' => [
        'night_start' => '2026-12-10T22:00:00+06:00', 'night_end' => '2026-12-11T04:00:00+06:00',
        'hold_capacity_per_hour' => 0, 'gap_timeout_ms' => 1500,
        'accounts' => [
            ['account_id' => 'A-1', 'customer_id' => 'C-1', 'balance' => 500000],
            ['account_id' => 'A-2', 'customer_id' => 'C-2', 'balance' => 500000],
        ],
        'rules' => [
            'version' => 'R-ALL',
            'default' => ['decision' => 'APPROVE', 'reason' => 'NONE'],
            'rules' => $allFeatureRules,
        ],
    ],
]);
assertEq($st, 200, 'SESSION_START with all 49 rules');

$events = [
    // seq 2: 22:05:00 LOGIN fail C-1 on D-1
    ['seq' => 2, 'type' => 'LOGIN', 'ts' => '2026-12-10T22:05:00+06:00', 'customer' => $c1, 'device_id' => 'D-1', 'geo' => 'Dhaka', 'success' => false],
    // seq 3: 22:10:00 LOGIN ok C-1 on D-2
    ['seq' => 3, 'type' => 'LOGIN', 'ts' => '2026-12-10T22:10:00+06:00', 'customer' => $c1, 'device_id' => 'D-2', 'geo' => 'Dhaka', 'success' => true],
    // seq 4: 22:12:00 LOGIN ok C-2 on D-1 (tests f.dev_people_60m)
    ['seq' => 4, 'type' => 'LOGIN', 'ts' => '2026-12-10T22:12:00+06:00', 'customer' => $c2, 'device_id' => 'D-1', 'geo' => 'Sylhet', 'success' => true],
    // seq 5: 22:15:00 DEVICE_CHANGE C-1
    ['seq' => 5, 'type' => 'DEVICE_CHANGE', 'ts' => '2026-12-10T22:15:00+06:00', 'customer' => $c1, 'old_device_id' => 'D-1', 'new_device_id' => 'D-NEW'],
    // seq 6: 22:16:00 PASSWORD_RESET C-1
    ['seq' => 6, 'type' => 'PASSWORD_RESET', 'ts' => '2026-12-10T22:16:00+06:00', 'customer' => $c1, 'device_id' => 'D-1', 'method' => 'CALL_CENTER'],
    // seq 7: 22:17:00 SIM_SWAP C-1
    ['seq' => 7, 'type' => 'SIM_SWAP', 'ts' => '2026-12-10T22:17:00+06:00', 'customer' => $c1],
    // seq 8: 22:20:00 CARD_TXN 50 on CARD-1 (small card <= 100; 35 mins before 22:55!)
    ['seq' => 8, 'type' => 'CARD_TXN', 'ts' => '2026-12-10T22:20:00+06:00', 'customer' => $c1, 'account_id' => 'A-1', 'amount' => 50, 'card_id' => 'CARD-1', 'merchant' => ['id' => 'M-1', 'category' => 'GROCERY', 'country' => 'BD'], 'entry_mode' => 'ONLINE'],
    // seq 9: 22:45:00 CARD_TXN 80 on CARD-1 (exact left edge of 10m window for 22:55:00!)
    ['seq' => 9, 'type' => 'CARD_TXN', 'ts' => '2026-12-10T22:45:00+06:00', 'customer' => $c1, 'account_id' => 'A-1', 'amount' => 80, 'card_id' => 'CARD-1', 'merchant' => ['id' => 'M-1', 'category' => 'GROCERY', 'country' => 'BD'], 'entry_mode' => 'POS'],
    // seq 10: 22:46:00 MFS_CASHOUT 12000 on A-1, D-1, AG-1, memo "cash"
    ['seq' => 10, 'type' => 'MFS_CASHOUT', 'ts' => '2026-12-10T22:46:00+06:00', 'customer' => $c1, 'account_id' => 'A-1', 'amount' => 12000, 'agent_id' => 'AG-1', 'geo' => 'Dhaka', 'memo' => 'cash'],
    // seq 11: 22:47:00 BILL_PAY 300 on A-1
    ['seq' => 11, 'type' => 'BILL_PAY', 'ts' => '2026-12-10T22:47:00+06:00', 'customer' => $c1, 'account_id' => 'A-1', 'amount' => 300, 'biller_category' => 'ELECTRICITY'],
    // seq 12: 22:48:00 TRANSFER 15000 on A-1 -> X-99 (new payee, D-1, memo "")
    ['seq' => 12, 'type' => 'TRANSFER', 'ts' => '2026-12-10T22:48:00+06:00', 'customer' => $c1, 'account_id' => 'A-1', 'amount' => 15000, 'rail' => 'NPSB', 'device_id' => 'D-1', 'geo' => 'Dhaka', 'counterparty' => ['account_id' => 'X-99', 'bank' => 'B1', 'name' => 'N1', 'first_seen' => null], 'memo' => ''],
    // seq 13: 22:49:00 TRANSFER 2000 on A-2 -> X-99 (existing payee, tests senders_15m/payers_60m/senders_to_cp_60m)
    ['seq' => 13, 'type' => 'TRANSFER', 'ts' => '2026-12-10T22:49:00+06:00', 'customer' => $c2, 'account_id' => 'A-2', 'amount' => 2000, 'rail' => 'NPSB', 'device_id' => 'D-2', 'geo' => 'Sylhet', 'counterparty' => ['account_id' => 'X-99', 'bank' => 'B1', 'name' => 'N1', 'first_seen' => '2026-11-01'], 'memo' => 'pay'],
    // seq 14: 22:50:00 TRANSFER 500 on A-1 -> X-88 (memo null -> tests f.last_memo=null!)
    ['seq' => 14, 'type' => 'TRANSFER', 'ts' => '2026-12-10T22:50:00+06:00', 'customer' => $c1, 'account_id' => 'A-1', 'amount' => 500, 'rail' => 'NPSB', 'device_id' => 'D-1', 'geo' => 'Dhaka', 'counterparty' => ['account_id' => 'X-88', 'bank' => 'B1', 'name' => 'N2', 'first_seen' => '2026-10-01'], 'memo' => null],
];

foreach ($events as $ev) {
    $ev['session_id'] = $sid;
    $ev['received_at'] = $ev['ts'];
    [$st] = postJson($decide, $ev);
    assertEq($st, 200, "Event seq {$ev['seq']} ({$ev['type']})");
}

// Probe 1 at seq 15 (22:55:00): CARD_TXN on A-1, CARD-1, amount 500 -> tests card features + out features + hold_capacity_per_hour=0!
[$st, $b15] = postJson($decide, [
    'session_id' => $sid, 'seq' => 15, 'type' => 'CARD_TXN',
    'ts' => '2026-12-10T22:55:00+06:00', 'received_at' => '2026-12-10T22:55:00+06:00',
    'customer' => $c1, 'account_id' => 'A-1', 'amount' => 500, 'card_id' => 'CARD-1',
    'merchant' => ['id' => 'M-1', 'category' => 'GROCERY', 'country' => 'BD'], 'entry_mode' => 'ONLINE',
]);
assertEq($st, 200, 'Probe 1 CARD_TXN');
// Note: F28 (mins_since_login = 45 > 0) false, F26..F31 false. Wait: none trigger, decision APPROVE.
$f15 = $b15['facts'];
assertEq(count($f15), 49, 'All 49 f.* features emitted in facts');
assertEq($f15['f.card_cnt_5m'], 0, 'f.card_cnt_5m (22:45 is 10m ago)');
assertEq($f15['f.card_count_10m'], 1, 'f.card_count_10m includes exact left edge 22:45:00');
assertEq($f15['f.card_txn_15m'], 1, 'f.card_txn_15m');
assertEq($f15['f.card_30m'], 1, 'f.card_30m (22:20 is 35m ago)');
assertEq($f15['f.small_card_10m'], 1, 'f.small_card_10m');
assertEq($f15['f.card_max_30m'], 80, 'f.card_max_30m (current 500 does NOT count)');
assertEq($f15['f.card_max_120m'], 500, 'f.card_max_120m (current 500 ALSO counts!)');
assertEq($f15['f.bills_20m'], 1, 'f.bills_20m');
assertEq($f15['f.cashouts_10m'], 1, 'f.cashouts_10m (22:46 -> 9m ago)');
assertEq($f15['f.cash_count_60m'], 1, 'f.cash_count_60m');
assertEq($f15['f.cash_max_45m'], 12000, 'f.cash_max_45m');
assertEq($f15['f.agents_90m'], 1, 'f.agents_90m (current CARD_TXN does not add agent)');
assertEq($f15['f.out_count_10m'], 5, 'f.out_count_10m (22:45..22:50: seq 9,10,11,12,14 = 5)');
assertEq($f15['f.out_sum_30m'], 27880, 'f.out_sum_30m (80+12000+300+15000+500 = 27880)');
assertEq($f15['f.out_sum_30m_inc'], 28380, 'f.out_sum_30m_inc includes current 500 = 28380');
assertEq($f15['f.out_sum_60m'], 27930, 'f.out_sum_60m includes seq 8 (50) = 27930');
assertEq($f15['f.out_new_sum_90m'], 15000, 'f.out_new_sum_90m (only seq 12 had first_seen=null)');
assertEq($f15['f.tr_max_60m'], 15000, 'f.tr_max_60m');
assertEq($f15['f.last_memo'], null, 'f.last_memo null because latest transfer seq 14 had memo=null');
assertEq($f15['f.last_out_memo'], null, 'f.last_out_memo null because latest transfer/cashout seq 14 had memo=null');
assertEq($f15['f.last_reset_method'], 'CALL_CENTER', 'f.last_reset_method');
assertEq($f15['f.new_device'], 'D-NEW', 'f.new_device');
assertEq($f15['f.mins_since_device_change'], 40, 'f.mins_since_device_change');
assertEq($f15['f.mins_since_fail'], 50, 'f.mins_since_fail');
assertEq($f15['f.mins_since_login'], 45, 'f.mins_since_login');
assertEq($f15['f.mins_since_out'], 5, 'f.mins_since_out (from seq 14 at 22:50)');
assertEq($f15['f.mins_since_reset'], 39, 'f.mins_since_reset');
assertEq($f15['f.mins_since_sim_swap'], 38, 'f.mins_since_sim_swap');
assertEq($f15['f.failed_logins_20m'], 0, 'f.failed_logins_20m');
assertEq($f15['f.failed_logins_45m'], 0, 'f.failed_logins_45m (22:05 is 50m ago)');
assertEq($f15['f.failed_logins_60m'], 1, 'f.failed_logins_60m');
assertEq($f15['f.devices_60m'], 2, 'f.devices_60m (D-1 and D-2)');
assertEq($f15['f.cust_amt_60m'], 15500, 'f.cust_amt_60m (skips LOGINs, sums seq 12 + seq 14 = 15500)');
assertEq($f15['f.dev_fail_30m'], null, 'f.dev_fail_30m missing (null) on CARD_TXN without device_id');
assertEq($f15['f.cp_senders_30m'], null, 'f.cp_senders_30m missing (null) on CARD_TXN without counterparty');

// Probe 2 at seq 16 (22:55:20): TRANSFER on A-1 -> X-99
[$st, $b16] = postJson($decide, [
    'session_id' => $sid, 'seq' => 16, 'type' => 'TRANSFER',
    'ts' => '2026-12-10T22:55:20+06:00', 'received_at' => '2026-12-10T22:55:20+06:00',
    'customer' => $c1, 'account_id' => 'A-1', 'amount' => 100, 'rail' => 'NPSB',
    'device_id' => 'D-1', 'geo' => 'Dhaka',
    'counterparty' => ['account_id' => 'X-99', 'bank' => 'B1', 'name' => 'N1', 'first_seen' => null],
    'memo' => '',
]);
assertEq($st, 200, 'Probe 2 TRANSFER');
$f16 = $b16['facts'];
assertEq($f16['f.dev_big_60m'], 1, 'f.dev_big_60m (seq 12 TRANSFER=15000 on D-1 counts; seq 10 MFS_CASHOUT has no device_id so skipped)');
assertEq($f16['f.dev_fail_30m'], 0, 'f.dev_fail_30m (22:05 was 50m ago -> 0)');
assertEq($f16['f.dev_people_60m'], 2, 'f.dev_people_60m (C-1 and C-2 on D-1)');
assertEq($f16['f.payers_60m'], 2, 'f.payers_60m (A-1 and A-2)');
assertEq($f16['f.senders_15m'], 2, 'f.senders_15m (A-1 and A-2)');
assertEq($f16['f.senders_to_cp_60m'], 2, 'f.senders_to_cp_60m');

// Probe 3 at seq 17 (22:55:40): MFS_CASHOUT on A-1 with NEW agent AG-2 -> f.agents_90m inclusive = 2!
// Also seq 16 was 20s earlier -> mins_since_out = intdiv(20, 60) = 0 -> triggers F29 HOLD -> hold_capacity_per_hour=0 -> APPROVE HOLD_CAPACITY_EXCEEDED!
[$st, $b17] = postJson($decide, [
    'session_id' => $sid, 'seq' => 17, 'type' => 'MFS_CASHOUT',
    'ts' => '2026-12-10T22:55:40+06:00', 'received_at' => '2026-12-10T22:55:40+06:00',
    'customer' => $c1, 'account_id' => 'A-1', 'amount' => 100, 'agent_id' => 'AG-2', 'geo' => 'Dhaka',
]);
assertEq($st, 200, 'Probe 3 MFS_CASHOUT');
assertEq($b17['facts']['f.agents_90m'], 2, 'f.agents_90m inclusive counts AG-1 + current AG-2 = 2');
assertEq($b17['decision'], 'APPROVE', 'hold_capacity_per_hour=0 turns HOLD into APPROVE');
assertEq($b17['reason_codes'], ['HOLD_CAPACITY_EXCEEDED'], 'hold_capacity_per_hour=0 reason_code');
assertEq($b17['matched_rules'], ['F29'], 'hold_capacity_per_hour=0 keeps matched_rules');

echo "All-features tests: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
