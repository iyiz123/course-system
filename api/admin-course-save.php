<?php
declare(strict_types=1);
session_start();
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/cache.php';

if (empty($_SESSION['uid']) || $_SESSION['role'] !== 'admin') {
    http_response_code(403);
    echo json_encode(['code'=>403,'msg'=>'仅管理员可操作'], JSON_UNESCAPED_UNICODE);
    exit;
}

$in = json_decode(file_get_contents('php://input'), true) ?: [];

$cid     = (int)($in['course_id'] ?? 0);
$name    = trim((string)($in['name'] ?? ''));
$tid     = (int)($in['teacher_id'] ?? 0);
$credit  = (int)($in['credit'] ?? 0);
$cap     = (int)($in['capacity'] ?? 0);
$sched   = trim((string)($in['schedule'] ?? ''));
$loc     = trim((string)($in['location'] ?? ''));
$intro   = trim((string)($in['intro'] ?? ''));
$err = '';
if ($name === '' || mb_strlen($name) > 60)        $err = '课程名必填，且不超过 60 字';
elseif ($tid <= 0)                                 $err = '请选择授课教师';
elseif ($credit < 1 || $credit > 10)               $err = '学分需在 1—10 之间';
elseif ($cap < 1 || $cap > 10000)                  $err = '容量需在 1—10000 之间';
if ($err !== '') {
    http_response_code(400);
    echo json_encode(['code'=>400,'msg'=>$err], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $pdo = db_write();

    // 教师名冗余存一份，学生端列表直接显示，省一次 JOIN
    $t = $pdo->prepare("SELECT name FROM teacher WHERE id=?");
    $t->execute([$tid]);
    $tname = $t->fetchColumn();
    if ($tname === false) {
        http_response_code(400);
        echo json_encode(['code'=>400,'msg'=>'教师不存在'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($cid > 0) {
        // 改：容量不能小于已选人数，否则前端余量为负
        $cur = $pdo->prepare("SELECT COUNT(*) FROM enroll WHERE course_id=? AND status='selected'");
        $cur->execute([$cid]);
        $picked = (int)$cur->fetchColumn();
        if ($cap < $picked) {
            http_response_code(400);
            echo json_encode(['code'=>400,'msg'=>"容量不能小于已选人数（当前 $picked 人）"], JSON_UNESCAPED_UNICODE);
            exit;
       }
        $up = $pdo->prepare("UPDATE course SET name=?, teacher=?, teacher_id=?, credit=?,
                             capacity=?, schedule=?, location=?, intro=? WHERE course_id=?");
        $up->execute([$name, $tname, $tid, $credit, $cap, $sched, $loc, $intro, $cid]);
        $newId = $cid;
        $msg = '修改成功';
    } else {
        // 新增：course_id 不是自增列，自己取下一个
        $next = (int)$pdo->query("SELECT COALESCE(MAX(course_id),1000)+1 FROM course")->fetchColumn();
        $ins = $pdo->prepare("INSERT INTO course
            (course_id, name, teacher, teacher_id, credit, capacity, enrolled, schedule, location, intro)
            VALUES (?,?,?,?,?,?,0,?,?,?)");
        $ins->execute([$next, $name, $tname, $tid, $credit, $cap, $sched, $loc, $intro]);
        $newId = $next;
        $msg = '新增成功，课程号 ' . $next;
    }

    // 清缓存：学生端列表/详情立刻能看到新课程
    try {
        $r = cache();
        if ($r) {
            foreach (['course:list:*', 'course:detail:*'] as $pat) {
                $keys = $r->keys($pat);
                if ($keys) $r->del($keys);
            }
        }
    } catch (Throwable $e) { /* 缓存清理失败不影响主流程 */ }

    echo json_encode(['code'=>0,'msg'=>$msg,'course_id'=>$newId], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['code'=>500,'msg'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
}
