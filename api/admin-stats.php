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

try {
    $pdo = db_read();
    $courses = (int)$pdo->query("SELECT COUNT(*) FROM course")->fetchColumn();
    $teachers = (int)$pdo->query("SELECT COUNT(*) FROM teacher")->fetchColumn();
    $students = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='student'")->fetchColumn();
    $enrolled = (int)$pdo->query("SELECT COUNT(*) FROM enroll WHERE status='selected'")->fetchColumn();
    echo json_encode([
        'code'=>0,
        'courses'=>$courses, 'teachers'=>$teachers,
        'students'=>$students, 'enrolled'=>$enrolled
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['code'=>500,'msg'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
}
