<?php
declare(strict_types=1);
session_start();
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../inc/db.php';

if (empty($_SESSION['uid'])) {
    http_response_code(401);
    echo json_encode(['code'=>401,'msg'=>'未登录'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $pdo = db_read();
    $rows = $pdo->query("SELECT id, name, title, dept FROM teacher ORDER BY id")->fetchAll();
    echo json_encode(['code'=>0,'items'=>$rows], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['code'=>500,'msg'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
}
