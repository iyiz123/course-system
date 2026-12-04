<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../inc/db.php';

$page = max(1, (int)($_GET['page'] ?? 1));
$size = min(60, max(6, (int)($_GET['size'] ?? 12)));
$kw   = trim((string)($_GET['kw'] ?? ''));
$dept = trim((string)($_GET['dept'] ?? ''));
$off  = ($page - 1) * $size;

$where = 'WHERE 1=1';
$args  = [];
if ($kw !== '') {
    $where .= ' AND (c.name LIKE ? OR c.teacher LIKE ?)';
    $args[] = "%$kw%";
    $args[] = "%$kw%";
}
if ($dept !== '') {
    $where .= ' AND t.dept = ?';
    $args[] = $dept;
}

try {
    $pdo = db_read();
    $cnt = $pdo->prepare("SELECT COUNT(*) FROM course c LEFT JOIN teacher t ON t.id=c.teacher_id $where");
    $cnt->execute($args);
    $total = (int)$cnt->fetchColumn();

    $sql = "SELECT c.course_id, c.name, c.teacher, c.credit, c.capacity, c.enrolled,
                   c.schedule, c.location, c.intro,
                   t.id AS teacher_id, t.title, t.dept, t.intro AS teacher_intro
            FROM course c LEFT JOIN teacher t ON t.id = c.teacher_id
            $where ORDER BY c.course_id LIMIT $size OFFSET $off";
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $items = $st->fetchAll();

    foreach ($items as &$it) {
        $it['remain'] = max(0, (int)$it['capacity'] - (int)$it['enrolled']);
        $it['percent'] = (int)$it['capacity'] > 0
            ? round((int)$it['enrolled'] * 100 / (int)$it['capacity'], 1) : 0;
    }
    unset($it);

    echo json_encode([
        'code' => 0, 'total' => $total, 'page' => $page, 'size' => $size, 'items' => $items,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['code' => 500, 'msg' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
