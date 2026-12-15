<?php

// Router of PHP's built-in server for CurlTransportTest: echoes the request, or misbehaves on purpose.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($path === '/slow') {
    sleep(2);
}
if ($path === '/redirect') {
    header('Location: /echo', true, 302);
    exit;
}
if ($path === '/limited') {
    header('Retry-After: 9', true, 429);
}

echo json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'uri' => $_SERVER['REQUEST_URI'],
    'signature' => $_SERVER['HTTP_X_SIGNATURE'] ?? null,
    'body' => file_get_contents('php://input'),
]);
