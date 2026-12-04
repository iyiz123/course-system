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
if (empty($_SESSION['sid'])) {
    echo json_encode(['code'=>0,'items'=>[],'total'=>0,'msg'=>'当前账号没有学号'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $pdo = db_read();
    $st = $pdo->prepare("SELECT c.course_id, c.name, c.teacher, c.credit, c.schedule,
                                c.location, c.capacity, c.enrolled, e.created_at
                         FROM enroll e JOIN course c ON c.course_id = e.course_id
                         WHERE e.student_id = ? AND e.status = 'selected'
                         ORDER BY e.created_at DESC");
    $st->execute([$_SESSION['sid']]);
    $items = $st->fetchAll();
    $sum = 0;
    foreach ($items as $it) { $sum += (int)$it['credit']; }
    echo json_encode(['code'=>0,'items'=>$items,'total'=>count($items),'credits'=>$sum], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['code'=>500,'msg'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
}
