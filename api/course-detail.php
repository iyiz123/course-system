<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../inc/db.php';

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    http_response_code(400);
    echo json_encode(['code'=>400,'msg'=>'缺少课程 ID'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $pdo = db_read();
    $st = $pdo->prepare("SELECT c.*, t.name AS tname, t.title, t.dept, t.intro AS tintro
                         FROM course c LEFT JOIN teacher t ON t.id=c.teacher_id
                         WHERE c.course_id=? LIMIT 1");
    $st->execute([$id]);
    $c = $st->fetch();
    if (!$c) {
        http_response_code(404);
        echo json_encode(['code'=>404,'msg'=>'课程不存在'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $c['remain'] = max(0, (int)$c['capacity'] - (int)$c['enrolled']);
    $c['percent'] = (int)$c['capacity'] > 0
        ? round((int)$c['enrolled'] * 100 / (int)$c['capacity'], 1) : 0;
    echo json_encode(['code'=>0,'item'=>$c], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['code'=>500,'msg'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
}
