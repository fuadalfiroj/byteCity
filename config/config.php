<?php
declare(strict_types=1);

namespace NightWatch;

/**
 * Pure-PHP configuration loader reading environment variables and optional .env file.
 */
final class Config
{
    private static ?array $cached = null;

    /**
     * Load and return normalized application configuration.
     *
     * @return array<string, mixed>
     */
    public static function load(): array
    {
        if (self::$cached !== null) {
            return self::$cached;
        }

        $rootDir = dirname(__DIR__);
        $envFile = $rootDir . DIRECTORY_SEPARATOR . '.env';
        $fileVars = self::parseEnvFile($envFile);

        $get = static function (string $key, string $default) use ($fileVars): string {
            $val = getenv($key);
            if ($val !== false && $val !== '') {
                return (string)$val;
            }
            if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
                return (string)$_ENV[$key];
            }
            if (isset($fileVars[$key]) && $fileVars[$key] !== '') {
                return $fileVars[$key];
            }
            return $default;
        };

        self::$cached = [
            'db' => [
                'host' => $get('NW_DB_HOST', '127.0.0.1'),
                'port' => (int)$get('NW_DB_PORT', '3306'),
                'name' => $get('NW_DB_NAME', 'night_watch'),
                'user' => $get('NW_DB_USER', 'root'),
                'pass' => $get('NW_DB_PASS', ''),
            ],
            'poll_interval_us' => max(2000, (int)$get('NW_POLL_INTERVAL_US', '5000')),
            'request_deadline_ms' => max(2000, (int)$get('NW_REQUEST_DEADLINE_MS', '7500')),
            'compiler' => [
                'mode' => strtolower($get('NW_COMPILER_MODE', 'hybrid')), // 'hybrid' | 'deterministic'
                'gemini_api_key' => $get('NW_GEMINI_API_KEY', ''),
                'gemini_model' => $get('NW_GEMINI_MODEL', 'gemini-flash-lite-latest,gemini-3.5-flash-lite,gemini-3-flash-preview'),
                'gemini_timeout_ms' => max(1000, min(5500, (int)$get('NW_GEMINI_TIMEOUT_MS', '5500'))),
            ],
        ];

        return self::$cached;
    }

    /**
     * Parse a simple KEY=VALUE .env file without external dependencies.
     *
     * @return array<string, string>
     */
    private static function parseEnvFile(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            return [];
        }
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return [];
        }
        $out = [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $pos = strpos($trimmed, '=');
            if ($pos === false) {
                continue;
            }
            $key = trim(substr($trimmed, 0, $pos));
            $val = trim(substr($trimmed, $pos + 1));
            if (
                strlen($val) >= 2 &&
                (($val[0] === '"' && $val[strlen($val) - 1] === '"') ||
                 ($val[0] === "'" && $val[strlen($val) - 1] === "'"))
            ) {
                $val = substr($val, 1, -1);
            }
            if ($key !== '') {
                $out[$key] = $val;
            }
        }
        return $out;
    }
}
