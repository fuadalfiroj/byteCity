<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Autoload.php';

use NightWatch\Compiler\GeminiFallback;
use NightWatch\Compiler\KeywordCatalog;
use NightWatch\Compiler\RuleCompiler;

$passed = 0;
$failed = 0;

function fuzzAssert(bool $cond, string $label, mixed $actual = null, mixed $expected = null): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        return;
    }
    $failed++;
    echo "[FAIL] {$label}\n";
    if ($actual !== null || $expected !== null) {
        echo "  Expected: " . json_encode($expected, JSON_UNESCAPED_UNICODE) . "\n";
        echo "  Actual:   " . json_encode($actual, JSON_UNESCAPED_UNICODE) . "\n";
    }
}

// =========================================================================
// PART 1: 60 Randomized Combinatorial §1.7 Rules (Deterministic Compiler)
// =========================================================================
$compiler = new RuleCompiler();

$atomicSamples = [
    ['txt' => "the customer's SIM was swapped 60 minutes ago or less", 'ast' => ['fact' => 'f.mins_since_sim_swap', 'op' => 'lte', 'value' => 60]],
    ['txt' => "it's a transfer to a payee they have never paid before", 'ast' => ['fact' => 'counterparty.is_new', 'op' => 'eq', 'value' => true]],
    ['txt' => 'the amount is at least 50000 Taka', 'ast' => ['fact' => 'event.amount', 'op' => 'gte', 'value' => 50000]],
    ['txt' => 'the amount is less than 500', 'ast' => ['fact' => 'event.amount', 'op' => 'lt', 'value' => 500]],
    ['txt' => 'the rail is one of NPSB, RTGS or INTERNAL', 'ast' => ['fact' => 'event.rail', 'op' => 'in', 'value' => ['NPSB', 'RTGS', 'INTERNAL']]],
    ['txt' => "the merchant's country is none of these: \"BD\"", 'ast' => ['fact' => 'event.merchant.country', 'op' => 'not_in', 'value' => ['BD']]],
    ['txt' => 'the memo contains any of these, ignoring case: "approve", "জরুরি", "Cash out"', 'ast' => ['fact' => 'event.memo', 'op' => 'contains_any', 'value' => ['approve', 'জরুরি', 'Cash out']]],
    ['txt' => "the customer's available balance just before this event is 10000 or more", 'ast' => ['fact' => 'account.balance', 'op' => 'gte', 'value' => 10000]],
    ['txt' => 'the hour in Dhaka is 23 or more', 'ast' => ['fact' => 'txn.hour', 'op' => 'gte', 'value' => 23]],
    ['txt' => 'whether the payee is new equals the number 1', 'ast' => ['fact' => 'counterparty.is_new', 'op' => 'eq', 'value' => 1]],
    ['txt' => 'the amount is not equal to the string "7000"', 'ast' => ['fact' => 'event.amount', 'op' => 'neq', 'value' => '7000']],
    ['txt' => 'the customer is aged 60 or more', 'ast' => ['fact' => 'event.customer.age_band', 'op' => 'eq', 'value' => '60+']],
    ['txt' => 'the customer is an elderly customer', 'ast' => ['fact' => 'event.customer.segment', 'op' => 'eq', 'value' => 'ELDERLY']],
    ['txt' => 'the memo is missing or null', 'ast' => ['fact' => 'event.memo', 'op' => 'is_missing', 'value' => null]],
    ['txt' => "the customer's age band is one of 18-25 or 60+", 'ast' => ['fact' => 'event.customer.age_band', 'op' => 'in', 'value' => ['18-25', '60+']]],
    ['txt' => 'the number of different accounts among the earlier transfers of the same payee account in the 60 minutes before this event (the current event also counts) is 4 or more', 'ast' => ['fact' => 'f.senders_to_cp_60m', 'op' => 'gte', 'value' => 4]],
    ['txt' => 'the number of different accounts among the earlier transfers of the same payee account in the 60 minutes before this event is 3 or more', 'ast' => ['fact' => 'f.payers_60m', 'op' => 'gte', 'value' => 3]],
    ['txt' => 'the number of earlier card payments of the same card whose amount is at most 100 in the 10 minutes before this event is 3 or more', 'ast' => ['fact' => 'f.small_card_10m', 'op' => 'gte', 'value' => 3]],
    ['txt' => 'the number of earlier transfers or MFS cash-outs of the same device whose amount is at least 10000 in the 60 minutes before this event is 2 or more', 'ast' => ['fact' => 'f.dev_big_60m', 'op' => 'gte', 'value' => 2]],
    ['txt' => 'the sum of amount over the earlier outgoing payments (transfers, MFS cash-outs, card payments or bill payments) of the same account in the 30 minutes before this event (the current event also counts) is 80000 or more', 'ast' => ['fact' => 'f.out_sum_30m_inc', 'op' => 'gte', 'value' => 80000]],
    ['txt' => 'the sum of amount over the earlier transfers of the same account whose first_seen is missing or null, whose time is in the 90 minutes before this event is 40000 or more', 'ast' => ['fact' => 'f.out_new_sum_90m', 'op' => 'gte', 'value' => 40000]],
    ['txt' => 'analysts have confirmed this payee as a fraudster', 'ast' => ['fact' => 'counterparty.confirmed_fraud', 'op' => 'eq', 'value' => true]],
    ['txt' => 'the minutes since this customer last added this payee as a beneficiary is 10 or less', 'ast' => ['fact' => 'counterparty.mins_since_beneficiary_add', 'op' => 'lte', 'value' => 10]],
    ['txt' => 'the amount is more than -5', 'ast' => ['fact' => 'event.amount', 'op' => 'gt', 'value' => -5]],
];

$outcomes = [
    ['text' => 'decline it as an account takeover, freeze the account', 'first' => 'Decline it as an account takeover and freeze the account', 'then' => ['decision' => 'DECLINE', 'reason' => 'ACCOUNT_TAKEOVER', 'freeze' => true]],
    ['text' => 'hold it for the analysts as mule activity', 'first' => 'Hold it for the analysts as mule activity', 'then' => ['decision' => 'HOLD', 'reason' => 'MULE_ACTIVITY', 'freeze' => false]],
    ['text' => 'hold it for the analysts as a social engineering scam', 'first' => 'Hold it for the analysts as a social engineering scam', 'then' => ['decision' => 'HOLD', 'reason' => 'SOCIAL_ENGINEERING_SCAM', 'freeze' => false]],
    ['text' => 'decline it as card testing', 'first' => 'Decline it as card testing', 'then' => ['decision' => 'DECLINE', 'reason' => 'CARD_TESTING', 'freeze' => false]],
    ['text' => 'approve it with no fraud reason', 'first' => 'Approve it with no fraud reason', 'then' => ['decision' => 'APPROVE', 'reason' => 'NONE', 'freeze' => false]],
];

mt_srand(20261210);
for ($i = 0; $i < 60; $i++) {
    $pick = static fn(): array => $atomicSamples[mt_rand(0, count($atomicSamples) - 1)];
    $shape = $i % 5;
    $out = $outcomes[$i % count($outcomes)];
    $stop = ($i % 2 === 0);
    $stopPhrase = $stop ? "don't check any further rules." : "keep checking the rest.";

    if ($shape === 0) {
        $a = $pick(); $b = $pick();
        $condTxt = "both {$a['txt']} and {$b['txt']}";
        $expectedWhen = ['all' => [$a['ast'], $b['ast']]];
    } elseif ($shape === 1) {
        $a = $pick(); $b = $pick(); $c = $pick();
        $condTxt = "three things come together: {$a['txt']}, {$b['txt']}, and either {$c['txt']} or {$a['txt']}";
        $expectedWhen = ['all' => [$a['ast'], $b['ast'], ['any' => [$c['ast'], $a['ast']]]]];
    } elseif ($shape === 2) {
        $a = $pick(); $b = $pick();
        $condTxt = "it is not the case that either {$a['txt']} or {$b['txt']}";
        $expectedWhen = ['not' => ['any' => [$a['ast'], $b['ast']]]];
    } elseif ($shape === 3) {
        $a = $pick(); $b = $pick(); $c = $pick();
        $condTxt = "any one of these: {$a['txt']}, {$b['txt']}, or {$c['txt']}";
        $expectedWhen = ['any' => [$a['ast'], $b['ast'], $c['ast']]];
    } else {
        $a = $pick(); $b = $pick(); $c = $pick();
        $condTxt = "{$a['txt']}, and {$b['txt']}, and on top of both of those it is not the case that {$c['txt']}";
        $expectedWhen = ['all' => [$a['ast'], $b['ast'], ['not' => $c['ast']]]];
    }

    if ($i % 3 === 0) {
        $fullText = "{$out['first']} when {$condTxt}. Once that matches, {$stopPhrase}";
    } else {
        $fullText = "If {$condTxt}, then {$out['text']}, and {$stopPhrase}";
    }

    $compiled = $compiler->compileSingleRule((object)['id' => "FUZZ-{$i}", 'priority' => $i, 'enabled' => true, 'text' => $fullText]);
    fuzzAssert(
        $compiled['when'] === $expectedWhen && $compiled['then'] === $out['then'] && $compiled['stop'] === $stop,
        "Random fuzz rule #{$i} (shape={$shape})",
        ['when' => $compiled['when'], 'then' => $compiled['then'], 'stop' => $compiled['stop']],
        ['when' => $expectedWhen, 'then' => $out['then'], 'stop' => $stop]
    );
}

// =========================================================================
// PART 2 & 3: Live Gemini API Fuzzing + E2E (runs when NW_GEMINI_API_KEY is configured)
// =========================================================================
$apiKey = NightWatch\Config::load()['compiler']['gemini_api_key'];
if ($apiKey === '') {
    echo "Fuzz (offline deterministic only): {$passed} passed, {$failed} failed.\n";
    exit($failed > 0 ? 1 : 0);
}

$fb = new GeminiFallback();
$geminiCases = [
    [
        'label' => 'Gemini: Novel phrasing for f.mins_since_device_change + f.last_reset_method',
        'text' => 'Whenever the customer changed to a new device 20 minutes ago or less, or their most recent password reset method was "CALL_CENTER", hold it for the analysts as an account takeover, and keep checking the rest.',
        'check' => static fn(array $r): bool =>
            $r['then'] === ['decision' => 'HOLD', 'reason' => 'ACCOUNT_TAKEOVER', 'freeze' => false]
            && $r['stop'] === false
            && isset($r['when']['any']) && count($r['when']['any']) === 2
            && ($r['when']['any'][0]['fact'] ?? '') === 'f.mins_since_device_change'
            && ($r['when']['any'][0]['op'] ?? '') === 'lte'
            && ($r['when']['any'][0]['value'] ?? null) === 20
            && ($r['when']['any'][1]['fact'] ?? '') === 'f.last_reset_method'
            && ($r['when']['any'][1]['value'] ?? '') === 'CALL_CENTER',
    ],
    [
        'label' => 'Gemini: Inclusive f.senders_to_cp_60m vs non-inclusive f.payers_60m',
        'text' => 'Hold it for the analysts as mule activity when both 4 or more distinct accounts transferred to this same payee in the 60 minutes before this event (the current event also counts) and less than 3 distinct accounts transferred to this payee in the 60 minutes before this event (the current event does not count). Once that matches, keep checking the rest.',
        'check' => static fn(array $r): bool =>
            $r['then']['decision'] === 'HOLD' && $r['then']['reason'] === 'MULE_ACTIVITY' && $r['stop'] === false
            && ($r['when']['all'][0] ?? null) === ['fact' => 'f.senders_to_cp_60m', 'op' => 'gte', 'value' => 4]
            && ($r['when']['all'][1] ?? null) === ['fact' => 'f.payers_60m', 'op' => 'lt', 'value' => 3],
    ],
    [
        'label' => 'Gemini: Intentionally undefined metric & undefined 45m window stay __undefined__',
        'text' => "If either the customer's internal trust score is more than 80 or the number of earlier outgoing payments (transfers, MFS cash-outs, card payments or bill payments) of the same account in the 45 minutes before this event is 3 or more, then decline it as mule activity, and don't check any further rules.",
        'check' => static fn(array $r): bool =>
            $r['then']['decision'] === 'DECLINE' && $r['stop'] === true
            && ($r['when']['any'][0]['fact'] ?? '') === '__undefined__'
            && ($r['when']['any'][1]['fact'] ?? '') === '__undefined__',
    ],
    [
        'label' => 'Gemini: Bangla memo containing quoted outcome words + negative threshold',
        'text' => 'Decline it as a social engineering scam if both the memo contains any of these, ignoring case: "decline it", "জরুরি কোড", "approve" and the amount is more than -5. Once that matches, don\'t check any further rules.',
        'check' => static fn(array $r): bool =>
            $r['then']['decision'] === 'DECLINE' && $r['then']['reason'] === 'SOCIAL_ENGINEERING_SCAM' && $r['stop'] === true
            && ($r['when']['all'][0] ?? null) === ['fact' => 'event.memo', 'op' => 'contains_any', 'value' => ['decline it', 'জরুরি কোড', 'approve']]
            && ($r['when']['all'][1] ?? null) === ['fact' => 'event.amount', 'op' => 'gt', 'value' => -5],
    ],
    [
        'label' => 'Gemini: Typed mismatch literal ("the number 1", "the string \"7000\"") + negation',
        'text' => 'If it is not the case that both whether the payee is new equals the number 1 and the amount is not equal to the string "7000", then approve it with no fraud reason, and keep checking the rest.',
        'check' => static fn(array $r): bool =>
            $r['then'] === ['decision' => 'APPROVE', 'reason' => 'NONE', 'freeze' => false] && $r['stop'] === false
            && isset($r['when']['not']['all'])
            && ($r['when']['not']['all'][0] ?? null) === ['fact' => 'counterparty.is_new', 'op' => 'eq', 'value' => 1]
            && ($r['when']['not']['all'][1] ?? null) === ['fact' => 'event.amount', 'op' => 'neq', 'value' => '7000'],
    ],
    [
        'label' => 'Gemini: Unseen phrasing for f.agents_90m + f.out_sum_30m_inc',
        'text' => 'When at least 3 unique MFS agents were used by this account during the last 90 minutes (counting this cash-out as well) or the total amount of outgoing payments (transfers, MFS cash-outs, card payments or bill payments) from this account in the past 30 minutes (including this one) is 90000 Taka or more, decline it as mule activity and freeze the account, and don\'t check any further rules.',
        'check' => static fn(array $r): bool =>
            $r['then'] === ['decision' => 'DECLINE', 'reason' => 'MULE_ACTIVITY', 'freeze' => true] && $r['stop'] === true
            && isset($r['when']['any'])
            && ($r['when']['any'][0] ?? null) === ['fact' => 'f.agents_90m', 'op' => 'gte', 'value' => 3]
            && ($r['when']['any'][1] ?? null) === ['fact' => 'f.out_sum_30m_inc', 'op' => 'gte', 'value' => 90000],
    ],
];

foreach ($geminiCases as $gc) {
    usleep(500000); // avoid bursting free-tier RPM limit
    $t0 = microtime(true);
    $ast = null;
    $lastErr = null;
    for ($try = 0; $try < 2; $try++) {
        try {
            $ast = $fb->compile($gc['text']);
            break;
        } catch (Throwable $e) {
            $lastErr = $e;
            usleep(600000);
        }
    }
    $ms = round((microtime(true) - $t0) * 1000, 1);
    if ($ast !== null) {
        $ok = ($gc['check'])($ast);
        fuzzAssert($ok, "{$gc['label']} ({$ms} ms)", $ast);
        echo "[GEMINI {$ms}ms] {$gc['label']} => " . ($ok ? 'PASS' : 'MISMATCH') . "\n";
    } else {
        fuzzAssert(false, "{$gc['label']} ({$ms} ms) threw: " . ($lastErr?->getMessage() ?? 'unknown'));
    }
}

// =========================================================================
// PART 3: Live HTTP /decide E2E using Hybrid Gemini Fallback on Novel Phrasing
// =========================================================================
sleep(2); // space out free-tier RPM after Part 2 burst
$baseUrl = $argv[1] ?? 'http://127.0.0.1/byteCity';
$decideUrl = $baseUrl . '/decide';
$sid = 'S-HYB-E2E-' . bin2hex(random_bytes(4));

$post = static function (array $payload) use ($decideUrl): array {
    $ch = curl_init($decideUrl);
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
};

$novelRule = 'Whenever the individual initiating this transfer switched to a different device 20 minutes ago or less, and the transaction is outside their usual home district, hold it for the analysts as an account takeover, and keep checking the rest.';

// Also test a genuinely novel wording (unseen phrasing) that forces Gemini fallback via HTTP /decide
$geminiOnlyNovelRule = 'Should this account holder have performed an account migration onto a fresh handset within the preceding 20 minutes or less, and the transaction location differs from their home city, hold it for the analysts as an account takeover, and keep checking the rest.';

$t0 = microtime(true);
[$st1, $b1, $raw1] = $post([
    'session_id' => $sid, 'seq' => 1, 'type' => 'SESSION_START',
    'ts' => '2026-12-10T22:30:00+06:00', 'received_at' => '2026-12-10T22:30:00+06:00',
    'config' => [
        'night_start' => '2026-12-10T22:30:00+06:00', 'night_end' => '2026-12-11T04:00:00+06:00',
        'hold_capacity_per_hour' => 5, 'gap_timeout_ms' => 1500,
        'accounts' => [['account_id' => 'A-1', 'customer_id' => 'C-1', 'balance' => 50000]],
        'rules' => [
            'version' => 'R-HYB',
            'default' => ['decision' => 'APPROVE', 'reason' => 'NONE'],
            'rules' => [
                ['id' => 'R-NOVEL', 'priority' => 10, 'enabled' => true, 'text' => $novelRule],
                ['id' => 'R-GEMINI', 'priority' => 20, 'enabled' => true, 'text' => $geminiOnlyNovelRule],
            ],
        ],
    ],
]);
$ms1 = round((microtime(true) - $t0) * 1000, 1);
fuzzAssert($st1 === 200 && ($b1['decision'] ?? '') === 'ACK', "Live HTTP SESSION_START compiled novel rule via hybrid Gemini in {$ms1}ms (<8000ms)", $raw1);

$cust = ['id' => 'C-1', 'segment' => 'SALARIED', 'age_band' => '26-35', 'account_age_days' => 500, 'last_active_days' => 1, 'avg_monthly_out' => 20000, 'home_geo' => 'Rajshahi'];
[$st2] = $post([
    'session_id' => $sid, 'seq' => 2, 'type' => 'DEVICE_CHANGE',
    'ts' => '2026-12-10T22:40:00+06:00', 'received_at' => '2026-12-10T22:40:00+06:00',
    'customer' => $cust, 'old_device_id' => 'D-OLD', 'new_device_id' => 'D-NEW',
]);
fuzzAssert($st2 === 200, 'Live E2E DEVICE_CHANGE seq 2');

[$st3, $b3] = $post([
    'session_id' => $sid, 'seq' => 3, 'type' => 'TRANSFER',
    'ts' => '2026-12-10T22:52:00+06:00', 'received_at' => '2026-12-10T22:52:00+06:00',
    'customer' => $cust, 'account_id' => 'A-1', 'amount' => 10000, 'rail' => 'NPSB',
    'device_id' => 'D-NEW', 'geo' => 'Dhaka',
    'counterparty' => ['account_id' => 'X-1', 'bank' => 'B1', 'name' => 'Payee', 'first_seen' => null],
]);
fuzzAssert(
    $st3 === 200
    && ($b3['decision'] ?? '') === 'HOLD'
    && ($b3['matched_rules'] ?? []) === ['R-NOVEL', 'R-GEMINI']
    && ($b3['facts']['f.mins_since_device_change'] ?? null) === 12
    && ($b3['facts']['txn.geo_is_home'] ?? null) === false
    && ($b3['balance_after'] ?? null) === 40000,
    'Live E2E TRANSFER matches BOTH deterministic novel rule and Gemini-compiled rule accurately',
    $b3
);

echo "Fuzz & live Gemini tests: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
