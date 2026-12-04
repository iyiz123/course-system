<?php
declare(strict_types=1);
require_once __DIR__ . '/../inc/cache.php';
header('Content-Type: application/json; charset=utf-8');

$t0   = microtime(true);
$page = max(1, (int)($_GET['page'] ?? 1));
$size = 20;
$key  = "course:list:$page:$size";

try {
    $data = cache_remember($key, 300, function () use ($page, $size) {
        $offset = ($page - 1) * $size;
        $st = db_read()->prepare(
            'SELECT course_id, name, teacher, credit, capacity, enrolled,
                    (capacity - enrolled) AS remain
             FROM course ORDER BY course_id LIMIT :o, :s');
        $st->bindValue(':o', $offset, PDO::PARAM_INT);
        $st->bindValue(':s', $size, PDO::PARAM_INT);
        $st->execute();
        return ['code' => 0, 'page' => $page, 'items' => $st->fetchAll()];
    });
    header('X-Cache: ' . ($GLOBALS['CACHE_STATE'] ?? 'MISS'));
    header('X-Node: '  . cfg('node'));
    $data['elapsed_ms'] = round((microtime(true) - $t0) * 1000, 2);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['code' => 500, 'msg' => 'server error'], JSON_UNESCAPED_UNICODE);
}
