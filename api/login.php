<?php
declare(strict_types=1);
require_once __DIR__ . '/../inc/cache.php';

// 登录失败限流：同一账号 5 分钟内失败 5 次，锁 5 分钟
const LOGIN_MAX_FAIL = 5;
const LOGIN_LOCK_TTL = 300;
const LOGIN_FAIL_TTL = 300;

session_start();
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../inc/db.php';

$in = json_decode(file_get_contents('php://input'), true) ?: [];
$u = trim((string)($in['username'] ?? ''));
$p = (string)($in['password'] ?? '');

if ($u === '' || $p === '') {
    http_response_code(400);
    echo json_encode(['code'=>400,'msg'=>'账号和密码不能为空'], JSON_UNESCAPED_UNICODE);
    exit;
}

$r = cache();
$fk = 'login:fail:' . md5($u);

// 已锁定直接拒绝，不再查库，避免被刷
if ($r) {
    $fails = (int)$r->get($fk);
    if ($fails >= LOGIN_MAX_FAIL) {
        $ttl = (int)$r->ttl($fk);
        http_response_code(429);
        echo json_encode([
            'code' => 429,
            'msg'  => '登录失败次数过多，请 ' . max(1, (int)ceil($ttl / 60)) . ' 分钟后再试',
            'retry_after' => max(1, $ttl)
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

try {
    $pdo = db_read();
    $st = $pdo->prepare("SELECT id, username, password_hash, role, real_name,
                                student_id, teacher_id
                         FROM users WHERE username = ? LIMIT 1");
    $st->execute([$u]);
    $row = $st->fetch();

    if (!$row || !password_verify($p, (string)$row['password_hash'])) {
        if ($r) {
            $n = (int)$r->incr($fk);
            if ($n === 1) {
                $r->expire($fk, LOGIN_FAIL_TTL);
            }
            // 第 5 次失败即刻锁定并延长到 5 分钟
            if ($n >= LOGIN_MAX_FAIL) {
                $r->expire($fk, LOGIN_LOCK_TTL);
            }
        }
        $left = $r ? max(0, LOGIN_MAX_FAIL - (int)$r->get($fk)) : 0;
        http_response_code(401);
        echo json_encode([
            'code' => 401,
            'msg'  => '账号或密码错误',
            'left' => $left
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 登录成功清除失败计数
    if ($r) { $r->del($fk); }

    // 防会话固定：换一个新的 session id
    session_regenerate_id(true);

    $_SESSION['uid']  = (int)$row['id'];
    $_SESSION['role'] = $row['role'];
    $_SESSION['name'] = $row['real_name'];
    $_SESSION['sid']  = $row['student_id'] ?? null;
    $_SESSION['tid']  = ($row['teacher_id'] !== null) ? (int)$row['teacher_id'] : null;

    echo json_encode([
        'code' => 0,
        'role' => $_SESSION['role'],
        'name' => $_SESSION['name'],
        'sid'  => $_SESSION['sid'],
        'tid'  => $_SESSION['tid']
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['code'=>500,'msg'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
}
