<?php
declare(strict_types=1);

/**
 * 修改自己的密码（三种角色通用）
 */

session_start();
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../inc/db.php';

if (empty($_SESSION['uid'])) {
    http_response_code(401);
    echo json_encode(['code' => 401, 'msg' => '请先登录'], JSON_UNESCAPED_UNICODE);
    exit;
}

$in  = json_decode(file_get_contents('php://input'), true) ?: [];
$old = (string)($in['old'] ?? '');
$new = (string)($in['new'] ?? '');

if ($old === '' || $new === '') {
    http_response_code(400);
    echo json_encode(['code' => 400, 'msg' => '请填写原密码和新密码'], JSON_UNESCAPED_UNICODE);
    exit;
}
if (strlen($new) < 8 || !preg_match('/[A-Za-z]/', $new) || !preg_match('/\d/', $new)) {
    http_response_code(400);
    echo json_encode(['code' => 400, 'msg' => '新密码至少 8 位，且必须同时包含字母和数字'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $pdo = db_write();

    $st = $pdo->prepare('SELECT id, password_hash FROM users WHERE id = ? LIMIT 1');
    $st->execute([(int)$_SESSION['uid']]);
    $u = $st->fetch();
    if (!$u) {
        http_response_code(401);
        echo json_encode(['code' => 401, 'msg' => '账号不存在，请重新登录'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!password_verify($old, (string)$u['password_hash'])) {
        http_response_code(400);
        echo json_encode(['code' => 400, 'msg' => '原密码不正确'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (password_verify($new, (string)$u['password_hash'])) {
        http_response_code(400);
        echo json_encode(['code' => 400, 'msg' => '新密码不能与原密码相同'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $up = $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
    $up->execute([password_hash($new, PASSWORD_DEFAULT), (int)$_SESSION['uid']]);

    echo json_encode(['code' => 0, 'msg' => '密码已修改'], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['code' => 500, 'msg' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
