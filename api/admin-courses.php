<?php
declare(strict_types=1);
session_start();
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../inc/db.php';

if (empty($_SESSION['uid']) || $_SESSION['role'] !== 'admin') {
    http_response_code(403);
    echo json_encode(['code'=>403,'msg'=>'仅管理员可访问'], JSON_UNESCAPED_UNICODE);
    exit;
}

$page = max(1, (int)($_GET['page'] ?? 1));
$size = min(50, max(5, (int)($_GET['size'] ?? 12)));
$kw   = trim((string)($_GET['kw'] ?? ''));
$off  = ($page - 1) * $size;

$where = '1=1'; $args = [];
if ($kw !== '') { $where .= ' AND (c.name LIKE ? OR c.teacher LIKE ?)';
    $args[] = "%$kw%"; $args[] = "%$kw%"; }

try {
    $pdo = db_read();
    $cnt = $pdo->prepare("SELECT COUNT(*) FROM course c WHERE $where");
    $cnt->execute($args);
    $total = (int)$cnt->fetchColumn();

    $sql = "SELECT c.course_id, c.name, c.teacher, c.teacher_id, c.credit,
                   c.capacity, c.enrolled, c.schedule, c.location, c.intro,
                   (SELECT COUNT(*) FROM enroll e WHERE e.course_id=c.course_id AND e.status='selected') AS picked
           FROM course c WHERE $where ORDER BY c.course_id DESC LIMIT $size OFFSET $off";
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $items = $st->fetchAll();
    foreach ($items as &$it) {
        $it['remain'] = max(0, (int)$it['capacity'] - (int)$it['picked']);
    }
    unset($it);
    echo json_encode([
        'code'=>0, 'items'=>$items, 'total'=>$total,
        'page'=>$page, 'size'=>$size, 'pages'=>max(1,(int)ceil($total/$size))
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['code'=>500,'msg'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
}
