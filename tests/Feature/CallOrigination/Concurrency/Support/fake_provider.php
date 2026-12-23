<?php

declare(strict_types=1);

// Router script for `php -S` (T-032): a fake Cloudonix voice provider. POST /calls/{uuid}/application
// appends one line to $FAKE_PROVIDER_DIR/log (the request count the tests assert on) and answers 200
// with a token. $FAKE_PROVIDER_DIR/mode: "accept" (default), or "hold": touch "received", then keep the
// request open for 30 s (a worker killed meanwhile never sees the answer). No number is ever logged.
$dir = (string) getenv('FAKE_PROVIDER_DIR');
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

header('Content-Type: application/json');
if ($dir === '' || $_SERVER['REQUEST_METHOD'] !== 'POST' || preg_match('#^/calls/[^/]+/application$#', $path) !== 1) {
    http_response_code(404);
    echo '{}';

    return;
}

$log = fopen($dir.'/log', 'ab');
flock($log, LOCK_EX);
fwrite($log, microtime(true)."\n");
flock($log, LOCK_UN);
fclose($log);

$mode = is_file($dir.'/mode') ? trim((string) file_get_contents($dir.'/mode')) : 'accept';
if ($mode === 'hold') {
    touch($dir.'/received');
    sleep(30);
}

echo json_encode(['token' => 'fake-'.bin2hex(random_bytes(6))]);
