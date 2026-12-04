<?php
declare(strict_types=1);

/**
 * 导出某门课的选课名单为 CSV（Excel 可直接打开，带 UTF-8 BOM 防中文乱码）
 */

session_start();
require_once __DIR__ . '/../inc/db.php';

if (empty($_SESSION['uid']) || $_SESSION['role'] !== 'teacher') {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['code' => 403, 'msg' => '仅教师可操作'], JSON_UNESCAPED_UNICODE);
    exit;
}

$tid = (int)($_SESSION['tid'] ?? 0);
$cid = (int)($_GET['course_id'] ?? 0);

if ($tid <= 0 || $cid <= 0) {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['code' => 400, 'msg' => '参数不完整'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $pdo = db_read();

    // 越权保护
    $own = $pdo->prepare('SELECT course_id, name, teacher FROM course WHERE course_id = ? AND teacher_id = ?');
    $own->execute([$cid, $tid]);
    $course = $own->fetch();
    if (!$course) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['code' => 403, 'msg' => '这不是您的课程'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $st = $pdo->prepare(
        "SELECT e.student_id, u.real_name, e.score, e.created_at
         FROM enroll e
         LEFT JOIN users u ON u.student_id = e.student_id
         WHERE e.course_id = ? AND e.status = 'selected'
         ORDER BY e.student_id"
    );
    $st->execute([$cid]);
    $rows = $st->fetchAll();

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="course-' . $cid . '-students.csv"');
    header('Cache-Control: no-store');

    $out = fopen('php://output', 'w');
    // Excel 识别 UTF-8 需要 BOM
    fwrite($out, "\xEF\xBB\xBF");

    fputcsv($out, ['课程号', '课程名称', '学号', '姓名', '成绩', '选课时间']);
    foreach ($rows as $r) {
        fputcsv($out, [
            $cid,
            $course['name'],
            $r['student_id'],
            $r['real_name'] ?? '(未注册)',
            ($r['score'] === null ? '' : $r['score']),
            $r['created_at'],
        ]);
    }
    fclose($out);
} catch (Throwable $e) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['code' => 500, 'msg' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
