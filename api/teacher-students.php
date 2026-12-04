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
$cid = (int)($_GET['course_id'] ?? 0);
if ($tid <= 0 || $cid <= 0) {
    http_response_code(400);
    echo json_encode(['code'=>400,'msg'=>'参数不完整'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $pdo = db_read();
    // 先确认这门课归当前教师，防止越权看别人的名单
    $own = $pdo->prepare("SELECT course_id, name, capacity, enrolled FROM course WHERE course_id=? AND teacher_id=?");
    $own->execute([$cid, $tid]);
    $course = $own->fetch();
    if (!$course) {
        http_response_code(403);
        echo json_encode(['code'=>403,'msg'=>'这不是您的课程'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $st = $pdo->prepare("
        SELECT e.student_id, e.created_at, e.score, u.real_name
        FROM enroll e
        LEFT JOIN users u ON u.student_id = e.student_id
        WHERE e.course_id = ? AND e.status = 'selected'
        ORDER BY e.created_at DESC
        LIMIT 500");
    $st->execute([$cid]);
    echo json_encode([
        'code'=>0, 'course'=>$course, 'items'=>$st->fetchAll()
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['code'=>500,'msg'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
}
