<?php

// A router for `php -S` in CurlHttpTest: echoes the request, or answers with the status in ?status=.
// GET /download serves 10,000 known bytes (byte i is chr(i % 251)), as a server that honours
// `Range: bytes=N-` (206), or with ?ignore_range=1 as one that doesn't (200, the whole file); ?empty=1
// is a 200 with no body.
if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/download') {
    $all = '';
    for ($i = 0; $i < 10000; $i++) {
        $all .= chr($i % 251);
    }
    if (isset($_GET['empty'])) {
        http_response_code(200);

        return;
    }
    if (isset($_GET['status'])) {
        http_response_code((int) $_GET['status']);
        echo '{"error":"not_found","message":"pruned"}';

        return;
    }
    if (!isset($_GET['ignore_range']) && preg_match('/^bytes=(\d+)-$/', $_SERVER['HTTP_RANGE'] ?? '', $m) === 1) {
        http_response_code(206);
        echo substr($all, (int) $m[1]);

        return;
    }
    echo $all;

    return;
}
$status = (int) ($_GET['status'] ?? 200);
http_response_code($status);
header('Content-Type: application/json');
echo json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'auth' => $_SERVER['HTTP_AUTHORIZATION'] ?? null,
    'agent' => $_SERVER['HTTP_X_BOTFARM_AGENT'] ?? null,
    'body' => file_get_contents('php://input'),
]);
