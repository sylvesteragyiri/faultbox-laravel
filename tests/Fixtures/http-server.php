<?php

// Router for `php -S`, used by tests that need a real HTTP server.
// /status/503 answers 503, /slow/200 waits 200 ms, /redirect/2 redirects twice,
// /stall/600 stops halfway through the body for 600 ms,
// /headers answers with the headers it received, as JSON.
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($path === '/headers') {
    header('Content-Type: application/json');
    echo json_encode(array_change_key_case(getallheaders()));

    return;
}
if (preg_match('#^/status/(\d{3})#', $path, $m)) {
    http_response_code((int) $m[1]);
} elseif (preg_match('#^/slow/(\d+)#', $path, $m)) {
    usleep((int) $m[1] * 1000);
} elseif (preg_match('#^/redirect/(\d+)#', $path, $m)) {
    usleep(100_000);
    header('Location: ' . ((int) $m[1] > 1 ? '/redirect/' . ((int) $m[1] - 1) : '/slow/100'), true, 302);

    return;
}
header('Content-Type: text/plain');
if (preg_match('#^/stall/(\d+)#', $path, $m)) { // headers and half the body, then nothing
    header('Content-Length: 4');
    echo 'ok';
    flush();
    usleep((int) $m[1] * 1000);
}
echo 'ok';
