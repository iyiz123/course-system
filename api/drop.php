<?php
declare(strict_types=1);
session_start();
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../inc/db.php';

if (empty($_SESSION['uid']) || $_SESSION['role'] !== 'student' || empty($_SESSION['sid'])) {
    http_response_code(403);
    echo json_encode(['code'=>403,'msg'=>'只有学生可以退课'], JSON_UNESCAPED_UNICODE);
    exit;
}

$in = json_decode(file_get_contents('php://input'), true) ?: [];
$cid = (int)($in['course_id'] ?? 0);
if ($cid <= 0) {
    http_response_code(400);
    echo json_encode(['code'=>400,'msg'=>'缺少课程 ID'], JSON_UNESCAPED_UNICODE);
    exit;
}

$sid = $_SESSION['sid'];
try {
    $pdo = db_write();
    $pdo->beginTransaction();
    $st = $pdo->prepare("DELETE FROM enroll WHERE student_id=? AND course_id=?");
    $st->execute([$sid, $cid]);
    if ($st->rowCount() === 0) {
        $pdo->rollBack();
        echo json_encode(['code'=>404,'msg'=>'没有选这门课'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $pdo->prepare("UPDATE course SET enrolled = enrolled - 1 WHERE course_id=? AND enrolled > 0")
        ->execute([$cid]);
    $pdo->commit();
    echo json_encode(['code'=>0,'msg'=>'退课成功'], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    http_response_code(500);
    echo json_encode(['code'=>500,'msg'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
}
