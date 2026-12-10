<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Autoload.php';

use NightWatch\Compiler\RuleCompiler;
use NightWatch\Database\Connection;
use NightWatch\Engine\NightProcessor;
use NightWatch\Http\ApiErrorException;
use NightWatch\Http\Request;
use NightWatch\Http\Response;
use NightWatch\Sequencer\SessionSequencer;
use NightWatch\Validation\EventValidator;

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$rawUri = $_SERVER['REQUEST_URI'] ?? '/';
$path = parse_url($rawUri, PHP_URL_PATH);
if (!is_string($path)) {
    $path = '/';
}

// Normalize optional subdirectory prefixes (e.g. /byteCity/public/health or /byteCity/health -> /health)
$scriptDir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? ''));
if ($scriptDir !== '/' && $scriptDir !== '.' && str_starts_with($path, $scriptDir)) {
    $path = substr($path, strlen($scriptDir));
}
$parentDir = str_replace('\\', '/', dirname($scriptDir));
if ($parentDir !== '/' && $parentDir !== '.' && str_starts_with($path, $parentDir)) {
    $path = substr($path, strlen($parentDir));
}
if ($path === '' || $path[0] !== '/') {
    $path = '/' . $path;
}

if ($method === 'GET' && $path === '/health') {
    if (Connection::ping()) {
        Response::json(200, '{"status":"ok"}');
    } else {
        Response::json(503, '{"status":"error"}');
    }
    exit;
}

if ($method === 'POST' && $path === '/decide') {
    try {
        $rawBody = file_get_contents('php://input');
        if ($rawBody === false) {
            throw new ApiErrorException(400, 'MALFORMED_JSON');
        }
        $event = Request::decodeJsonObject($rawBody);
        $meta = EventValidator::validateStateless($event);

        $sequencer = new SessionSequencer(new NightProcessor(new RuleCompiler()));
        [$status, $body] = $sequencer->handle($event, $meta);

        Response::json($status, $body);
    } catch (ApiErrorException $e) {
        Response::json($e->httpStatus, $e->toJson());
    } catch (Throwable $e) {
        error_log('[NightWatch] Unhandled error: ' . $e->getMessage());
        Response::json(500, '{"error":"INTERNAL_ERROR"}');
    }
    exit;
}

Response::json(404, '{"error":"NOT_FOUND"}');
