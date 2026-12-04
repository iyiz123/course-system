<?php
declare(strict_types=1);

/**
 * 管理端数据概览：热门课程 Top10、院系选课分布、选课汇总
 */

session_start();
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../inc/db.php';

if (empty($_SESSION['uid']) || $_SESSION['role'] !== 'admin') {
    http_response_code(403);
    echo json_encode(['code' => 403, 'msg' => '仅管理员可访问'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $pdo = db_read();

    $top = $pdo->query(
        "SELECT c.course_id, c.name, c.teacher, c.enrolled, c.capacity
         FROM course c
         ORDER BY c.enrolled DESC, c.course_id ASC
         LIMIT 10"
    )->fetchAll();

    $dept = $pdo->query(
        "SELECT COALESCE(t.dept, '未分配') AS dept, COUNT(*) AS n
         FROM enroll e
         JOIN course c ON c.course_id = e.course_id
         LEFT JOIN teacher t ON t.id = c.teacher_id
         WHERE e.status = 'selected'
         GROUP BY COALESCE(t.dept, '未分配')
         ORDER BY n DESC"
    )->fetchAll();

    $sum = $pdo->query(
        "SELECT COUNT(*) AS total,
                ROUND(AVG(cnt), 1) AS avg_pick,
                MAX(cnt) AS max_pick,
                MIN(cnt) AS min_pick
         FROM (
             SELECT COUNT(*) AS cnt
             FROM enroll
             WHERE status = 'selected'
             GROUP BY course_id
         ) t"
    )->fetch();

    echo json_encode([
        'code' => 0,
        'top' => $top,
        'dept' => $dept,
        'summary' => $sum,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['code' => 500, 'msg' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
