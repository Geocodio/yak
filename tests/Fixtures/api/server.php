<?php

// Router for `php -S`: the routes the SandboxCurl tests call. YAK_API_VISITS names a file that records every request path.
file_put_contents((string) getenv('YAK_API_VISITS'), $_SERVER['REQUEST_URI'] . "\n", FILE_APPEND);

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$key = $_SERVER['HTTP_X_API_KEY'] ?? ($_GET['k'] ?? '');

switch ($path) {
    case '/echo':
        header('Content-Type: application/json');
        echo json_encode([
            'method' => $_SERVER['REQUEST_METHOD'],
            'query' => $_SERVER['QUERY_STRING'] ?? '',
            'headers' => array_filter($_SERVER, fn ($name) => str_starts_with($name, 'HTTP_') || str_starts_with($name, 'CONTENT_'), ARRAY_FILTER_USE_KEY),
            'body' => base64_encode(file_get_contents('php://input')),
        ]);
        break;
    case '/redirect':
        header('Location: /visited', true, 302);
        break;
    case '/visited':
        echo 'visited';
        break;
    case '/big':
        header('Content-Type: text/plain; charset=utf-8');
        echo str_repeat('€', 699050) . 'ab';
        break;
    case '/stream':
        header('Content-Type: text/plain');
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        for ($index = 0; $index < 40; $index++) {
            echo str_repeat('x', 65536);
            flush();
        }
        break;
    case '/png':
        header('Content-Type: image/png');
        readfile(__DIR__ . '/../1x1.png');
        break;
    case '/hang':
        sleep(4);
        echo 'late';
        break;
    case '/cookie':
        header('Set-Cookie: session=abc123; Path=/');
        header('Set-Cookie: other=def456', false);
        header('X-Dup: 1', false);
        header('X-Dup: 2', false);
        echo 'cookies';
        break;
    case '/gzip':
        header('Content-Encoding: gzip');
        header('Content-Type: text/plain');
        echo gzencode('compressed text');
        break;
    case '/nocontent':
        http_response_code(204);
        break;
    case '/leak':
        header('X-Leaked: ' . $key);
        header('Content-Type: text/plain; charset=utf-8');
        echo implode("\n", [$key, rawurlencode($key), urlencode($key), strtolower(rawurlencode($key)), json_encode($key), json_encode($key, JSON_UNESCAPED_SLASHES), json_encode(['k' => $key]), json_encode($key, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), strtolower(json_encode($key, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)), htmlspecialchars($key, ENT_QUOTES)]);
        break;
    case '/straddle':
        header('Content-Type: text/plain');
        $before = str_repeat($key . '.', (int) ($_GET['rep'] ?? 0));
        echo $before . str_repeat('a', (int) $_GET['at'] - strlen($before)) . $key . str_repeat('a', 2097152);
        break;
    default:
        http_response_code(404);
}
