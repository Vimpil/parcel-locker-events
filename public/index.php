<?php

declare(strict_types=1);

use Lockers\Access;
use Lockers\Event;
use Lockers\InvalidEvent;
use Lockers\Received;
use Lockers\Receiver;

const LONGEST_BODY = 65_536;

// Before anything else can fail. A locker takes any 2xx for "stored" and forgets the event, and PHP answers 200 when
// it prints an error itself. So whatever goes wrong here must be a 503: "not stored, send it again".
ini_set('display_errors', '0');
http_response_code(503);
set_exception_handler(static function (Throwable $error): void {
    error_log((string) $error);
    header('Retry-After: 10');
    header('Content-Type: application/json');
    echo '{"error":"not stored, please send it again"}';
});

require __DIR__ . '/../bootstrap.php';

/** @param array<string, string> $body */
function answer(int $status, array $body): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($body, JSON_THROW_ON_ERROR);
    exit;
}

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (!is_string($path) || !preg_match('#^/lockers/([\w-]{1,20})/events$#D', $path, $match)) {
    answer(404, ['error' => 'not found']);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    answer(405, ['error' => 'use POST']);
}

$db = database();
$token = preg_replace('/^Bearer /i', '', $_SERVER['HTTP_AUTHORIZATION'] ?? '');
if (!(new Access($db))->allows($match[1], (string) $token)) {
    header('WWW-Authenticate: Bearer');
    answer(401, ['error' => 'unknown locker or wrong token']);
}

$text = (string) file_get_contents('php://input', length: LONGEST_BODY + 1);
if (strlen($text) > LONGEST_BODY) {
    answer(413, ['error' => 'the event is too long']);
}
try {
    $input = json_decode($text, true, 8, JSON_THROW_ON_ERROR);
    $event = Event::fromArray($match[1], is_array($input) ? $input : []);
} catch (JsonException) {
    answer(400, ['error' => 'body is not valid JSON']);
} catch (InvalidEvent $error) {
    answer(422, ['error' => $error->getMessage()]);
}

// 2xx means "stored, stop repeating". It does not mean "applied": that happens later and in order.
match ((new Receiver($db))->receive($event)) {
    Received::New => answer(202, ['status' => 'stored']),
    Received::Repeat => answer(200, ['status' => 'already stored']),
    Received::Conflict => answer(409, ['error' => 'this seq was used for a different event']),
    Received::UnknownLocker => answer(401, ['error' => 'unknown locker or wrong token']),
};
