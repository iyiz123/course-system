<?php
declare(strict_types=1);
require_once __DIR__ . '/../inc/cache.php';
header('Content-Type: application/json; charset=utf-8');

$cid = (int)($_GET['course_id'] ?? 0);
if ($cid <= 0) {
    http_response_code(400);
    echo json_encode(['code' => 400, 'msg' => 'course_id 不合法'], JSON_UNESCAPED_UNICODE);
    exit;
}
$key = "course:cap:$cid";
try {
    $data = cache_remember($key, 60, function () use ($cid) {
        $st = db_read()->prepare(
            'SELECT course_id, capacity, enrolled, (capacity - enrolled) AS remain
             FROM course WHERE course_id = ?');
        $st->execute([$cid]);
        $row = $st->fetch();
        if (!$row) { return ['code' => 404, 'msg' => '课程不存在']; }
        $row['code'] = 0;
        return $row;
    });
    header('X-Cache: ' . ($GLOBALS['CACHE_STATE'] ?? 'MISS'));
    header('X-Node: '  . cfg('node'));
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['code' => 500, 'msg' => 'server error'], JSON_UNESCAPED_UNICODE);
}
