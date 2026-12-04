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

$id     = (int)($in['id'] ?? 0);
$user   = trim((string)($in['username'] ?? ''));
$name   = trim((string)($in['real_name'] ?? ''));
$role   = (string)($in['role'] ?? 'student');
$pwd    = (string)($in['password'] ?? '');
$sid    = trim((string)($in['student_id'] ?? ''));
$tid    = (int)($in['teacher_id'] ?? 0);
$reset  = !empty($in['reset_only']);
$meId   = (int)($_SESSION['uid'] ?? 0);

function pwd_ok(string $p): bool
{
    return strlen($p) >= 8 && preg_match('/[A-Za-z]/', $p) && preg_match('/\d/', $p);
}

try {
    $pdo = db_write();

    // ---- 只重置密码 ----
    if ($reset && $id > 0) {
        if (!pwd_ok($pwd)) {
            fail('密码至少 8 位且含字母和数字');
        }
        $st = $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
        $st->execute([password_hash($pwd, PASSWORD_DEFAULT), $id]);
        echo json_encode(['code' => 0, 'msg' => '密码已重置'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (!in_array($role, ['student', 'teacher', 'admin'], true)) {
        fail('角色不合法');
    }
    if ($name === '' || mb_strlen($name) > 20) {
        fail('姓名必填，且不超过 20 字');
    }

    if ($role === 'teacher') {
        if ($tid <= 0) {
            fail('教师账号必须选择对应教师');
        }
        $c = $pdo->prepare('SELECT 1 FROM teacher WHERE id = ?');
        $c->execute([$tid]);
        if (!$c->fetchColumn()) {
            fail('所选教师不存在');
        }
        $sid = '';
    } else {
        $tid = 0;
    }

    if ($role === 'student') {
        if (!preg_match('/^\d{8}$/', $sid)) {
            fail('学生账号必须填 8 位学号');
        }
    }

    // ---- 编辑 ----
    if ($id > 0) {
        $chk = $pdo->prepare('SELECT username, role FROM users WHERE id = ?');
        $chk->execute([$id]);
        $old = $chk->fetch();
        if (!$old) {
            fail('用户不存在', 404);
        }
        if ($meId === $id && $role !== 'admin') {
            fail('不能修改自己的角色，请用其他管理员账号操作');
        }

        $params = [$name, $role, $sid !== '' ? $sid : null, $tid > 0 ? $tid : null];
        $sql = 'UPDATE users SET real_name = ?, role = ?, student_id = ?, teacher_id = ?';

        if ($pwd !== '') {
            if (!pwd_ok($pwd)) {
                fail('新密码至少 8 位且含字母和数字');
            }
            $sql .= ', password_hash = ?';
            $params[] = password_hash($pwd, PASSWORD_DEFAULT);
        }
        $sql .= ' WHERE id = ?';
        $params[] = $id;

        $pdo->prepare($sql)->execute($params);
        echo json_encode(['code' => 0, 'msg' => '已保存', 'id' => $id], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // ---- 新增 ----
    if ($user === '') {
        fail('账号必填');
    }
    if (!preg_match('/^[A-Za-z0-9_]{3,32}$/', $user)) {
        fail('账号只能用字母、数字、下划线，长度 3—32 位');
    }
    if (!pwd_ok($pwd)) {
        fail('密码至少 8 位且含字母和数字');
    }

    $dup = $pdo->prepare('SELECT 1 FROM users WHERE username = ?');
    $dup->execute([$user]);
    if ($dup->fetchColumn()) {
        fail('账号已存在', 409);
    }

    $ins = $pdo->prepare(
        'INSERT INTO users (username, password_hash, role, real_name, student_id, teacher_id)
         VALUES (?, ?, ?, ?, ?, ?)'
    );
    $ins->execute([
        $user,
        password_hash($pwd, PASSWORD_DEFAULT),
        $role,
        $name,
        $sid !== '' ? $sid : null,
        $tid > 0 ? $tid : null,
    ]);

    echo json_encode(['code' => 0, 'msg' => '已新增', 'id' => (int)$pdo->lastInsertId()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    fail('保存失败：' . $e->getMessage(), 500);
}
