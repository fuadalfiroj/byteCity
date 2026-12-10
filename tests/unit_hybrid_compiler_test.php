<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Autoload.php';

use NightWatch\Compiler\CompilationFailedException;
use NightWatch\Compiler\GeminiFallback;
use NightWatch\Compiler\RuleCompiler;

$passed = 0;
$failed = 0;

function checkHybrid(bool $cond, string $label, mixed $detail = null): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        return;
    }
    $failed++;
    echo "[FAIL] {$label}" . ($detail !== null ? ' => ' . json_encode($detail, JSON_UNESCAPED_UNICODE) : '') . "\n";
}

// 1. Standard rule uses deterministic fast path ONLY (0 LLM calls)
$calls = 0;
$mockTransport = static function (string $url, array $headers, string $body, int $timeoutMs) use (&$calls): array {
    $calls++;
    return ['status' => 500, 'body' => '{}'];
};
$compiler = new RuleCompiler(new GeminiFallback($mockTransport));
$res = $compiler->compileSingleRule((object)[
    'id' => 'R1', 'priority' => 1, 'enabled' => true,
    'text' => 'If the amount is 5000 or more, then hold it for the analysts as mule activity, and keep checking the rest.'
]);
checkHybrid($calls === 0 && ($res['when']['fact'] ?? '') === 'event.amount', 'Fast path skips Gemini when deterministic succeeds cleanly');

// 2. Unseen structure triggers Gemini fallback and validates AST
$calls2 = 0;
$mockSuccess = static function () use (&$calls2): array {
    $calls2++;
    return [
        'status' => 200,
        'body' => json_encode([
            'candidates' => [[
                'content' => [
                    'parts' => [[
                        'text' => json_encode([
                            'when' => ['fact' => 'f.failed_logins_45m', 'op' => 'gte', 'value' => 3],
                            'then' => ['decision' => 'DECLINE', 'reason' => 'ACCOUNT_TAKEOVER', 'freeze' => true],
                            'stop' => true,
                        ]),
                    ]],
                ],
            ]],
        ]),
    ];
};
$compiler2 = new RuleCompiler(new GeminiFallback($mockSuccess));
$res2 = $compiler2->compileSingleRule((object)[
    'id' => 'R2', 'priority' => 1, 'enabled' => true,
    'text' => 'Weird phrasing that will decline when something happens.'
]);
checkHybrid(
    $calls2 === 1 && $res2['when'] === ['fact' => 'f.failed_logins_45m', 'op' => 'gte', 'value' => 3]
    && $res2['then']['freeze'] === true && $res2['stop'] === true,
    'Fallback compiles structural failure via Gemini',
    $res2
);

// 2b. Surgical AST merge preserves known deterministic leaves and only fills __undefined__
$merged = RuleCompiler::mergeUndefinedLeaves(
    ['all' => [
        ['fact' => 'f.last_memo', 'op' => 'neq', 'value' => 'nope'],
        ['fact' => '__undefined__', 'op' => 'lte', 'value' => 20],
    ]],
    ['all' => [
        ['fact' => 'f.last_out_memo', 'op' => 'neq', 'value' => 'nope'],
        ['fact' => 'f.mins_since_device_change', 'op' => 'lte', 'value' => 20],
    ]]
);
checkHybrid(
    ($merged['all'][0]['fact'] ?? '') === 'f.last_memo'
    && ($merged['all'][1]['fact'] ?? '') === 'f.mins_since_device_change',
    'Surgical merge preserves deterministic f.last_memo and fills __undefined__',
    $merged
);

// 3. Hallucinated keyword from LLM (e.g. f.out_count_45m) is forcibly sanitized to __undefined__
$mockHallucination = static function (): array {
    return [
        'status' => 200,
        'body' => json_encode([
            'candidates' => [[
                'content' => [
                    'parts' => [[
                        'text' => json_encode([
                            'when' => ['fact' => 'f.out_count_45m', 'op' => 'gte', 'value' => 2],
                            'then' => ['decision' => 'HOLD', 'reason' => 'MULE_ACTIVITY', 'freeze' => true],
                            'stop' => false,
                        ]),
                    ]],
                ],
            ]],
        ]),
    ];
};
$compiler3 = new RuleCompiler(new GeminiFallback($mockHallucination));
$res3 = $compiler3->compileSingleRule((object)[
    'id' => 'R3', 'priority' => 1, 'enabled' => true,
    'text' => 'If the customer has 2 or more outgoing payments in the 45m window, hold it for the analysts as mule activity, and keep checking the rest.'
]);
checkHybrid(
    $res3['when']['fact'] === '__undefined__' && $res3['then']['freeze'] === false,
    'Hallucinated keyword sanitized to __undefined__ and freeze forced false on HOLD',
    $res3
);

// 4. Gemini HTTP 500 during __undefined__ probe gracefully keeps deterministic AST (no 422!)
$calls4 = 0;
$mockOutage = static function () use (&$calls4): array {
    $calls4++;
    return ['status' => 503, 'body' => 'Service Unavailable'];
};
$compiler4 = new RuleCompiler(new GeminiFallback($mockOutage));
$res4 = $compiler4->compileSingleRule((object)[
    'id' => 'R4', 'priority' => 1, 'enabled' => true,
    'text' => "If the customer's risk score is more than 80, then decline it as mule activity, and don't check any further rules."
]);
checkHybrid(
    $calls4 >= 1 && $res4['when'] === ['fact' => '__undefined__', 'op' => 'gt', 'value' => 80],
    'Gemini 503 outage falls back cleanly to deterministic __undefined__ AST without 422',
    $res4
);

// 5. Invalid LLM AST (e.g. non-int for gt) is rejected properly
$threw = false;
try {
    GeminiFallback::validateAndNormalize([
        'when' => ['fact' => 'event.amount', 'op' => 'gt', 'value' => '5000'],
        'then' => ['decision' => 'HOLD', 'reason' => 'NONE', 'freeze' => false],
        'stop' => false,
    ]);
} catch (CompilationFailedException) {
    $threw = true;
}
checkHybrid($threw, 'Invalid operator value type from LLM rejected by strict validator');

echo "Hybrid compiler tests: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
