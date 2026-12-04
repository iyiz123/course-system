<?php
declare(strict_types=1);
session_start();
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../inc/db.php';

function fail(string $msg, int $code = 400): void
{
    http_response_code($code);
    echo json_encode(['code' => $code, 'msg' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SESSION['role'] ?? '') !== 'admin') {
    fail('需要管理员权限', 403);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    fail('只支持 POST', 405);
}

$in = json_decode(file_get_contents('php://input'), true);
if (!is_array($in)) {
    $in = $_POST;
}
$id = (int)($in['id'] ?? 0);
$meId = (int)($_SESSION['uid'] ?? 0);

if ($id <= 0) {
    fail('参数不合法');
}
if ($id === $meId) {
    fail('不能删除当前登录的账号');
}

try {
    $pdo = db_write();

    $st = $pdo->prepare('SELECT username, role, student_id, teacher_id FROM users WHERE id = ?');
    $st->execute([$id]);
    $u = $st->fetch();
    if (!$u) {
        fail('用户不存在', 404);
    }

    if ($u['role'] === 'student' && $u['student_id']) {
        $c = $pdo->prepare('SELECT COUNT(*) FROM enroll WHERE student_id = ?');
        $c->execute([$u['student_id']]);
        $n = (int)$c->fetchColumn();
        if ($n > 0) {
            fail("该学生有 {$n} 条选课记录，请先退课后再删除", 409);
        }
    }

    if ($u['role'] === 'teacher' && $u['teacher_id']) {
        $c = $pdo->prepare('SELECT COUNT(*) FROM course WHERE teacher_id = ?');
        $c->execute([$u['teacher_id']]);
        $n = (int)$c->fetchColumn();
        if ($n > 0) {
            fail("该教师名下还有 {$n} 门课程，请先移交后再删除", 409);
        }
    }

    if ($u['role'] === 'admin') {
        $n = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
        if ($n <= 1) {
            fail('这是最后一个管理员账号，不能删除');
        }
    }

    $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
    echo json_encode(['code' => 0, 'msg' => '已删除'], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    fail('删除失败：' . $e->getMessage(), 500);
}
