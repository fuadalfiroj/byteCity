<?php
declare(strict_types=1);

$baseUrl = $argv[1] ?? 'http://127.0.0.1/byteCity';
$tests = [
    'unit_compiler_test.php' => false,
    'unit_hybrid_compiler_test.php' => false,
    'fuzz_random_rules_test.php' => true,
    'verify_night0.php' => true,
    'unit_validation_test.php' => true,
    'e2e_mechanics_test.php' => true,
    'e2e_all_features_test.php' => true,
    'concurrency_test.php' => true,
];

$allOk = true;
foreach ($tests as $file => $needsUrl) {
    $path = __DIR__ . DIRECTORY_SEPARATOR . $file;
    $cmd = 'php ' . escapeshellarg($path) . ($needsUrl ? (' ' . escapeshellarg($baseUrl)) : '');
    echo "=== Running {$file} ===\n";
    passthru($cmd, $code);
    if ($code !== 0) {
        $allOk = false;
        echo "!!! {$file} exited with code {$code} !!!\n";
    }
    echo "\n";
}

exit($allOk ? 0 : 1);
