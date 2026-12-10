<?php
declare(strict_types=1);

/**
 * Live HTTP verification against Night_Watch_Night_0.json, including out-of-order wave [4, 3]
 * dispatched concurrently via curl_multi with realistic stagger.
 */

$baseUrl = $argv[1] ?? 'http://127.0.0.1/byteCity';
$night0Path = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'ProblemSet' . DIRECTORY_SEPARATOR . 'Night_Watch_Night_0.json';
$data = json_decode((string)file_get_contents($night0Path), true, 512, JSON_THROW_ON_ERROR);

// Use a fresh unique session_id per test run so repeated runs stay isolated,
// or pass --exact to test exact S-014 after truncating DB.
$exact = in_array('--exact', $argv, true);
$sessionId = $exact ? 'S-014' : ('S-014-TEST-' . bin2hex(random_bytes(4)));

function httpRequest(string $method, string $url, ?string $body = null): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) {
        throw new RuntimeException("HTTP error on {$url}: {$err}");
    }
    return [$status, $raw];
}

function assertMatchesExpected(int $seq, int $actualStatus, string $actualRaw, int $expectedStatus, array $expectedBody): void
{
    if ($actualStatus !== $expectedStatus) {
        throw new RuntimeException("Seq {$seq}: expected HTTP {$expectedStatus}, got {$actualStatus}. Body: {$actualRaw}");
    }
    $actual = json_decode($actualRaw, true, 512, JSON_THROW_ON_ERROR);

    foreach (['decision', 'reason_codes', 'matched_rules', 'actions'] as $field) {
        if (($actual[$field] ?? null) !== $expectedBody[$field]) {
            throw new RuntimeException(
                "Seq {$seq} mismatch on '{$field}': expected " . json_encode($expectedBody[$field]) .
                ", got " . json_encode($actual[$field] ?? null)
            );
        }
    }

    if (array_key_exists('balance_after', $expectedBody)) {
        if (($actual['balance_after'] ?? null) !== $expectedBody['balance_after']) {
            throw new RuntimeException(
                "Seq {$seq} mismatch on 'balance_after': expected {$expectedBody['balance_after']}, got " .
                json_encode($actual['balance_after'] ?? null)
            );
        }
    }

    if (array_key_exists('facts', $expectedBody)) {
        if (!isset($actual['facts']) || !is_array($actual['facts'])) {
            throw new RuntimeException("Seq {$seq}: missing facts object");
        }
        foreach ($expectedBody['facts'] as $k => $v) {
            if (!array_key_exists($k, $actual['facts']) || $actual['facts'][$k] !== $v) {
                throw new RuntimeException(
                    "Seq {$seq} fact '{$k}': expected " . json_encode($v) .
                    ", got " . json_encode($actual['facts'][$k] ?? '__ABSENT__')
                );
            }
        }
        // Check no extra unrequested facts
        $extra = array_diff(array_keys($actual['facts']), array_keys($expectedBody['facts']));
        if ($extra !== []) {
            throw new RuntimeException("Seq {$seq} has unexpected extra facts: " . implode(', ', $extra));
        }
    }

    if (array_key_exists('explanation', $expectedBody)) {
        if (!isset($actual['explanation']) || !is_string($actual['explanation']) || $actual['explanation'] === '') {
            throw new RuntimeException("Seq {$seq}: missing non-empty explanation on money event");
        }
    }
}

// 1. Check /health
[$hStatus, $hRaw] = httpRequest('GET', $baseUrl . '/health');
if ($hStatus !== 200 || json_decode($hRaw, true) !== ['status' => 'ok']) {
    throw new RuntimeException("Health check failed: HTTP {$hStatus} {$hRaw}");
}
echo "[OK] GET /health -> 200 {\"status\":\"ok\"}\n";

// Index deliveries by seq
$bySeq = [];
foreach ($data['deliveries'] as $d) {
    $d['event']['session_id'] = $sessionId;
    $bySeq[(int)$d['event']['seq']] = $d;
}

// Send seq 1 and seq 2 sequentially
foreach ([1, 2] as $seq) {
    $d = $bySeq[$seq];
    [$st, $raw] = httpRequest('POST', $baseUrl . '/decide', json_encode($d['event'], JSON_UNESCAPED_UNICODE));
    assertMatchesExpected($seq, $st, $raw, (int)$d['status'], $d['body']);
    echo "[OK] seq {$seq} ({$d['event']['type']}) matched expected response.\n";
}

// Send wave [4, 3] concurrently out-of-order: 4 first, then 3 after 40ms
$mh = curl_multi_init();
$handles = [];
foreach ([4, 3] as $idx => $seq) {
    if ($idx === 1) {
        usleep(40000); // 40ms stagger (< 100ms per spec)
    }
    $d = $bySeq[$seq];
    $ch = curl_init($baseUrl . '/decide');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($d['event'], JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT => 10,
    ]);
    curl_multi_add_handle($mh, $ch);
    $handles[$seq] = $ch;
    // Pump curl_multi once so seq 4 actually hits the server before seq 3 is sent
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

foreach ($handles as $seq => $ch) {
    $raw = (string)curl_multi_getcontent($ch);
    $st = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_multi_remove_handle($mh, $ch);
    curl_close($ch);
    $d = $bySeq[$seq];
    assertMatchesExpected($seq, $st, $raw, (int)$d['status'], $d['body']);
    echo "[OK] seq {$seq} (OOO {$d['event']['type']}) matched expected response.\n";
}
curl_multi_close($mh);

// Send seq 5, 6, 7 sequentially
foreach ([5, 6, 7] as $seq) {
    $d = $bySeq[$seq];
    [$st, $raw] = httpRequest('POST', $baseUrl . '/decide', json_encode($d['event'], JSON_UNESCAPED_UNICODE));
    assertMatchesExpected($seq, $st, $raw, (int)$d['status'], $d['body']);
    echo "[OK] seq {$seq} ({$d['event']['type']}) matched expected response.\n";
}

// Verify idempotent duplicate of seq 6 after SESSION_END returns exact same body
$d6 = $bySeq[6];
[$stDup, $rawDup] = httpRequest('POST', $baseUrl . '/decide', json_encode($d6['event'], JSON_UNESCAPED_UNICODE));
assertMatchesExpected(6, $stDup, $rawDup, (int)$d6['status'], $d6['body']);
echo "[OK] Duplicate of seq 6 returned exact cached response.\n";

echo "ALL NIGHT 0 CHECKS PASSED!\n";
