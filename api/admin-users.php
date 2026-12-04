<?php
declare(strict_types=1);
session_start();
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../inc/db.php';

if (($_SESSION['role'] ?? '') !== 'admin') {
    http_response_code(403);
    echo json_encode(['code' => 403, 'msg' => '需要管理员权限'], JSON_UNESCAPED_UNICODE);
    exit;
}

$q    = trim((string)($_GET['q'] ?? ''));
$role = trim((string)($_GET['role'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$size = min(1000, max(5, (int)($_GET['size'] ?? 20)));
$off  = ($page - 1) * $size;

$where = ['1 = 1'];
$args  = [];

if ($q !== '') {
    $where[] = '(u.username LIKE ? OR u.real_name LIKE ?)';
    $args[] = "%{$q}%";
    $args[] = "%{$q}%";
}
if (in_array($role, ['student', 'teacher', 'admin'], true)) {
    $where[] = 'u.role = ?';
    $args[] = $role;
}
$w = implode(' AND ', $where);

try {
    $pdo = db_read();

    $cnt = $pdo->prepare("SELECT COUNT(*) FROM users u WHERE {$w}");
    $cnt->execute($args);
    $total = (int)$cnt->fetchColumn();

    $sql = "SELECT u.id, u.username, u.real_name, u.role, u.student_id, u.teacher_id,
                   t.name AS teacher_name, u.created_at
            FROM users u
            LEFT JOIN teacher t ON t.id = u.teacher_id
            WHERE {$w}
            ORDER BY u.id ASC
            LIMIT {$size} OFFSET {$off}";
    $st = $pdo->prepare($sql);
    $st->execute($args);

    echo json_encode([
        'code'  => 0,
        'total' => $total,
        'page'  => $page,
        'size'  => $size,
        'items' => $st->fetchAll(),
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['code' => 500, 'msg' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
