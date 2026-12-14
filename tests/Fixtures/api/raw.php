<?php

// One raw HTTP answer on a port, for answers that `php -S` cannot make: php raw.php <port> <mode>
[, $port, $mode] = $argv;
$server = stream_socket_server("tcp://127.0.0.1:{$port}");

// A connection that sends nothing is the test checking that the port is open.
do {
    $connection = stream_socket_accept($server, 15);
    $request = fread($connection, 65536);
} while ($request === '' || $request === false);

$answer = match ($mode) {
    'interim' => "HTTP/1.1 100 Continue\r\n\r\nHTTP/1.1 200 OK\r\nX-A: 1\r\nX-A: 2\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok",
    'folded' => "HTTP/1.1 200 OK\r\nSet-Cookie: a=1;\r\n  hidden=zzz\r\nX-B : 1\r\nContent-Length: 0\r\n\r\n",
    'garbage' => "this is not http\r\n\r\n",
    'early' => "HTTP/1.1 200 OK\r\nContent-Length: 100\r\n\r\nabc",
    default => '',
};

fwrite($connection, $answer);
fclose($connection);
