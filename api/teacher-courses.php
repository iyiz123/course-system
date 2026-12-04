<?php
declare(strict_types=1);
session_start();
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../inc/db.php';

if (empty($_SESSION['uid']) || $_SESSION['role'] !== 'teacher') {
    http_response_code(403);
    echo json_encode(['code'=>403,'msg'=>'仅教师可访问'], JSON_UNESCAPED_UNICODE);
    exit;
}
$tid = (int)($_SESSION['tid'] ?? 0);
if ($tid <= 0) {
    echo json_encode(['code'=>0,'items'=>[],'total'=>0,'msg'=>'账号未绑定教师信息'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $pdo = db_read();
    // 只统计“已选”状态，退课的不算人数
    $st = $pdo->prepare("
        SELECT c.course_id, c.name, c.teacher, c.credit, c.capacity, c.enrolled,
               c.schedule, c.location,
               (SELECT COUNT(*) FROM enroll e WHERE e.course_id=c.course_id AND e.status='selected') AS picked
     FROM course c
        WHERE c.teacher_id = ?
        ORDER BY c.course_id");
    $st->execute([$tid]);
    $items = $st->fetchAll();
    $sumPicked = 0; $sumCap = 0;
    foreach ($items as &$it) {
        $it['remain'] = max(0, (int)$it['capacity'] - (int)$it['picked']);
        $it['percent'] = (int)$it['capacity'] > 0
            ? round((int)$it['picked'] * 100 / (int)$it['capacity'], 1) : 0;
        $sumPicked += (int)$it['picked'];
        $sumCap += (int)$it['capacity'];
    }
    unset($it);
    echo json_encode([
        'code'=>0, 'items'=>$items, 'total'=>count($items),
        'sum_picked'=>$sumPicked, 'sum_cap'=>$sumCap
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['code'=>500,'msg'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
}
