<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../inc/db.php';

function reg_out(int $code, string $msg): void
{
    $map = [0 => 200, 409 => 409, 405 => 405, 500 => 500];
    http_response_code($map[$code] ?? 400);
    echo json_encode(['code' => $code, 'msg' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    reg_out(405, '只支持 POST');
}

$in = json_decode(file_get_contents('php://input'), true);
if (!is_array($in)) {
    $in = $_POST;
}

$sid  = trim((string)($in['student_id'] ?? ''));
$name = trim((string)($in['real_name'] ?? ''));
$pwd  = (string)($in['password'] ?? '');

if (!preg_match('/^\d{8}$/', $sid)) {
    reg_out(400, '学号必须是 8 位数字');
}
if (mb_strlen($name) < 2 || mb_strlen($name) > 10) {
    reg_out(400, '姓名需 2—10 个字');
}
if (strlen($pwd) < 8) {
    reg_out(400, '密码至少 8 位');
}
if (!preg_match('/[A-Za-z]/', $pwd) || !preg_match('/\d/', $pwd)) {
    reg_out(400, '密码需同时包含字母和数字');
}

try {
    $pdo = db_write();

    $chk = $pdo->prepare('SELECT 1 FROM users WHERE username = ? LIMIT 1');
    $chk->execute([$sid]);
    if ($chk->fetchColumn()) {
        reg_out(409, '该学号已注册，请直接登录');
    }

    $ins = $pdo->prepare(
        'INSERT INTO users (username, password_hash, role, real_name, student_id) VALUES (?, ?, ?, ?, ?)'
    );
    $ins->execute([$sid, password_hash($pwd, PASSWORD_DEFAULT), 'student', $name, $sid]);

    // 注册即登录：直接建立会话，前端可跳转学生端，不必再输一次密码
    session_start();
    $_SESSION['uid']  = (int)$pdo->lastInsertId();
    $_SESSION['role'] = 'student';
    $_SESSION['name'] = $name;
    $_SESSION['sid']  = $sid;
    $_SESSION['tid']  = null;
    session_write_close();

    reg_out(0, '注册成功');
} catch (Throwable $e) {
    reg_out(500, '注册失败：' . $e->getMessage());
}
