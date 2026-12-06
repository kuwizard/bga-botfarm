<?php

// A router for `php -S` in CurlHttpTest: echoes the request, or answers with the status in ?status=
$status = (int) ($_GET['status'] ?? 200);
http_response_code($status);
header('Content-Type: application/json');
echo json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'auth' => $_SERVER['HTTP_AUTHORIZATION'] ?? null,
    'agent' => $_SERVER['HTTP_X_BOTFARM_AGENT'] ?? null,
    'body' => file_get_contents('php://input'),
]);
