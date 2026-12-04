<?php
declare(strict_types=1);

/**
 * 教师录入 / 修改成绩
 * 只允许操作自己名下课程的学生成绩；score 传 null 表示清空。
 */

session_start();
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../inc/db.php';

if (empty($_SESSION['uid']) || $_SESSION['role'] !== 'teacher') {
    http_response_code(403);
    echo json_encode(['code' => 403, 'msg' => '仅教师可操作'], JSON_UNESCAPED_UNICODE);
    exit;
}

$tid = (int)($_SESSION['tid'] ?? 0);
$in  = json_decode(file_get_contents('php://input'), true) ?: [];
$cid = (int)($in['course_id'] ?? 0);
$sid = trim((string)($in['student_id'] ?? ''));
$score = $in['score'] ?? null;

if ($tid <= 0 || $cid <= 0 || $sid === '') {
    http_response_code(400);
    echo json_encode(['code' => 400, 'msg' => '参数不完整'], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($score !== null && $score !== '') {
    if (!is_numeric($score)) {
        http_response_code(400);
        echo json_encode(['code' => 400, 'msg' => '成绩必须是数字'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $score = round((float)$score, 1);
    if ($score < 0 || $score > 100) {
        http_response_code(400);
        echo json_encode(['code' => 400, 'msg' => '成绩需在 0 — 100 之间'], JSON_UNESCAPED_UNICODE);
        exit;
    }
} else {
    $score = null;
}

try {
    $pdo = db_write();

    // 越权保护：课程必须属于当前教师
    $own = $pdo->prepare('SELECT course_id FROM course WHERE course_id = ? AND teacher_id = ?');
    $own->execute([$cid, $tid]);
    if (!$own->fetch()) {
        http_response_code(403);
        echo json_encode(['code' => 403, 'msg' => '这不是您的课程'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $st = $pdo->prepare("UPDATE enroll SET score = ?
                         WHERE course_id = ? AND student_id = ? AND status = 'selected'");
    $st->execute([$score, $cid, $sid]);

    // rowCount 为 0 有两种可能：值没变、或根本没有这条记录，需再查一次
    if ($st->rowCount() === 0) {
        $chk = $pdo->prepare("SELECT id FROM enroll
                              WHERE course_id = ? AND student_id = ? AND status = 'selected'");
        $chk->execute([$cid, $sid]);
        if (!$chk->fetch()) {
            http_response_code(404);
            echo json_encode(['code' => 404, 'msg' => '该学生没有选这门课'], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    echo json_encode(['code' => 0, 'msg' => '已保存'], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['code' => 500, 'msg' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
