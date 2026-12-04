<?php
declare(strict_types=1);
session_start();
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/cache.php';

if (empty($_SESSION['uid']) || $_SESSION['role'] !== 'admin') {
    http_response_code(403);
    echo json_encode(['code'=>403,'msg'=>'仅管理员可操作'], JSON_UNESCAPED_UNICODE);
    exit;
}

$in = json_decode(file_get_contents('php://input'), true) ?: [];
$cid = (int)($in['course_id'] ?? 0);
if ($cid <= 0) {
    http_response_code(400);
    echo json_encode(['code'=>400,'msg'=>'缺少课程号'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $pdo = db_write();
    $pdo->beginTransaction();
    // 有选课记录的课程不允许直接删，先让管理员看清代价
    $n = $pdo->prepare("SELECT COUNT(*) FROM enroll WHERE course_id=?");
    $n->execute([$cid]);
    $picked = (int)$n->fetchColumn();
    if ($picked > 0) {
        $pdo->rollBack();
        http_response_code(409);
        echo json_encode(['code'=>409,'msg'=>"这门课已有 $picked 人选课，不能直接删除。请先把容量改为 0 或联系学生退课。"], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $pdo->prepare("DELETE FROM course WHERE course_id=?")->execute([$cid]);
    $pdo->commit();

    try {
        $r = cache();
        if ($r) {
            $keys = $r->keys('course:list:*');
            if ($keys) $r->del($keys);
        }
    } catch (Throwable $e) {}

    echo json_encode(['code'=>0,'msg'=>'已删除'], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    http_response_code(500);
    echo json_encode(['code'=>500,'msg'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
}
