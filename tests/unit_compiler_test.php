<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Autoload.php';

use NightWatch\Compiler\KeywordCatalog;
use NightWatch\Compiler\RuleCompiler;
use NightWatch\Compiler\UnicodeNormalizer;

$compiler = new RuleCompiler();
$passed = 0;
$failed = 0;

function check(bool $cond, string $label, mixed $actual = null, mixed $expected = null): void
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

// 1. Verify exact Night 0 R-1 and R-2 rules match Rule Language §1.7 AST
$r1Text = "If the customer's SIM was swapped 60 minutes ago or less, and it's a transfer to a payee they have never paid before, and on top of both of those either the amount is 50000 Taka or more or the account has already sent 1 or more outgoing payments (transfers, MFS cash-outs, card payments or bill payments) in the 10 minutes before this one, then decline it as an account takeover, freeze the account, and don't check any further rules.";
$r2Text = "Decline it as an account takeover and freeze the account when three things come together: the customer's latest SIM swap was 60 minutes ago or less, it's a transfer to a payee this customer has never paid before, and either the amount is at least 50000 Taka or this account already made at least 1 outgoing payment (a transfer, MFS cash-out, card payment or bill payment) in the 10 minutes before this one. Once that matches, don't check any further rules.";
$r3Text = "If the customer has failed to log in 2 or more times in the 45 minutes before this event, and their SIM was swapped 60 minutes ago or less, hold it for the analysts as an account takeover, and keep checking the rest.";

$expectedR2 = [
    'id' => 'R-ATO-02',
    'priority' => 10,
    'enabled' => true,
    'when' => [
        'all' => [
            ['fact' => 'f.mins_since_sim_swap', 'op' => 'lte', 'value' => 60],
            ['fact' => 'counterparty.is_new', 'op' => 'eq', 'value' => true],
            [
                'any' => [
                    ['fact' => 'event.amount', 'op' => 'gte', 'value' => 50000],
                    ['fact' => 'f.out_count_10m', 'op' => 'gte', 'value' => 1],
                ],
            ],
        ],
    ],
    'then' => ['decision' => 'DECLINE', 'reason' => 'ACCOUNT_TAKEOVER', 'freeze' => true],
    'stop' => true,
];

$c1 = $compiler->compileSingleRule((object)['id' => 'R-ATO-02', 'priority' => 10, 'enabled' => true, 'text' => $r1Text]);
$c2 = $compiler->compileSingleRule((object)['id' => 'R-ATO-02', 'priority' => 10, 'enabled' => true, 'text' => $r2Text]);
check($c1 === $expectedR2, 'Night 0 R-1 R-ATO-02 exact AST', $c1, $expectedR2);
check($c2 === $expectedR2, 'Night 0 R-2 R-ATO-02 exact AST', $c2, $expectedR2);

$c3 = $compiler->compileSingleRule((object)['id' => 'R-ATO-03', 'priority' => 20, 'enabled' => true, 'text' => $r3Text]);
$expectedR3 = [
    'id' => 'R-ATO-03',
    'priority' => 20,
    'enabled' => true,
    'when' => [
        'all' => [
            ['fact' => 'f.failed_logins_45m', 'op' => 'gte', 'value' => 2],
            ['fact' => 'f.mins_since_sim_swap', 'op' => 'lte', 'value' => 60],
        ],
    ],
    'then' => ['decision' => 'HOLD', 'reason' => 'ACCOUNT_TAKEOVER', 'freeze' => false],
    'stop' => false,
];
check($c3 === $expectedR3, 'Night 0 R-2 R-ATO-03 exact AST', $c3, $expectedR3);

// 2. Test all 49 f.* features + tricky disambiguations
$featureTexts = [
    'f.agents_90m' => "If the number of different values of event.agent_id among the earlier MFS cash-outs of the same account in the 90 minutes before this event (the current event also counts) is 3 or more, then hold it for the analysts as mule activity, and keep checking the rest.",
    'f.bills_20m' => "If the number of earlier bill payments of the same account in the 20 minutes before this event is 4 or more, then decline it as card testing, and don't check any further rules.",
    'f.card_cnt_5m' => "If the number of earlier card payments of the same card in the 5 minutes before this event is 3 or more, then hold it for the analysts as card testing, and keep checking the rest.",
    'f.card_count_10m' => "If the number of earlier card payments of the same card in the 10 minutes before this event is 4 or more, then hold it for the analysts as card testing, and keep checking the rest.",
    'f.card_txn_15m' => "If the number of earlier card payments of the same card in the 15 minutes before this event is 5 or more, then hold it for the analysts as card testing, and keep checking the rest.",
    'f.card_30m' => "If the number of earlier card payments of the same card in the 30 minutes before this event is 6 or more, then hold it for the analysts as card testing, and keep checking the rest.",
    'f.card_max_120m' => "If the largest amount among the earlier card payments of the same card in the 120 minutes before this event (including the current event) is more than 25000 Taka, then decline it as card testing, and don't check any further rules.",
    'f.card_max_30m' => "If the largest amount among the earlier card payments of the same card in the 30 minutes before this event is 20000 or more, then hold it for the analysts as card testing, and keep checking the rest.",
    'f.cash_count_60m' => "If the number of earlier MFS cash-outs of the same customer in the 60 minutes before this event is 3 or more, then hold it for the analysts as mule activity, and keep checking the rest.",
    'f.cash_max_45m' => "If the largest amount among the earlier MFS cash-outs of the same account in the 45 minutes before this event is more than 10000, then hold it for the analysts as mule activity, and keep checking the rest.",
    'f.cashouts_10m' => "If the number of earlier MFS cash-outs of the same account in the 10 minutes before this event is at least 2, then decline it as mule activity, and don't check any further rules.",
    'f.cp_senders_30m' => "If the number of different accounts among the earlier transfers to the same payee account in the 30 minutes before this event (current event also counts) is 3 or more, then hold it for the analysts as mule activity, and keep checking the rest.",
    'f.cust_amt_60m' => "If the sum of amount over the earlier transfers or logins of the same customer in the 60 minutes before this event is 100000 or more, then decline it as an account takeover, and don't check any further rules.",
    'f.dev_big_60m' => "If the number of earlier transfers or MFS cash-outs of the same device whose amount is at least 10000 in the 60 minutes before this event is 2 or more, then decline it as mule activity, and don't check any further rules.",
    'f.dev_fail_30m' => "If the number of earlier failed logins on the same device in the 30 minutes before this event is 3 or more, then decline it as an account takeover, and don't check any further rules.",
    'f.dev_people_60m' => "If the number of different customers among the earlier logins or transfers of the same device in the 60 minutes before this event is 2 or more, then decline it as mule activity, and don't check any further rules.",
    'f.devices_60m' => "If the number of different devices among the earlier logins of the same customer in the 60 minutes before this event is 3 or more, then hold it for the analysts as an account takeover, and keep checking the rest.",
    'f.failed_25m' => "If the number of earlier failed logins of the same customer in the 25 minutes before this event is 3 or more, then hold it for the analysts as an account takeover, and keep checking the rest.",
    'f.failed_logins_20m' => "If the number of earlier failed logins of the same customer in the 20 minutes before this event is 3 or more, then hold it for the analysts as an account takeover, and keep checking the rest.",
    'f.failed_logins_30m' => "If the number of earlier failed logins of the same customer in the 30 minutes before this event is 3 or more, then hold it for the analysts as an account takeover, and keep checking the rest.",
    'f.failed_logins_60m' => "If the number of earlier failed logins of the same customer in the 60 minutes before this event is 3 or more, then hold it for the analysts as an account takeover, and keep checking the rest.",
    'f.last_memo' => "If the memo of the latest earlier transfer of the same account contains any of these, ignoring case: \"invest\", then hold it for the analysts as a social engineering scam, and keep checking the rest.",
    'f.last_out_memo' => "If the memo of the latest earlier transfer or MFS cash-out of the same account contains any of these, ignoring case: \"urgent\", then hold it for the analysts as a social engineering scam, and keep checking the rest.",
    'f.last_reset_method' => "If the reset method of the latest earlier password reset of the same customer equals \"CALL_CENTER\", then decline it as an account takeover, and don't check any further rules.",
    'f.mins_since_device_change' => "If the minutes since the latest earlier device change of the same customer is 15 or less, then hold it for the analysts as an account takeover, and keep checking the rest.",
    'f.mins_since_fail' => "If the minutes since the latest earlier failed login of the same customer is 10 or less, then hold it for the analysts as an account takeover, and keep checking the rest.",
    'f.mins_since_login' => "If the minutes since the latest earlier successful login of the same customer is 5 or less, then approve it with no fraud reason, and keep checking the rest.",
    'f.mins_since_out' => "If the minutes since the latest earlier outgoing payment (transfer, MFS cash-out, card payment or bill payment) of the same account is 2 or less, then hold it for the analysts as mule activity, and keep checking the rest.",
    'f.mins_since_reset' => "If the minutes since the latest earlier password reset of the same customer is 30 or less, then decline it as an account takeover, and don't check any further rules.",
    'f.new_device' => "If the new device from the latest earlier device change of the same customer is missing or null, then approve it with no fraud reason, and keep checking the rest.",
    'f.out_cnt_60m' => "If the number of earlier outgoing payments (transfers, MFS cash-outs, card payments or bill payments) of the same account in the 60 minutes before this event is 5 or more, then hold it for the analysts as mule activity, and keep checking the rest.",
    'f.out_count_15m' => "If the number of earlier outgoing payments (transfers, MFS cash-outs, card payments or bill payments) of the same account in the 15 minutes before this event is 3 or more, then hold it for the analysts as mule activity, and keep checking the rest.",
    'f.out_count_20m' => "If the number of earlier outgoing payments (transfers, MFS cash-outs, card payments or bill payments) of the same account in the 20 minutes before this event is 3 or more, then hold it for the analysts as mule activity, and keep checking the rest.",
    'f.out_count_25m' => "If the number of earlier outgoing payments (transfers, MFS cash-outs, card payments or bill payments) of the same account in the 25 minutes before this event is 3 or more, then hold it for the analysts as mule activity, and keep checking the rest.",
    'f.out_count_30m' => "If the number of earlier outgoing payments (transfers, MFS cash-outs, card payments or bill payments) of the same account in the 30 minutes before this event is 3 or more, then hold it for the analysts as mule activity, and keep checking the rest.",
    'f.out_new_sum_90m' => "If the sum of amount over the earlier transfers of the same account whose first_seen is missing or null, whose time is in the 90 minutes before this event is 100000 or more, then decline it as a dormant reactivation, and don't check any further rules.",
    'f.out_sum_30m_inc' => "If the sum of amount over the earlier outgoing payments (transfers, MFS cash-outs, card payments or bill payments) of the same account in the 30 minutes before this event (the current event also counts) is 80000 or more, then decline it as a dormant reactivation, and don't check any further rules.",
    'f.out_sum_15m' => "If the sum of amount over the earlier outgoing payments (transfers, MFS cash-outs, card payments or bill payments) of the same account in the 15 minutes before this event is 50000 or more, then hold it for the analysts as mule activity, and keep checking the rest.",
    'f.out_sum_30m' => "If the sum of amount over the earlier outgoing payments (transfers, MFS cash-outs, card payments or bill payments) of the same account in the 30 minutes before this event is 50000 or more, then hold it for the analysts as mule activity, and keep checking the rest.",
    'f.out_sum_60m' => "If the sum of amount over the earlier outgoing payments (transfers, MFS cash-outs, card payments or bill payments) of the same account in the 60 minutes before this event is 50000 or more, then hold it for the analysts as mule activity, and keep checking the rest.",
    'f.out_sum_90m' => "If the sum of amount over the earlier outgoing payments (transfers, MFS cash-outs, card payments or bill payments) of the same account in the 90 minutes before this event is 50000 or more, then hold it for the analysts as mule activity, and keep checking the rest.",
    'f.payers_60m' => "If the number of different accounts among the earlier transfers of the same payee account in the 60 minutes before this event is 4 or more, then hold it for the analysts as mule activity, and keep checking the rest.",
    'f.senders_15m' => "If the number of different accounts among the earlier transfers of the same payee account in the 15 minutes before this event (the current event also counts) is 3 or more, then hold it for the analysts as mule activity, and keep checking the rest.",
    'f.senders_to_cp_60m' => "If the number of different accounts among the earlier transfers of the same payee account in the 60 minutes before this event (the current event also counts) is 4 or more, then decline it as mule activity, and don't check any further rules.",
    'f.small_card_10m' => "If the number of earlier card payments of the same card whose amount is at most 100 in the 10 minutes before this event is 3 or more, then decline it as card testing, and don't check any further rules.",
    'f.tr_max_60m' => "If the largest amount among the earlier transfers of the same account in the 60 minutes before this event is more than 50000, then hold it for the analysts as mule activity, and keep checking the rest.",
];

foreach ($featureTexts as $expectedKw => $txt) {
    $res = $compiler->compileSingleRule((object)['id' => 'T', 'priority' => 1, 'enabled' => true, 'text' => $txt]);
    check(($res['when']['fact'] ?? null) === $expectedKw, "Feature mapping: {$expectedKw}", $res['when']['fact'] ?? null, $expectedKw);
}

// 3. Test nested groups, negation, type mismatches, empty lists, empty groups, unknown facts, outcome-first
$edgeCases = [
    [
        'label' => 'Empty condition group & empty list',
        'text' => 'If all of an empty list of conditions are met, which is always true, then approve it with no fraud reason, and keep checking the rest.',
        'when' => ['all' => []],
    ],
    [
        'label' => 'Empty list in not_in (1-item & 0-item)',
        'text' => "If both the merchant's country is none of these: \"BD\" and the rail is one of an empty list of values, which is never true, then hold it for the analysts as card testing, and keep checking the rest.",
        'when' => [
            'all' => [
                ['fact' => 'event.merchant.country', 'op' => 'not_in', 'value' => ['BD']],
                ['fact' => 'event.rail', 'op' => 'in', 'value' => []],
            ],
        ],
    ],
    [
        'label' => 'Negated nested group',
        'text' => "If it is not the case that either the amount is less than 1000 or the transaction is in the customer's home city, then hold it for the analysts as a dormant reactivation, and keep checking the rest.",
        'when' => [
            'not' => [
                'any' => [
                    ['fact' => 'event.amount', 'op' => 'lt', 'value' => 1000],
                    ['fact' => 'txn.geo_is_home', 'op' => 'eq', 'value' => true],
                ],
            ],
        ],
    ],
    [
        'label' => 'Typed mismatch literal ("the number 1", "the string \"7000\"")',
        'text' => 'If both whether the payee is new equals the number 1 and the amount is not equal to the string "7000", then decline it as mule activity, and don\'t check any further rules.',
        'when' => [
            'all' => [
                ['fact' => 'counterparty.is_new', 'op' => 'eq', 'value' => 1],
                ['fact' => 'event.amount', 'op' => 'neq', 'value' => '7000'],
            ],
        ],
    ],
    [
        'label' => 'Bangla contains_any with quoted outcome word inside memo',
        'text' => 'If the memo contains any of these, ignoring case: "জরুরি", "approve", "Cash out", then hold it for the analysts as a social engineering scam, and keep checking the rest.',
        'when' => [
            'fact' => 'event.memo',
            'op' => 'contains_any',
            'value' => ['জরুরি', 'approve', 'Cash out'],
        ],
    ],
    [
        'label' => 'Undefined window (45m for out_count) & undefined metric (risk score) compile cleanly to __undefined__',
        'text' => "If either the customer's risk score is more than 80 or the number of earlier outgoing payments (transfers, MFS cash-outs, card payments or bill payments) of the same account in the 45 minutes before this event is 2 or more, then decline it as mule activity, and don't check any further rules.",
        'when' => [
            'any' => [
                ['fact' => '__undefined__', 'op' => 'gt', 'value' => 80],
                ['fact' => '__undefined__', 'op' => 'gte', 'value' => 2],
            ],
        ],
    ],
    [
        'label' => 'Age band list with 60+ and spoken count inside both',
        'text' => 'If both two things hold: the customer\'s age band is one of 18-25 or 60+ and this event is a card payment, and the amount is 50 or more, then hold it for the analysts as card testing, and keep checking the rest.',
        'when' => [
            'all' => [
                ['all' => [
                    ['fact' => 'event.customer.age_band', 'op' => 'in', 'value' => ['18-25', '60+']],
                    ['fact' => 'event.type', 'op' => 'eq', 'value' => 'CARD_TXN'],
                ]],
                ['fact' => 'event.amount', 'op' => 'gte', 'value' => 50],
            ],
        ],
    ],
    [
        'label' => 'Negative integer & aged 60 or more & elderly',
        'text' => 'Hold it for the analysts as a social engineering scam when all of these: the customer is aged 60 or more, the customer is an elderly customer, and the amount is more than -5. Once that matches, keep checking the rest.',
        'when' => [
            'all' => [
                ['fact' => 'event.customer.age_band', 'op' => 'eq', 'value' => '60+'],
                ['fact' => 'event.customer.segment', 'op' => 'eq', 'value' => 'ELDERLY'],
                ['fact' => 'event.amount', 'op' => 'gt', 'value' => -5],
            ],
        ],
    ],
];

foreach ($edgeCases as $ec) {
    $res = $compiler->compileSingleRule((object)['id' => 'E', 'priority' => 1, 'enabled' => true, 'text' => $ec['text']]);
    check($res['when'] === $ec['when'], $ec['label'], $res['when'], $ec['when']);
}

// 4. Verify UnicodeNormalizer handles decomposed Bengali & Latin NFC properly
$decomposedBangla = "\u{09AC}\u{09BE}\u{0982}\u{09B2}\u{09BE} \u{09A1}\u{09BC}\u{09BF} \u{0995}\u{09C7}\u{09BE}\u{09A1}"; // বাংলা ড+়+ি ক+ে+া+ড
$composedBangla = "\u{09AC}\u{09BE}\u{0982}\u{09B2}\u{09BE} \u{09DC}\u{09BF} \u{0995}\u{09CB}\u{09A1}";     // বাংলা ড়ি কোড
check(UnicodeNormalizer::nfcLower($decomposedBangla) === UnicodeNormalizer::nfcLower($composedBangla), 'Bengali NFD->NFC normalization equivalence');

echo "Compiler tests: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
