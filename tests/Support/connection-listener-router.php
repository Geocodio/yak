<?php

// Router script for `php -S` in tests: a tiny MCP-like server on a real socket.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($path === '/big') {
    header('Content-Type: application/json');
    for ($index = 0; $index < 400; $index++) {
        echo str_repeat('x', 4096);
        flush();
    }

    return;
}

if ($path === '/big-declared') {
    header('Content-Type: application/json');
    header('Content-Length: 50000');
    echo str_repeat('x', 50000);

    return;
}

if ($path === '/forbidden') {
    http_response_code(403);

    return;
}

if ($path === '/expired') {
    header('WWW-Authenticate: Bearer error="invalid_token"');

    return;
}

header('Content-Type: application/json');
echo json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['host' => $_SERVER['HTTP_HOST']]]);
