<?php
declare(strict_types=1);
session_start();
header('Content-Type: application/json; charset=utf-8');

if (empty($_SESSION['uid'])) {
    http_response_code(401);
    echo json_encode(['code'=>401,'msg'=>'未登录'], JSON_UNESCAPED_UNICODE);
    exit;
}

echo json_encode([
    'code' => 0,
    'role' => $_SESSION['role'],
    'name' => $_SESSION['name'],
    'sid'  => $_SESSION['sid'] ?? null,
    'tid'  => $_SESSION['tid'] ?? null
], JSON_UNESCAPED_UNICODE);
