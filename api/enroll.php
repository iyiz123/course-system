<?php
declare(strict_types=1);

/**
 * 选课接口
 * 业务校验顺序：课程存在 → 余量 → 已选 → 学分上限 → 时间冲突 → 扣减 + 写入
 * 任一不通过返回 409，msg 直接给用户看的中文原因。
 */

require_once __DIR__ . '/../inc/cache.php';
session_start();
header('Content-Type: application/json; charset=utf-8');

// 每学期学分上限，按需调整
const MAX_CREDIT = 30;

$in  = json_decode(file_get_contents('php://input'), true) ?: [];
$sid = trim((string)($in['student_id'] ?? ''));
$cid = (int)($in['course_id'] ?? 0);

if (!preg_match('/^[A-Za-z0-9]{4,32}$/', $sid) || $cid <= 0) {
    http_response_code(400);
    echo json_encode(['code' => 400, 'msg' => '参数不合法'], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ---------- 鉴权 ----------
 * 两种身份二选一：
 *   1) 已登录学生：只能给自己选课（student_id 必须等于会话里的学号）
 *   2) 压测通道：携带 X-Stress-Key 且与 /etc/course-stress.key 一致
 * 这样浏览器无法绕过登录，压测脚本仍可批量写。
 */
$stressKey = @file_get_contents('/etc/course-stress.key');
$givenKey  = (string)($_SERVER['HTTP_X_STRESS_KEY'] ?? '');
$isStress  = ($stressKey !== false && trim($stressKey) !== '' && $givenKey !== ''
              && hash_equals(trim($stressKey), $givenKey));

$hasSession = !empty($_SESSION['sid']) && (($_SESSION['role'] ?? '') === 'student');

if (!$hasSession && !$isStress) {
    http_response_code(401);
    echo json_encode(['code' => 401, 'msg' => '请先登录后再选课'], JSON_UNESCAPED_UNICODE);
    exit;
}
if ($hasSession && !$isStress && $sid !== $_SESSION['sid']) {
    http_response_code(403);
    echo json_encode(['code' => 403, 'msg' => '只能为自己选课'], JSON_UNESCAPED_UNICODE);
    exit;
}

// 限流排队（E1）：每秒 200 次，超出返回 202 让前端退避重试
require_once __DIR__ . '/../inc/admit.php';
if (!admit_allow('enroll', 200, 1000)) {
    http_response_code(202);
    echo json_encode(['code' => 202, 'msg' => '排队中，请稍后重试', 'retry_after' => 1], JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * 把 "周一 第1-2节" 解析成 [星期(1-7), 起始节, 结束节]。
 * 解析不出来返回 null，此时不做冲突判断（宁可漏拦，不可误拦）。
 */
function parse_schedule(string $s): ?array
{
    if (!preg_match('/周([一二三四五六日天])/u', $s, $m)) {
        return null;
    }
    $map = ['一' => 1, '二' => 2, '三' => 3, '四' => 4, '五' => 5, '六' => 6, '日' => 7, '天' => 7];
    $day = $map[$m[1]] ?? null;
    if ($day === null) {
        return null;
    }
    preg_match_all('/\d+/', $s, $ns);
    $nums = array_values(array_filter(
        array_map('intval', $ns[0]),
        static fn (int $n): bool => $n >= 1 && $n <= 12
    ));
    if (!$nums) {
        return null;
    }
    return [$day, min($nums), max($nums)];
}

function schedule_conflict(string $a, string $b): bool
{
    $x = parse_schedule($a);
    $y = parse_schedule($b);
    if ($x === null || $y === null) {
        return false;
    }
    return $x[0] === $y[0] && $x[1] <= $y[2] && $x[2] >= $y[1];
}

$pdo = db_write();
try {
    $pdo->beginTransaction();

    // 1. 锁住课程行，取容量、学分、时间
    $st = $pdo->prepare('SELECT capacity, enrolled, name, credit, schedule
                         FROM course WHERE course_id = ? FOR UPDATE');
    $st->execute([$cid]);
    $row = $st->fetch();
    if (!$row) {
        throw new RuntimeException('课程不存在', 404);
    }
    if ((int)$row['enrolled'] >= (int)$row['capacity']) {
        throw new RuntimeException('余量不足', 409);
    }

    // 2. 该生已选课程
    $mine = $pdo->prepare("SELECT c.course_id, c.name, c.credit, c.schedule
                           FROM enroll e
                           JOIN course c ON c.course_id = e.course_id
                           WHERE e.student_id = ? AND e.status = 'selected'");
    $mine->execute([$sid]);
    $taken = $mine->fetchAll();

    // 3. 重复选课
    foreach ($taken as $t) {
        if ((int)$t['course_id'] === $cid) {
            throw new RuntimeException('你已经选过这门课了', 409);
        }
    }

    // 4. 学分上限
    $sum = 0;
    foreach ($taken as $t) {
        $sum += (int)$t['credit'];
    }
    $add = (int)$row['credit'];
    if ($sum + $add > MAX_CREDIT) {
        throw new RuntimeException(sprintf(
            '学分超限：已选 %d 学分，本课 %d 学分，上限 %d 学分',
            $sum, $add, MAX_CREDIT
        ), 409);
    }

    // 5. 上课时间冲突
    foreach ($taken as $t) {
        if (schedule_conflict((string)$row['schedule'], (string)$t['schedule'])) {
            throw new RuntimeException(sprintf(
                '时间冲突：与《%s》都在 %s',
                $t['name'], $t['schedule']
            ), 409);
        }
    }

    // 6. 扣余量（条件 UPDATE 兜住并发） + 写入选课记录
    $up = $pdo->prepare('UPDATE course SET enrolled = enrolled + 1
                         WHERE course_id = ? AND enrolled < capacity');
    $up->execute([$cid]);
    if ($up->rowCount() !== 1) {
        throw new RuntimeException('余量不足', 409);
    }

    $pdo->prepare('INSERT INTO enroll (student_id, course_id) VALUES (?, ?)')
        ->execute([$sid, $cid]);

    $pdo->commit();
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $dup  = ((int)($e->errorInfo[1] ?? 0) === 1062);
    $code = $dup ? 409 : 500;
    http_response_code($code);
    echo json_encode(['code' => $code, 'msg' => $dup ? '请勿重复提交' : '写入失败'],
                     JSON_UNESCAPED_UNICODE);
    exit;
} catch (RuntimeException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $code = $e->getCode() ?: 500;
    http_response_code($code);
    echo json_encode(['code' => $code, 'msg' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    exit;
}

// 缓存失效（失败不影响主流程）
try {
    cache()->del("course:cap:$cid");
    for ($pg = 1; $pg <= 10; $pg++) {
        cache()->del("course:list:$pg:20");
    }
} catch (Throwable $e) {
    error_log('[WARN] invalidate failed: ' . $e->getMessage());
}

echo json_encode(['code' => 0, 'msg' => 'ok'], JSON_UNESCAPED_UNICODE);
