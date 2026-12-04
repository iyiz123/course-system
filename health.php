<?php
declare(strict_types=1);
$c = require __DIR__ . '/inc/config.php';
header('Content-Type: application/json; charset=utf-8');
header('X-Node: ' . $c['node']);
echo json_encode([
    'status' => 'ok',
    'node'   => $c['node'],
    'time'   => date('c'),
    'load'   => round(sys_getloadavg()[0], 2),
], JSON_UNESCAPED_UNICODE);
